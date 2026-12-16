<?php

namespace App\Support;

use App\Jobs\SendHheeMailJob;
use App\Mail\HheeEstadoCambiadoMail;
use App\Mail\HheePendienteFirmaMail;
use App\Models\AprobacionHhee;
use App\Models\HheeRolAprobacion;
use App\Models\Notificacion;
use App\Models\SolicitudHhee;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Notificaciones (campana en `notificaciones` + mail en cola) del módulo
 * HHEE. Única fuente de verdad de "quién se entera de qué" (ver spec del
 * módulo); App\Support\HheeFlujo SOLO llama a estos métodos, nunca arma una
 * notificación a mano.
 *
 * Matriz de notificaciones:
 * - enviar          -> campana+mail a aprobadores N1 del depto; campana al solicitante.
 * - aprobar N1      -> campana+mail a TODOS los aprobadores finales (en paralelo); campana al solicitante.
 * - aprobar un final (falta otro) -> campana al solicitante.
 * - aprobar final   -> campana+mail al solicitante; campana al aprobador N1.
 * - rechazar        -> campana+mail al solicitante; campana a quienes ya firmaron.
 * - anular          -> campana a aprobadores del nivel pendiente.
 * - cerrada (horas reales) -> campana a RRHH (rol rrhh).
 *
 * El mail SIEMPRE se despacha por App\Jobs\SendHheeMailJob (cola 'database').
 * Nunca se llama a Mail::send()/Mail::to()->send() de forma síncrona.
 */
class HheeNotificador
{
    // Agrupado de avisos para las acciones sobre una planificación por rango
    // de fechas (ver agrupar()).
    private static bool $agrupando = false;
    /** @var array<string, \Closure> primer aviso de cada tipo, a repetir al final */
    private static array $diferidas = [];
    private static ?string $nota = null;

    /**
     * Ejecuta $accion juntando los avisos: en vez de un aviso (campana + mail)
     * por cada solicitud de una planificación, se manda UNO solo por tipo
     * (el de la primera solicitud), con el texto de $nota($resultado)
     * agregado (ej. "Planificación de 20 días, del ... al ..."). Así un
     * aprobador no recibe 20 mails por una carga de 20 días.
     */
    public static function agrupar(\Closure $accion, \Closure $nota)
    {
        if (self::$agrupando) {
            return $accion();
        }

        self::$agrupando = true;
        self::$diferidas = [];

        try {
            $resultado = $accion();
            $diferidas = self::$diferidas;
        } finally {
            self::$agrupando = false;
            self::$diferidas = [];
        }

        if ($diferidas) {
            self::$nota = $nota($resultado);

            try {
                foreach ($diferidas as $notificar) {
                    $notificar();
                }
            } finally {
                self::$nota = null;
            }
        }

        return $resultado;
    }

    /**
     * Dentro de agrupar(): guarda el primer aviso de cada tipo y devuelve
     * true (el caller no notifica ahora). Fuera de agrupar(): false.
     */
    private static function diferir(string $tipo, \Closure $notificar): bool
    {
        if (!self::$agrupando) {
            return false;
        }

        self::$diferidas[$tipo] ??= $notificar;

        return true;
    }

    public static function notificarEnviada(SolicitudHhee $solicitud, User $actor, string $estadoAnterior): void
    {
        if (self::diferir('notificarEnviada', fn () => self::notificarEnviada($solicitud, $actor, $estadoAnterior))) {
            return;
        }

        $aprobadoresN1 = HheeAprobadores::aprobadoresDeNivel(1, $solicitud->departamento_id);

        self::campana($aprobadoresN1, $actor, $solicitud, self::mensajePendiente($solicitud, 1), $estadoAnterior);
        self::mail($aprobadoresN1, $actor, fn () => new HheePendienteFirmaMail($solicitud, $actor, 1));

        self::campana(
            collect([$solicitud->solicitante]),
            $actor,
            $solicitud,
            "Tu solicitud HHEE #{$solicitud->id} fue enviada y está pendiente de aprobación.",
            $estadoAnterior
        );
    }

