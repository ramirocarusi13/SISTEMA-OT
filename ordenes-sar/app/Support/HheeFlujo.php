<?php

namespace App\Support;

use App\Models\AprobacionHhee;
use App\Models\HheeHistorial;
use App\Models\SolicitudHhee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Orquestación transaccional del módulo HHEE: única clase que muta
 * hhee_solicitudes/hhee_solicitud_detalles/hhee_aprobaciones/hhee_historial.
 * Los controllers NO tocan estas tablas directamente (salvo destroy(), que es
 * un DELETE trivial sobre un borrador propio, sin máquina de estados).
 *
 * Cada acción de negocio sigue el mismo patrón:
 *   DB::transaction -> validar transición (HheeEstados) -> mutar
 *   solicitud/detalles/aprobaciones -> fila en hhee_historial -> notificar
 *   (HheeNotificador).
 *
 * Errores:
 * - Estado/datos inválidos (ValidationException, 422): "no se puede editar
 *   una solicitud que no es borrador", "el desglose no cierra", etc.
 * - Autorización (HheeAutorizacionException, 403 en el controller): "no sos
 *   el solicitante", "no tenés el rol para firmar este nivel", etc.
 *
 * departamento_id vs. sector: el formulario ya NO deja elegir departamento
 * (antes era libre); 'sector' es un campo puramente descriptivo de 4 opciones
 * fijas (ver config('hhee.sectores')). hhee_solicitudes.departamento_id se
 * sigue guardando -y sigue siendo el que rutea la firma de nivel 1 (ver
 * App\Support\HheeAprobadores)-, pero SIEMPRE se toma de
 * $usuario->departamento_id (el solicitante logueado), nunca del payload
 * (crear()/actualizar() ignoran cualquier departamento_id que venga en
 * $datos). Efecto colateral buscado: ya no existe la posibilidad de "desviar"
 * el circuito de aprobación eligiendo a mano el departamento de la solicitud
 * (antes era un campo libre en el form) -- el jefe que firma nivel 1 es
 * siempre el de la SOLICITANTE, no uno arbitrario.
 */
class HheeFlujo
{
    // =========================================================================
    // CRUD de la solicitud (solo estado borrador)
    // =========================================================================