    public static function notificarAprobadaNivel1(SolicitudHhee $solicitud, User $actor, bool $esContingencia, string $estadoAnterior): void
    {
        if (self::diferir('notificarAprobadaNivel1', fn () => self::notificarAprobadaNivel1($solicitud, $actor, $esContingencia, $estadoAnterior))) {
            return;
        }

        // Si las firmas automáticas ya completaron todo, el aviso lo da
        // notificarAprobadaFinal().
        if ($solicitud->estado !== HheeEstados::PENDIENTE_FINAL) {
            return;
        }

        // Se avisa a quien tiene que firmar ahora: el próximo nivel final
        // (ej. Juan Salinas, o Martín La Forgia en Calidad). Con finales en
        // paralelo, a todos los que faltan.
        self::avisarPendientes($solicitud, $actor, $esContingencia, $estadoAnterior);

        self::campana(
            collect([$solicitud->solicitante]),
            $actor,
            $solicitud,
            "Tu solicitud HHEE #{$solicitud->id} fue aprobada en nivel 1 (firma de área) y sigue en aprobación final.",
            $estadoAnterior,
            $esContingencia
        );
    }

    /**
     * Firmó uno de los niveles finales y todavía falta otro: "pendiente de tu
     * firma" (campana + mail) a quien firma ahora (con finales en orden: ej.
     * firmó Juan Salinas, le toca a Martín La Forgia) y aviso (solo campana)
     * al solicitante con lo que falta.
     */
    public static function notificarAprobacionParcial(SolicitudHhee $solicitud, User $actor, bool $esContingencia, int $nivel, string $estadoAnterior): void
    {
        if (self::diferir('notificarAprobacionParcial', fn () => self::notificarAprobacionParcial($solicitud, $actor, $esContingencia, $nivel, $estadoAnterior))) {
            return;
        }

        // En paralelo, los que faltan ya fueron avisados cuando firmó el área.
        if (!HheeAprobadores::finalesEnParalelo()) {
            self::avisarPendientes($solicitud, $actor, $esContingencia, $estadoAnterior);
        }

        $faltan = collect(HheeFlujo::nivelesPendientes($solicitud))
            ->map(fn ($n) => HheeAprobadores::etiquetaNivel($n))
            ->implode(' y ');

        self::campana(
            collect([$solicitud->solicitante]),
            $actor,
            $solicitud,
            "Tu solicitud HHEE #{$solicitud->id} fue firmada por {$actor->name}. Falta: {$faltan}.",
            $estadoAnterior,
            $esContingencia
        );
    }

    public static function notificarAprobadaFinal(SolicitudHhee $solicitud, User $actor, bool $esContingencia, string $estadoAnterior): void
    {
        if (self::diferir('notificarAprobadaFinal', fn () => self::notificarAprobadaFinal($solicitud, $actor, $esContingencia, $estadoAnterior))) {
            return;
        }

        $solicitante = collect([$solicitud->solicitante]);

        self::campana(
            $solicitante,
            $actor,
            $solicitud,
            "Tu solicitud HHEE #{$solicitud->id} fue aprobada. Ya podés cargar las horas reales.",
            $estadoAnterior,
            $esContingencia
        );
        self::mail($solicitante, $actor, fn () => new HheeEstadoCambiadoMail($solicitud, $actor, HheeEstados::APROBADA, $esContingencia));

        $aprobadorNivel1 = self::aprobadorQueFirmoNivel($solicitud, 1);

        if ($aprobadorNivel1) {
            self::campana(
                collect([$aprobadorNivel1]),
                $actor,
                $solicitud,
                "La solicitud HHEE #{$solicitud->id} que aprobaste en nivel 1 fue aprobada en forma final.",
                $estadoAnterior
            );
        }
    }

    public static function notificarRechazada(SolicitudHhee $solicitud, User $actor, bool $esContingencia, string $estadoAnterior): void
    {
        if (self::diferir('notificarRechazada', fn () => self::notificarRechazada($solicitud, $actor, $esContingencia, $estadoAnterior))) {
            return;
        }

        $solicitante = collect([$solicitud->solicitante]);

        self::campana(
            $solicitante,
            $actor,
            $solicitud,
            "Tu solicitud HHEE #{$solicitud->id} fue rechazada: {$solicitud->motivo_rechazo}",
            $estadoAnterior,
            $esContingencia
        );
        self::mail($solicitante, $actor, fn () => new HheeEstadoCambiadoMail(
            $solicitud,
            $actor,
            HheeEstados::RECHAZADA,
            $esContingencia,
            $solicitud->motivo_rechazo
        ));

        $yaFirmaron = self::aprobadoresQueYaFirmaron($solicitud);
        self::campana(
            $yaFirmaron,
            $actor,
            $solicitud,
            "La solicitud HHEE #{$solicitud->id} que firmaste fue rechazada.",
            $estadoAnterior,
            $esContingencia
        );
    }

    public static function notificarAnulada(SolicitudHhee $solicitud, User $actor, string $estadoAnterior): void
    {
        if (self::diferir('notificarAnulada', fn () => self::notificarAnulada($solicitud, $actor, $estadoAnterior))) {
            return;
        }

        $nivelesPendientes = match ($estadoAnterior) {
            HheeEstados::PENDIENTE_NIVEL1 => [1],
            // El nivel final que estaba esperando la firma.
            HheeEstados::PENDIENTE_FINAL => HheeFlujo::finalesSinFirmar($solicitud),
            default => [],
        };

        if (empty($nivelesPendientes)) {
            // Se anuló desde borrador o aprobada: no había ninguna firma
            // pendiente esperando por esta solicitud, nadie que avisar.
            return;
        }

        $aprobadores = collect($nivelesPendientes)
            ->flatMap(fn ($nivel) => HheeAprobadores::aprobadoresDeNivel($nivel, $solicitud->departamento_id));

        self::campana(
            $aprobadores,
            $actor,
            $solicitud,
            "La solicitud HHEE #{$solicitud->id}, pendiente de tu firma, fue anulada por el solicitante.",
            $estadoAnterior
        );
    }