    public static function crear(array $datos, User $usuario): SolicitudHhee
    {
        self::validarPuedeCargar($usuario);
        self::validarDetalles($datos['detalles']);
        self::validarObservacionesPorMotivo($datos);

        return DB::transaction(function () use ($datos, $usuario) {
            $solicitud = SolicitudHhee::create([
                'solicitante_id' => $usuario->id,
                // Siempre el del solicitante logueado, NUNCA del payload
                // (ver comentario de clase).
                'departamento_id' => $usuario->departamento_id,
                'sector' => $datos['sector'],
                'fecha_hhee' => $datos['fecha_hhee'],
                'turno' => $datos['turno'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
                'estado' => HheeEstados::BORRADOR,
                // Solo lo setea planificar() (el payload de store() no lo
                // acepta): agrupa las solicitudes de un mismo rango de fechas.
                'planificacion_id' => $datos['planificacion_id'] ?? null,
            ]);

            self::guardarDetalles($solicitud, $datos['detalles']);
            self::recalcularTotales($solicitud);

            self::registrarHistorial($solicitud, $usuario, 'creada', null, HheeEstados::BORRADOR);

            if (!empty($datos['enviar'])) {
                return self::enviar($solicitud->fresh(), $usuario);
            }

            return $solicitud->fresh(['detalles']);
        });
    }

    public static function actualizar(SolicitudHhee $solicitud, array $datos, User $usuario): SolicitudHhee
    {
        if ((int) $solicitud->solicitante_id !== (int) $usuario->id) {
            throw new HheeAutorizacionException('Solo el solicitante puede modificar esta solicitud.');
        }

        if ($solicitud->estado !== HheeEstados::BORRADOR) {
            throw ValidationException::withMessages([
                'estado' => 'Solo se puede editar una solicitud en estado borrador.',
            ]);
        }

        self::validarPuedeCargar($usuario);
        self::validarDetalles($datos['detalles']);
        self::validarObservacionesPorMotivo($datos);

        return DB::transaction(function () use ($solicitud, $datos, $usuario) {
            $solicitud->update([
                // Siempre el del solicitante logueado (mismo usuario que creó
                // el borrador, ver chequeo de arriba), NUNCA del payload.
                'departamento_id' => $usuario->departamento_id,
                'sector' => $datos['sector'],
                'fecha_hhee' => $datos['fecha_hhee'],
                'turno' => $datos['turno'] ?? null,
                'observaciones' => $datos['observaciones'] ?? null,
            ]);

            // Reemplazo completo de detalles (delete + insert), más simple y
            // menos propenso a errores que hacer un diff fila por fila.
            $solicitud->detalles()->delete();
            self::guardarDetalles($solicitud, $datos['detalles']);
            self::recalcularTotales($solicitud);

            self::registrarHistorial($solicitud, $usuario, 'editada', HheeEstados::BORRADOR, HheeEstados::BORRADOR);

            if (!empty($datos['enviar'])) {
                return self::enviar($solicitud->fresh(), $usuario);
            }

            return $solicitud->fresh(['detalles']);
        });
    }

    // =========================================================================
    // Planificación por rango de fechas ("desde/hasta")
    // =========================================================================

    /** Acciones que se pueden aplicar a toda una planificación de una vez. */
    public const ACCIONES_PLANIFICACION = ['enviar', 'aprobar', 'rechazar', 'anular'];

    /**
     * Carga HHEE de antemano para varios días: genera UNA solicitud por cada
     * fecha del rango [fecha_desde, fecha_hasta] que caiga en dias_semana
     * (ISO: 1 = lunes ... 7 = domingo), todas con el mismo personal, motivo y
     * horario, y el mismo planificacion_id. Cada solicitud sigue su circuito
     * normal (firmas, horas reales) por separado; lo que se agrupa son las
     * notificaciones (un solo aviso por planificación, ver
     * HheeNotificador::agrupar()). Todo o nada: si falla un día, no se crea
     * ninguno.
     *
     * @return SolicitudHhee[] ordenadas por fecha
     */
    public static function planificar(array $datos, User $usuario): array
    {
        self::validarPuedeCargar($usuario);
        self::validarDetalles($datos['detalles']);
        self::validarObservacionesPorMotivo($datos);

        $fechas =self::fechasPlanificadas($datos['fecha_desde'], $datos['fecha_hasta'], $datos['dias_semana']);
        $planificacionId = (string) Str::uuid();

        return DB::transaction(fn () => HheeNotificador::agrupar(
            function () use ($datos, $usuario, $fechas, $planificacionId) {
                $creadas = [];

                foreach ($fechas as $fecha) {
                    $creadas[] = self::crear(array_merge($datos, [
                        'fecha_hhee' => $fecha,
                        'planificacion_id' => $planificacionId,
                    ]), $usuario);
                }

                return $creadas;
            },
            fn (array $creadas) => self::notaPlanificacion($creadas)
        ));
    }

    /**
     * Fechas (Y-m-d) del rango que caen en los días de la semana pedidos
     * (ISO 1..7). 422 si no queda ninguna o si superan
     * config('hhee.max_dias_planificacion').
     */
    public static function fechasPlanificadas(string $desde, string $hasta, array $diasSemana): array
    {
        $inicio = Carbon::parse($desde)->startOfDay();
        $fin = Carbon::parse($hasta)->startOfDay();
        $max = (int) config('hhee.max_dias_planificacion', 62);
        $dias = array_map('intval', $diasSemana);

        if ($fin->lt($inicio)) {
            throw ValidationException::withMessages([
                'fecha_hasta' => 'La fecha "hasta" no puede ser anterior a la fecha "desde".',
            ]);
        }

        // Corte por rango antes de iterar: aunque se pida un solo día de la
        // semana, un rango de años no tiene sentido para planificar HHEE.
        if ($inicio->diffInDays($fin) > $max * 7) {
            throw ValidationException::withMessages([
                'fecha_hasta' => 'El rango de fechas es demasiado largo para una planificación.',
            ]);
        }

        $fechas = [];
        for ($dia = $inicio->copy(); $dia->lte($fin); $dia->addDay()) {
            if (in_array($dia->dayOfWeekIso, $dias, true)) {
                $fechas[] = $dia->toDateString();
            }
        }

        if (count($fechas) === 0) {
            throw ValidationException::withMessages([
                'dias_semana' => 'No hay ningún día del rango que coincida con los días de la semana elegidos.',
            ]);
        }

        if (count($fechas) > $max) {
            throw ValidationException::withMessages([
                'fecha_hasta' => 'La planificación genera ' . count($fechas) . " días y el máximo es {$max}. Achicá el rango.",
            ]);
        }

        return $fechas;
    }

    /**
     * Aplica una acción (enviar/aprobar/rechazar/anular) a TODAS las
     * solicitudes de la planificación en las que $usuario puede hacerla
     * (las demás se saltean: ya firmadas, de otro nivel, terminales...). Todo
     * o nada, con un solo aviso por tipo de notificación.
     *
     * @return array{procesadas:int, omitidas:int}
     */
    public static function accionEnPlanificacion(string $planificacionId, string $accion, User $usuario, ?string $texto = null): array
    {
        if (!in_array($accion, self::ACCIONES_PLANIFICACION, true)) {
            throw ValidationException::withMessages(['accion' => 'Acción inválida.']);
        }

        if ($accion === 'rechazar' && trim((string) $texto) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indicá el motivo del rechazo.']);
        }

        $solicitudes = SolicitudHhee::where('planificacion_id', $planificacionId)
            ->withCount('detalles')
            ->orderBy('fecha_hhee')
            ->orderBy('id')
            ->get();

        if ($solicitudes->isEmpty()) {
            throw (new \Illuminate\Database\Eloquent\ModelNotFoundException())->setModel(SolicitudHhee::class);
        }

        $elegibles = $solicitudes->filter(fn (SolicitudHhee $s) => self::puedeAccion($s, $accion, $usuario))->values();

        if ($elegibles->isEmpty()) {
            throw ValidationException::withMessages([
                'planificacion' => 'No hay días de esta planificación en los que puedas ' . $accion . '.',
            ]);
        }

        DB::transaction(fn () => HheeNotificador::agrupar(
            function () use ($elegibles, $accion, $usuario, $texto) {
                foreach ($elegibles as $solicitud) {
                    match ($accion) {
                        'enviar' => self::enviar($solicitud, $usuario),
                        'aprobar' => self::aprobar($solicitud, $usuario, $texto),
                        'rechazar' => self::rechazar($solicitud, $usuario, (string) $texto),
                        'anular' => self::anular($solicitud, $usuario),
                    };
                }

                return $elegibles->all();
            },
            fn (array $procesadas) => self::notaPlanificacion($procesadas)
        ));

        return [
            'procesadas' => $elegibles->count(),
            'omitidas' => $solicitudes->count() - $elegibles->count(),
        ];
    }

    /**
     * Si $usuario puede hacer $accion sobre $solicitud ahora mismo. Misma
     * regla que los flags del detalle (SolicitudHheeController::flags()).
     */
    public static function puedeAccion(SolicitudHhee $solicitud, string $accion, User $usuario): bool
    {
        $esSolicitante = (int) $solicitud->solicitante_id === (int) $usuario->id;

        return match ($accion) {
            'enviar' => $esSolicitante
                && $solicitud->estado === HheeEstados::BORRADOR
                && ($solicitud->detalles_count ?? $solicitud->detalles()->count()) > 0,
            'aprobar', 'rechazar' => self::puedeFirmar($solicitud, $usuario),
            'anular' => $esSolicitante && !HheeEstados::esTerminal($solicitud->estado),
            default => false,
        };
    }

    /** Si $usuario puede firmar (aprobar/rechazar) el nivel pendiente. */
    public static function puedeFirmar(SolicitudHhee $solicitud, User $usuario): bool
    {
        $esSolicitante = (int) $solicitud->solicitante_id === (int) $usuario->id;

        return (config('hhee.permitir_autoaprobacion', false) || !$esSolicitante)
            && self::nivelAFirmar($solicitud, $usuario) !== null;
    }

    /**
     * Nivel que firmaría $usuario si aprueba/rechaza ahora: el primer nivel
     * PENDIENTE para el que tiene rol legítimo; si no tiene ninguno pero sí
     * contingencia, el primer nivel pendiente. Null si no puede firmar nada.
     * Los niveles finales van en orden: el de RRHH no se puede firmar hasta
     * que firmó gerencia general (salvo config('hhee.finales_en_paralelo')).
     */
    public static function nivelAFirmar(SolicitudHhee $solicitud, User $usuario): ?int
    {
        $pendientes = self::nivelesPendientes($solicitud);

        if (empty($pendientes)) {
            return null;
        }

        $puede = HheeAprobadores::nivelesQuePuedeFirmar($usuario, $solicitud);

        foreach ($pendientes as $nivel) {
            if (in_array($nivel, $puede, true) && HheeAprobadores::rolLegitimoParaNivel($usuario, $nivel, $solicitud) !== null) {
                return $nivel;
            }
        }

        // Contingencia: cubre cualquier nivel pendiente, salvo que esta misma
        // persona ya haya firmado otro nivel de la solicitud (ej. Martín La
        // Forgia firma su nivel y no puede, con un segundo click, firmar
        // también el de Juan Salinas: las dos firmas finales deben ser de
        // personas distintas).
        if (HheeAprobadores::tieneRolContingenciaActivo($usuario)) {
            $yaFirmo = AprobacionHhee::where('solicitud_id', $solicitud->id)
                ->where('aprobador_id', $usuario->id)
                ->where('estado', 'aprobada')
                ->exists();

            return $yaFirmo ? null : $pendientes[0];
        }

        return null;
    }

    /**
     * Texto que se agrega al aviso único de una planificación, ej.
     * "Planificación de 20 días, del 03/11/2026 al 28/11/2026."
     *
     * @param SolicitudHhee[] $solicitudes
     */
    private static function notaPlanificacion(array $solicitudes): string
    {
        $fechas = collect($solicitudes)->map(fn ($s) => Carbon::parse($s->fecha_hhee))->sort()->values();
        $cantidad = $fechas->count();

        if ($cantidad === 1) {
            return 'Planificación: 1 día (' . $fechas->first()->format('d/m/Y') . ').';
        }

        return "Planificación de {$cantidad} días, del {$fechas->first()->format('d/m/Y')} al {$fechas->last()->format('d/m/Y')}.";
    }

    // =========================================================================
    // Transiciones de estado
    // =========================================================================

    /**
     * NOTA de concurrencia (aplica a enviar/aprobar/rechazar/anular/
     * cargarHorasReales): las validaciones de OWNERSHIP (solo el
     * solicitante...) no cambian con la concurrencia (solicitante_id es
     * inmutable una vez creada la solicitud), así que se chequean con el
     * objeto tal cual llega. Pero el ESTADO sí puede cambiar entre que el
     * controller cargó $solicitud y que esta clase efectivamente escribe: dos
     * requests concurrentes sobre la MISMA solicitud (dos firmantes del mismo
     * nivel, o un rechazo en simultáneo con una aprobación) pueden pisarse. El
     * UNIQUE(solicitud_id, nivel) de hhee_aprobaciones NO protege esto: la fila
     * ya existe desde que se envía, así que firmar/rechazar es un UPDATE, no
     * un INSERT (no hay violación de constraint que abortar la segunda
     * escritura).
     *
     * Por eso cada transacción vuelve a leer la solicitud con
     * lockForUpdate() (SELECT ... FOR UPDATE: en sqlsrv emite el hint
     * correcto; en sqlite -usado en tests- Illuminate\Database\Query\Grammars\
     * SQLiteGrammar no compila ningún lock, es no-op inofensivo) y RE-RESUELVE
     * el nivel pendiente / la transición de estado a partir de esa fila recién
     * bloqueada, nunca del objeto $solicitud que recibió el método. Así, el
     * segundo firmante que llega después de que el primero ya commiteó ve el
     * estado REAL (no el que tenía en memoria al empezar) y su acción se
     * revalida contra eso: si ya no hay nada pendiente (o pasó a terminal) se
     * aborta con 422; si el nivel pendiente cambió (ej. pasó de nivel 1 a
     * nivel final) su autorización se re-evalúa para ESE nivel, así que en vez
     * de pisar la firma anterior, o bien firma legítimamente el nivel que
     * sigue, o bien es rechazado con 403 por no tener el rol de ese nivel.
     */
    private static function conLock(SolicitudHhee $solicitud): SolicitudHhee
    {
        return SolicitudHhee::where('id', $solicitud->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Comentario fijo de la firma implícita de nivel 1 (ver enviar()), para no
     * repetir el string y que HheeCircuitoTest pueda buscarlo por constante.
     */
    public const COMENTARIO_FIRMA_IMPLICITA = 'Firma implícita: el solicitante es jefe/gerente del área';

    /**
     * Comentario de las firmas automáticas de un nivel final (ver
     * firmasAutomaticas()): quien firmó el área o quien cargó la solicitud
     * también es el aprobador de ese nivel final, así no firma dos veces.
     */
    public const COMENTARIO_FIRMA_AUTOMATICA = 'Firma automática: ya firmó la solicitud como área o como solicitante';

    public static function enviar(SolicitudHhee $solicitud, User $usuario): SolicitudHhee
    {
        if ((int) $solicitud->solicitante_id !== (int) $usuario->id) {
            throw new HheeAutorizacionException('Solo el solicitante puede enviar esta solicitud.');
        }

        return DB::transaction(function () use ($solicitud, $usuario) {
            $actual = self::conLock($solicitud);

            if (!HheeEstados::puedeTransicionar($actual->estado, HheeEstados::PENDIENTE_NIVEL1)) {
                throw ValidationException::withMessages([
                    'estado' => 'La solicitud no puede enviarse desde su estado actual.',
                ]);
            }

            if ($actual->detalles()->count() < 1) {
                throw ValidationException::withMessages([
                    'detalles' => 'La solicitud debe tener al menos un empleado cargado para poder enviarse.',
                ]);
            }

            $estadoAntesDeEnviar = $actual->estado;
            $actual->estado = HheeEstados::PENDIENTE_NIVEL1;
            $actual->fecha_envio = now();
            $actual->save();

            // Solo los niveles por los que pasa este departamento (ej. Calidad
            // no tiene fila para gerencia general).
            foreach (HheeAprobadores::nivelesDeCircuito((int) $actual->departamento_id) as $nivel) {
                AprobacionHhee::updateOrCreate(
                    ['solicitud_id' => $actual->id, 'nivel' => $nivel],
                    ['estado' => 'pendiente', 'aprobador_id' => null, 'rol_aprobador' => null,
                        'es_contingencia' => false, 'comentario' => null, 'firmado_at' => null]
                );
            }

            self::registrarHistorial($actual, $usuario, 'enviada', $estadoAntesDeEnviar, $actual->estado);

            // Firma implícita de nivel 1: si el propio solicitante YA es
            // aprobador LEGÍTIMO de nivel 1 (jefe/gerente_area) para el
            // departamento de la solicitud, se autofirma en la MISMA
            // transacción y la solicitud pasa directo a la aprobación final.
            // Nunca por contingencia. El último nivel final sigue exigiendo la
            // firma de otra persona (ver firmasAutomaticas()).
            $rolLegitimoNivel1 = HheeAprobadores::rolLegitimoParaNivel($usuario, 1, $actual);

            if ($rolLegitimoNivel1 !== null) {
                $actual->aprobacionNivel(1)->firstOrFail()->update([
                    'estado' => 'aprobada',
                    'aprobador_id' => $usuario->id,
                    'rol_aprobador' => $rolLegitimoNivel1,
                    'es_contingencia' => false,
                    'comentario' => self::COMENTARIO_FIRMA_IMPLICITA,
                    'firmado_at' => now(),
                ]);

                $estadoAntesDeFirmaImplicita = $actual->estado;
                $actual->estado = HheeEstados::PENDIENTE_FINAL;
                $actual->fecha_aprobacion_nivel1 = now();
                $actual->save();

                self::registrarHistorial(
                    $actual,
                    $usuario,
                    'aprobada_nivel1',
                    $estadoAntesDeFirmaImplicita,
                    $actual->estado,
                    false,
                    self::COMENTARIO_FIRMA_IMPLICITA
                );

                self::firmasAutomaticas($actual, $usuario);

                HheeNotificador::notificarAprobadaNivel1($actual, $usuario, false, $estadoAntesDeFirmaImplicita);

                return $actual->fresh(['detalles', 'aprobaciones']);
            }

            HheeNotificador::notificarEnviada($actual, $usuario, $estadoAntesDeEnviar);

            return $actual->fresh(['detalles', 'aprobaciones']);
        });
    }

    /**
     * Firma el nivel que le corresponde a $usuario (ver nivelAFirmar()).
     * - Nivel 1 (área): la solicitud pasa a pendiente_final y se habilita el
     *   primer nivel final del departamento.
     * - Nivel final: si todavía falta otro nivel final queda en
     *   pendiente_final ("aprobación parcial") y se habilita el siguiente;
     *   cuando firma el último, queda aprobada.
     */
    public static function aprobar(SolicitudHhee $solicitud, User $usuario, ?string $comentario): SolicitudHhee
    {
        return DB::transaction(function () use ($solicitud, $usuario, $comentario) {
            $actual = self::conLock($solicitud);

            if (empty(self::nivelesPendientes($actual))) {
                throw ValidationException::withMessages([
                    'estado' => 'La solicitud no tiene (o ya no tiene) una aprobación pendiente.',
                ]);
            }

            $nivel = self::validarAutorizacionDeFirma($actual, $usuario, 'aprobar');

            $esContingencia = HheeAprobadores::esContingencia($usuario, $nivel, $actual);
            $rol = HheeAprobadores::rolConQueFirma($usuario, $nivel, $actual);

            self::firmarNivel($actual, $nivel, $usuario, $rol, $esContingencia, $comentario);

            $estadoAnterior = $actual->estado;

            if (!HheeAprobadores::esNivelFinal($nivel)) {
                $actual->estado = HheeEstados::PENDIENTE_FINAL;
                $actual->fecha_aprobacion_nivel1 = now();
                $actual->save();

                self::registrarHistorial($actual, $usuario, 'aprobada_nivel1', $estadoAnterior, $actual->estado, $esContingencia, $comentario);

                if (!$esContingencia) {
                    self::firmasAutomaticas($actual, $usuario);
                }

                HheeNotificador::notificarAprobadaNivel1($actual, $usuario, $esContingencia, $estadoAnterior);

                return $actual->fresh(['detalles', 'aprobaciones']);
            }

            if (!empty(self::nivelesPendientes($actual))) {
                // Firmó uno de los finales; falta otro. Sigue en
                // pendiente_final (no es una transición de estado).
                self::registrarHistorial($actual, $usuario, 'aprobada_parcial', $estadoAnterior, $actual->estado, $esContingencia, $comentario);

                if (!$esContingencia) {
                    self::firmasAutomaticas($actual, $usuario);
                }

                if ($actual->estado === HheeEstados::PENDIENTE_FINAL) {
                    HheeNotificador::notificarAprobacionParcial($actual, $usuario, $esContingencia, $nivel, $estadoAnterior);
                }

                return $actual->fresh(['detalles', 'aprobaciones']);
            }

            self::cerrarAprobacionFinal($actual, $usuario, $esContingencia, $comentario, $estadoAnterior);

            return $actual->fresh(['detalles', 'aprobaciones']);
        });
    }

    public static function rechazar(SolicitudHhee $solicitud, User $usuario, string $motivo): SolicitudHhee
    {
        return DB::transaction(function () use ($solicitud, $usuario, $motivo) {
            $actual = self::conLock($solicitud);

            if (empty(self::nivelesPendientes($actual))) {
                throw ValidationException::withMessages([
                    'estado' => 'La solicitud no tiene (o ya no tiene) una aprobación pendiente para rechazar.',
                ]);
            }

            $nivel = self::validarAutorizacionDeFirma($actual, $usuario, 'rechazar');

            $esContingencia = HheeAprobadores::esContingencia($usuario, $nivel, $actual);
            $rol = HheeAprobadores::rolConQueFirma($usuario, $nivel, $actual);

            AprobacionHhee::updateOrCreate(
                ['solicitud_id' => $actual->id, 'nivel' => $nivel],
                [
                    'estado' => 'rechazada',
                    'aprobador_id' => $usuario->id,
                    'rol_aprobador' => $rol,
                    'es_contingencia' => $esContingencia,
                    'comentario' => $motivo,
                    'firmado_at' => now(),
                ]
            );

            $estadoAnterior = $actual->estado;
            $actual->estado = HheeEstados::RECHAZADA;
            $actual->fecha_rechazo = now();
            $actual->rechazado_por_id = $usuario->id;
            $actual->motivo_rechazo = $motivo;
            $actual->save();

            self::registrarHistorial($actual, $usuario, 'rechazada', $estadoAnterior, $actual->estado, $esContingencia, $motivo);

            HheeNotificador::notificarRechazada($actual, $usuario, $esContingencia, $estadoAnterior);

            return $actual->fresh(['detalles', 'aprobaciones']);
        });
    }

    /**
     * Marca aprobada la fila de hhee_aprobaciones de ese nivel (la crea si
     * falta: solicitudes enviadas con el circuito viejo de 2 niveles no
     * tienen fila para el nivel 3).
     */
    private static function firmarNivel(SolicitudHhee $solicitud, int $nivel, User $usuario, ?string $rol, bool $esContingencia, ?string $comentario): void
    {
        AprobacionHhee::updateOrCreate(
            ['solicitud_id' => $solicitud->id, 'nivel' => $nivel],
            [
                'estado' => 'aprobada',
                'aprobador_id' => $usuario->id,
                'rol_aprobador' => $rol,
                'es_contingencia' => $esContingencia,
                'comentario' => $comentario,
                'firmado_at' => now(),
            ]
        );
    }

    /**
     * Después de una firma: firma automáticamente los niveles finales que
     * siguen si quien acaba de firmar ($firmante) o el solicitante es su
     * aprobador LEGÍTIMO, así nadie firma dos veces la misma solicitud. Sigue
     * mientras pueda (los finales van en orden).
     *
     * El nivel superior (gerencia de RRHH) solo lo cubre $firmante, y solo si
     * no es el solicitante (salvo config('hhee.permitir_autoaprobacion')).
     * Caso real: en RRHH Martín La Forgia es el gerente del área y además el
     * de RRHH; firma una vez y la solicitud queda aprobada.
     *
     * Nunca por contingencia. Si no queda nada pendiente, la solicitud queda
     * aprobada.
     */
    private static function firmasAutomaticas(SolicitudHhee $actual, User $firmante): void
    {
        $superior = HheeAprobadores::nivelSuperior();
        $firmanteEsSolicitante = (int) $firmante->id === (int) $actual->solicitante_id;
        $puedeCubrirSuperior = !$firmanteEsSolicitante || config('hhee.permitir_autoaprobacion', false);

        do {
            $firmoAlguno = false;

            foreach (self::nivelesPendientes($actual) as $nivel) {
                $candidatos = $nivel === $superior
                    ? collect($puedeCubrirSuperior ? [$firmante] : [])
                    : collect([$firmante, $actual->solicitante])->filter()->unique('id');

                foreach ($candidatos as $candidato) {
                    $rol = HheeAprobadores::rolLegitimoParaNivel($candidato, $nivel, $actual);

                    if ($rol === null) {
                        continue;
                    }

                    self::firmarNivel($actual, $nivel, $candidato, $rol, false, self::COMENTARIO_FIRMA_AUTOMATICA);
                    self::registrarHistorial($actual, $candidato, 'aprobada_parcial', $actual->estado, $actual->estado, false, self::COMENTARIO_FIRMA_AUTOMATICA);
                    $firmoAlguno = true;

                    break;
                }
            }
        } while ($firmoAlguno && !empty(self::nivelesPendientes($actual)));

        if (empty(self::nivelesPendientes($actual))) {
            self::cerrarAprobacionFinal($actual, $firmante, false, self::COMENTARIO_FIRMA_AUTOMATICA, $actual->estado);
        }
    }

    private static function cerrarAprobacionFinal(SolicitudHhee $actual, User $usuario, bool $esContingencia, ?string $comentario, string $estadoAnterior): void
    {
        $actual->estado = HheeEstados::APROBADA;
        $actual->fecha_aprobacion_final = now();
        $actual->save();

        self::registrarHistorial($actual, $usuario, 'aprobada_final', $estadoAnterior, $actual->estado, $esContingencia, $comentario);

        HheeNotificador::notificarAprobadaFinal($actual, $usuario, $esContingencia, $estadoAnterior);
    }

    public static function anular(SolicitudHhee $solicitud, User $usuario): SolicitudHhee
    {
        if ((int) $solicitud->solicitante_id !== (int) $usuario->id) {
            throw new HheeAutorizacionException('Solo el solicitante puede anular esta solicitud.');
        }

        return DB::transaction(function () use ($solicitud, $usuario) {
            $actual = self::conLock($solicitud);

            if (HheeEstados::esTerminal($actual->estado)) {
                throw ValidationException::withMessages([
                    'estado' => 'No se puede anular una solicitud que ya está en un estado terminal.',
                ]);
            }

            $estadoAnterior = $actual->estado;
            $actual->estado = HheeEstados::ANULADA;
            $actual->save();

            self::registrarHistorial($actual, $usuario, 'anulada', $estadoAnterior, $actual->estado);

            HheeNotificador::notificarAnulada($actual, $usuario, $estadoAnterior);

            return $actual->fresh(['detalles', 'aprobaciones']);
        });
    }

    /**
     * Carga las horas reales por empleado (post-aprobación) y cierra la
     * solicitud. $detallesReales: [['detalle_id' => .., 'horas_reales' => ..,
     * 'fecha_realizacion' => ..], ...] (un solo número de horas por empleado,
     * ya no desglosado por tipo).
     *
     * Exige cobertura COMPLETA (un detalle_id por cada fila de
     * hhee_solicitud_detalles de la solicitud, ver validarHorasReales()): si
     * faltara alguno, quedaría en 0 para siempre (la solicitud pasa a
     * 'cerrada', que es terminal, y no hay forma de recargar horas reales
     * después).
     */
    public static function cargarHorasReales(SolicitudHhee $solicitud, array $detallesReales, User $usuario): SolicitudHhee
    {
        if ((int) $solicitud->solicitante_id !== (int) $usuario->id) {
            throw new HheeAutorizacionException('Solo el solicitante puede cargar las horas reales de esta solicitud.');
        }

        return DB::transaction(function () use ($solicitud, $detallesReales, $usuario) {
            $actual = self::conLock($solicitud);

            if ($actual->estado !== HheeEstados::APROBADA) {
                throw ValidationException::withMessages([
                    'estado' => 'Solo se pueden cargar horas reales de una solicitud aprobada.',
                ]);
            }

            self::validarHorasReales($actual, $detallesReales);

            foreach ($detallesReales as $detalleReal) {
                $detalle = $actual->detalles()->find($detalleReal['detalle_id']);

                $detalle->update([
                    'horas_reales' => $detalleReal['horas_reales'] ?? 0,
                    'fecha_realizacion' => $detalleReal['fecha_realizacion'],
                ]);
            }

            self::recalcularTotales($actual);

            self::registrarHistorial($actual, $usuario, 'horas_reales_cargadas', HheeEstados::APROBADA, HheeEstados::APROBADA);

            $estadoAnterior = $actual->estado;
            $actual->estado = HheeEstados::CERRADA;
            $actual->fecha_cierre = now();
            $actual->save();

            self::registrarHistorial($actual, $usuario, 'cerrada', $estadoAnterior, $actual->estado);

            HheeNotificador::notificarCerrada($actual, $usuario, $estadoAnterior);

            return $actual->fresh(['detalles', 'aprobaciones']);
        });
    }

    // =========================================================================
    // Cálculo de horas (un solo total por empleado, sin desglose por tipo)
    // =========================================================================

    /**
     * Horas entre $desde y $hasta (formato "H:i"). Ya NO recibe un flag
     * "cruza medianoche": se infiere solo del horario, según
     * cruzaMedianoche($desde, $hasta) ($hasta <= $desde). Casos:
     * - $hasta > $desde: turno normal dentro del mismo día.
     * - $hasta < $desde: se asume que cruza medianoche (se le suma un día a
     *   $hasta antes de restar). Ej: 22:00 -> 02:00 = 4hs.
     * - $hasta === $desde: horario inválido (no se puede saber si es un
     *   turno de 0hs o de 24hs) -> ValidationException (422).
     *
     * $index (si se pasa) arma la clave "detalles.$index" del error de
     * horario inválido, para que el front pueda marcar la fila puntual del
     * formulario (mismo patrón que tenía validarDesglose(), ya eliminado).
     */
    public static function calcularHoras(string $desde, string $hasta, $index = null): float
    {
        if ($desde === $hasta) {
            $clave = $index === null ? 'detalles' : "detalles.$index";

            throw ValidationException::withMessages([
                $clave => 'Horario inválido: la hora de inicio y la hora de fin no pueden ser iguales.',
            ]);
        }

        $inicio = Carbon::createFromFormat('H:i', $desde);
        $fin = Carbon::createFromFormat('H:i', $hasta);

        if (self::cruzaMedianoche($desde, $hasta)) {
            $fin->addDay();
        }

        $minutos = (int) $inicio->diffInMinutes($fin, true);

        return round($minutos / 60, 2);
    }

    /**
     * True si el turno cruza medianoche ($hasta <= $desde). Comparación de
     * STRINGS a propósito (sin Carbon): al venir validado como "H:i" de 24hs
     * con cero-padding (date_format:H:i), el orden lexicográfico coincide
     * exactamente con el orden horario, así que no hace falta parsear fechas
     * para esto. Se persiste como dato informativo en
     * hhee_solicitud_detalles.cruza_medianoche (ya no es un input del
     * usuario, ver guardarDetalles()).
     */
    public static function cruzaMedianoche(string $desde, string $hasta): bool
    {
        return $hasta <= $desde;
    }

    /**
     * Horas TEÓRICAS de un detalle: calcularHoras(hora_desde, hora_hasta) +
     * tope config('hhee.max_horas_por_empleado') (422 si lo supera).
     * Reemplaza a validarDesglose() (eliminado): ya no hay desglose por tipo
     * de hora que el cliente pueda mandar mal, el backend calcula el ÚNICO
     * número de horas_teoricas a partir del horario.
     */
    public static function calcularHorasTeoricas(array $detalle, $index = null): float
    {
        $horas = self::calcularHoras($detalle['hora_desde'], $detalle['hora_hasta'], $index);

        $clave = $index === null ? 'detalles' : "detalles.$index";
        $maxHoras = (float) config('hhee.max_horas_por_empleado', 12);

        if ($horas > $maxHoras) {
            throw ValidationException::withMessages([
                $clave => "\"{$detalle['nombre']}\" supera el máximo de {$maxHoras} horas permitidas por empleado.",
            ]);
        }

        return $horas;
    }

    /**
     * Valida el payload de horas REALES (POST .../horas-reales) contra los
     * detalles reales de $solicitud (requiere DB: consulta
     * $solicitud->detalles()):
     * - Cobertura COMPLETA: todos los detalle_id de la solicitud deben venir
     *   en el payload (si falta alguno, quedaría en 0 para siempre porque la
     *   solicitud pasa a 'cerrada', que es terminal).
     * - Ningún detalle_id ajeno (que no pertenezca a esta solicitud).
     * - Por cada detalle, horas_reales (un solo número, ya no desglosado por
     *   tipo) no puede superar config('hhee.max_horas_por_empleado').
     * Lanza ValidationException (422) si no cumple.
     */
    public static function validarHorasReales(SolicitudHhee $solicitud, array $detallesReales): void
    {
        $idsSolicitud = $solicitud->detalles()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $idsPayload = collect($detallesReales)->pluck('detalle_id')->map(fn ($id) => (int) $id)->all();

        $idsAjenos = array_values(array_diff($idsPayload, $idsSolicitud));
        if (!empty($idsAjenos)) {
            throw ValidationException::withMessages([
                'detalles' => 'Uno o más detalle_id no pertenecen a esta solicitud: ' . implode(', ', $idsAjenos) . '.',
            ]);
        }

        $idsFaltantes = array_values(array_diff($idsSolicitud, $idsPayload));
        if (!empty($idsFaltantes)) {
            throw ValidationException::withMessages([
                'detalles' => 'Faltan cargar las horas reales de todos los empleados de la solicitud (detalle_id faltantes: ' . implode(', ', $idsFaltantes) . ').',
            ]);
        }

        $maxHoras = (float) config('hhee.max_horas_por_empleado', 12);

        foreach ($detallesReales as $i => $detalleReal) {
            $horas = (float) ($detalleReal['horas_reales'] ?? 0);

            if ($horas > $maxHoras) {
                throw ValidationException::withMessages([
                    "detalles.$i" => "El detalle {$detalleReal['detalle_id']} supera el máximo de {$maxHoras} horas reales permitidas por empleado.",
                ]);
            }
        }
    }

    /**
     * Niveles pendientes de firma según el estado de la solicitud:
     * - pendiente_nivel1 -> [1].
     * - pendiente_final -> el próximo nivel final que le corresponde al
     *   departamento y todavía no está aprobado (los finales van en orden).
     *   Con config('hhee.finales_en_paralelo') son todos los que faltan.
     * - cualquier otro estado -> [] (nada pendiente).
     *
     * @return int[]
     */
    public static function nivelesPendientes(SolicitudHhee $solicitud): array
    {
        if ($solicitud->estado === HheeEstados::PENDIENTE_NIVEL1) {
            return [1];
        }

        if ($solicitud->estado !== HheeEstados::PENDIENTE_FINAL) {
            return [];
        }

        return self::finalesSinFirmar($solicitud);
    }

    /**
     * Niveles finales que todavía faltan firmar, sin mirar el estado de la
     * solicitud (para avisar a quién esperaba la firma de una solicitud que
     * se acaba de anular). En orden: solo el próximo, salvo con finales en
     * paralelo.
     *
     * @return int[]
     */
    public static function finalesSinFirmar(SolicitudHhee $solicitud): array
    {
        $aprobados = AprobacionHhee::where('solicitud_id', $solicitud->id)
            ->where('estado', 'aprobada')
            ->pluck('nivel')
            ->map(fn ($nivel) => (int) $nivel)
            ->all();

        $faltan = array_values(array_diff(
            HheeAprobadores::nivelesFinalesDe((int) $solicitud->departamento_id),
            $aprobados
        ));

        if (HheeAprobadores::finalesEnParalelo()) {
            return $faltan;
        }

        return array_slice($faltan, 0, 1);
    }

    /**
     * Primer nivel pendiente (compatibilidad: flags.nivel_pendiente). Con la
     * etapa final en paralelo puede haber más de uno: ver nivelesPendientes().
     */
    public static function nivelPendiente(SolicitudHhee $solicitud): ?int
    {
        return self::nivelesPendientes($solicitud)[0] ?? null;
    }

    public static function recalcularTotales(SolicitudHhee $solicitud): void
    {
        $detalles = $solicitud->detalles()->get();

        $solicitud->total_horas_teoricas = round($detalles->sum(fn ($detalle) => (float) $detalle->horas_teoricas), 2);
        $solicitud->total_horas_reales = round($detalles->sum(fn ($detalle) => (float) $detalle->horas_reales), 2);
        $solicitud->total_empleados = $detalles->count();
        $solicitud->save();
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /**
     * Solo de group leader para arriba (o habilitados a mano) arman
     * solicitudes. Ver App\Support\HheePermisos.
     */
    private static function validarPuedeCargar(User $usuario): void
    {
        if (!HheePermisos::puedeCargar($usuario)) {
            throw new HheeAutorizacionException('No tiene permisos para cargar solicitudes de horas extras (solo group leader o superior).');
        }
    }

    /**
     * Valida el horario+tope de CADA detalle (calcularHorasTeoricas()) y que
     * no haya dos filas para el mismo empleado en la misma solicitud. Si la
     * fila viene de la nómina (trae legajo) se compara por legajo; si se
     * escribió a mano, por nombre normalizado.
     */
    private static function validarDetalles(array $detalles): void
    {
        $vistos = [];

        foreach ($detalles as $i => $detalle) {
            self::calcularHorasTeoricas($detalle, $i);

            $legajo = trim((string) ($detalle['legajo'] ?? ''));
            $clave = $legajo !== ''
                ? 'legajo:' . $legajo
                : 'nombre:' . mb_strtolower(trim($detalle['nombre']));

            if (isset($vistos[$clave])) {
                throw ValidationException::withMessages([
                    "detalles.$i" => "El empleado \"{$detalle['nombre']}\" está duplicado en la solicitud.",
                ]);
            }

            $vistos[$clave] = true;
        }
    }

    private static function guardarDetalles(SolicitudHhee $solicitud, array $detalles): void
    {
        foreach ($detalles as $i => $detalle) {
            $legajo = trim((string) ($detalle['legajo'] ?? ''));

            $solicitud->detalles()->create([
                // Legajo de la nómina de RRHH (si el empleado se eligió de
                // ahí); null si el nombre se escribió a mano.
                'legajo' => $legajo !== '' ? $legajo : null,
                'nombre' => $detalle['nombre'],
                'user_id' => $detalle['user_id'] ?? null,
                'motivo' => $detalle['motivo'],
                'necesita_transporte' => (bool) ($detalle['necesita_transporte'] ?? false),
                'localidad' => $detalle['localidad'] ?? null,
                'hora_desde' => $detalle['hora_desde'],
                'hora_hasta' => $detalle['hora_hasta'],
                // cruza_medianoche y horas_teoricas son 100% derivados del
                // horario, nunca input del usuario (ver calcularHoras()/
                // cruzaMedianoche()/calcularHorasTeoricas()).
                'cruza_medianoche' => self::cruzaMedianoche($detalle['hora_desde'], $detalle['hora_hasta']),
                'horas_teoricas' => self::calcularHorasTeoricas($detalle, $i),
                'orden' => $i,
            ]);
        }
    }

    /**
     * Autoriza que $usuario pueda firmar (aprobar/rechazar) $nivel de
     * $solicitud: debe estar en HheeAprobadores::nivelesQuePuedeFirmar(), y si
     * es el propio solicitante, config('hhee.permitir_autoaprobacion') debe
     * estar en true.
     */
    private static function validarAutorizacionDeFirma(SolicitudHhee $solicitud, User $usuario, string $accion): int
    {
        $esSolicitante = (int) $solicitud->solicitante_id === (int) $usuario->id;

        if ($esSolicitante && !config('hhee.permitir_autoaprobacion', false)) {
            throw new HheeAutorizacionException("No puede {$accion} su propia solicitud.");
        }

        $nivel = self::nivelAFirmar($solicitud, $usuario);

        if ($nivel === null) {
            throw new HheeAutorizacionException("No tiene permisos para {$accion} este nivel de la solicitud.");
        }

        return $nivel;
    }

    /**
     * Si algún empleado tiene un motivo de config('hhee.motivos_requieren_observacion')
     * (hoy "Otros"), las observaciones de la solicitud son obligatorias para
     * explicar el motivo.
     */
    private static function validarObservacionesPorMotivo(array $datos): void
    {
        $motivosConObservacion = (array) config('hhee.motivos_requieren_observacion', []);

        $requiere = collect($datos['detalles'] ?? [])
            ->contains(fn ($detalle) => in_array($detalle['motivo'] ?? null, $motivosConObservacion, true));

        if ($requiere && trim((string) ($datos['observaciones'] ?? '')) === '') {
            throw ValidationException::withMessages([
                'observaciones' => 'Con el motivo "Otros" las observaciones son obligatorias: explicá el motivo de las horas extras.',
            ]);
        }
    }

    private static function registrarHistorial(
        SolicitudHhee $solicitud,
        User $usuario,
        string $accion,
        ?string $estadoAnterior,
        ?string $estadoNuevo,
        bool $esContingencia = false,
        ?string $comentario = null
    ): void {
        HheeHistorial::create([
            'solicitud_id' => $solicitud->id,
            'user_id' => $usuario->id,
            'accion' => $accion,
            'estado_anterior' => $estadoAnterior,
            'estado_nuevo' => $estadoNuevo,
            'es_contingencia' => $esContingencia,
            'comentario' => $comentario,
            'created_at' => now(),
        ]);
    }
}