    public static function notificarCerrada(SolicitudHhee $solicitud, User $actor, string $estadoAnterior): void
    {
        if (self::diferir('notificarCerrada', fn () => self::notificarCerrada($solicitud, $actor, $estadoAnterior))) {
            return;
        }

        $rolCierre = config('hhee.rol_notificacion_cierre', 'rrhh');

        $idsDestinatarios = HheeRolAprobacion::where('rol', $rolCierre)->where('activo', true)->pluck('user_id')->unique();
        $usuariosDestino = User::whereIn('id', $idsDestinatarios)->get();

        self::campana(
            $usuariosDestino,
            $actor,
            $solicitud,
            "Se cargaron las horas reales de la solicitud HHEE #{$solicitud->id} y quedó cerrada.",
            $estadoAnterior
        );
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /** "Pendiente de tu firma" (campana + mail) a los aprobadores de los niveles pendientes. */
    private static function avisarPendientes(SolicitudHhee $solicitud, User $actor, bool $esContingencia, string $estadoAnterior): void
    {
        foreach (HheeFlujo::nivelesPendientes($solicitud) as $nivel) {
            $aprobadores = HheeAprobadores::aprobadoresDeNivel($nivel, $solicitud->departamento_id);

            self::campana($aprobadores, $actor, $solicitud, self::mensajePendiente($solicitud, $nivel), $estadoAnterior, $esContingencia);
            self::mail($aprobadores, $actor, fn () => new HheePendienteFirmaMail($solicitud, $actor, $nivel));
        }
    }

    private static function mensajePendiente(SolicitudHhee $solicitud, int $nivel): string
    {
        $etiquetaNivel = $nivel === 1 ? 'firma de área' : 'aprobación final - ' . HheeAprobadores::etiquetaNivel($nivel);

        return "La solicitud HHEE #{$solicitud->id} está pendiente de tu firma ({$etiquetaNivel}).";
    }

    private static function aprobadorQueFirmoNivel(SolicitudHhee $solicitud, int $nivel): ?User
    {
        $aprobacion = AprobacionHhee::where('solicitud_id', $solicitud->id)->where('nivel', $nivel)->first();

        return $aprobacion && $aprobacion->aprobador_id ? User::find($aprobacion->aprobador_id) : null;
    }

    private static function aprobadoresQueYaFirmaron(SolicitudHhee $solicitud): Collection
    {
        $ids = AprobacionHhee::where('solicitud_id', $solicitud->id)
            ->where('estado', 'aprobada')
            ->pluck('aprobador_id')
            ->filter()
            ->unique();

        return User::whereIn('id', $ids)->get();
    }

    /**
     * Crea las filas de campana (tabla notificaciones, tipo='hhee'). Deduplica
     * destinatarios y nunca notifica al actor (quien ejecutó la acción). Si
     * $esContingencia, agrega el sufijo "(firma por contingencia)" al mensaje.
     *
     * $estadoAnterior SIEMPRE se recibe explícito del caller (HheeFlujo, que lo
     * capturó ANTES de mutar $solicitud->estado): usar
     * $solicitud->getOriginal('estado') acá sería un bug, porque para cuando
     * HheeFlujo llama a este notificador ya hizo ->save() de la solicitud, y
     * getOriginal() después de save() devuelve los valores YA sincronizados
     * (o sea, iguales al estado nuevo), no el estado real anterior.
     */
    private static function campana(
        Collection $destinatarios,
        User $actor,
        SolicitudHhee $solicitud,
        string $mensaje,
        string $estadoAnterior,
        bool $esContingencia = false
    ): void {
        $mensajeFinal = $esContingencia ? "{$mensaje} (firma por contingencia)" : $mensaje;

        if (self::$nota) {
            $mensajeFinal = "{$mensajeFinal} " . self::$nota;
        }

        self::destinatariosUnicos($destinatarios, $actor)->each(function (User $destinatario) use ($actor, $solicitud, $mensajeFinal, $estadoAnterior) {
            Notificacion::create([
                'orden_trabajo_id' => null,
                'solicitud_hhee_id' => $solicitud->id,
                'tipo' => 'hhee',
                'usuario_creador_id' => $destinatario->id,
                'usuario_mantenimiento_id' => $actor->id,
                'estado_anterior' => $estadoAnterior,
                'estado_nuevo' => $solicitud->estado,
                'mensaje' => $mensajeFinal,
                'leido' => false,
            ]);
        });
    }

    /**
     * Despacha el mail a cada destinatario único (sin el actor, y solo si
     * tiene email cargado). SIEMPRE con ->afterCommit(): si en el futuro
     * cambia QUEUE_CONNECTION a un driver que no sea síncrono con la
     * transacción (hoy 'database', que ya solo hace visible el job al
     * commitear), este flag blinda igual contra dispatchar el mail de una
     * transacción que después terminó haciendo rollback.
     */
    private static function mail(Collection $destinatarios, User $actor, \Closure $fabricaMailable): void
    {
        $nota = self::$nota;

        self::destinatariosUnicos($destinatarios, $actor)->each(function (User $destinatario) use ($fabricaMailable, $nota) {
            if (!$destinatario->email) {
                return;
            }

            $mailable = $fabricaMailable($destinatario);
            if ($nota && property_exists($mailable, 'nota')) {
                $mailable->nota = $nota;
            }

            SendHheeMailJob::dispatch($destinatario->email, $mailable)->afterCommit();
        });
    }

    private static function destinatariosUnicos(Collection $destinatarios, User $actor): Collection
    {
        return $destinatarios->filter()->unique('id')->reject(fn (User $u) => (int) $u->id === (int) $actor->id);
    }
}
