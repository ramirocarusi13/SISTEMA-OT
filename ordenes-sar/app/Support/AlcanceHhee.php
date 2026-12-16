<?php

namespace App\Support;

use App\Models\SolicitudHhee;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alcance de solicitudes HHEE por permisos (espejo de App\Support\AlcanceOrdenes
 * para el dominio de órdenes de trabajo). Reglas:
 *
 * - Los borradores (estado='borrador') SOLO los ve su dueño (solicitante_id).
 * - El solicitante ve SIEMPRE sus propias solicitudes, en cualquier estado.
 * - Aprobador de cualquier nivel con alcance global (fila con departamento_id
 *   NULL) o contingencia: ve TODAS las solicitudes no borrador.
 * - Aprobador con alcance acotado (fila con departamento_id): ve las no
 *   borrador de esos departamentos (ej. Florencia Civitate, las de Calidad).
 * - Cualquier otro usuario: solo ve las propias.
 */
class AlcanceHhee
{
    /**
     * Aplica el filtro de alcance sobre un query builder de SolicitudHhee.
     */
    public static function aplicar(Builder $query, User $usuario): Builder
    {
        if (HheeAprobadores::tieneAlcanceGlobal($usuario)) {
            return $query->where(function (Builder $q) use ($usuario) {
                $q->where('estado', '!=', HheeEstados::BORRADOR)
                    ->orWhere('solicitante_id', $usuario->id);
            });
        }

        $departamentos = HheeAprobadores::departamentosConRol($usuario);

        if ($departamentos->isNotEmpty()) {
            return $query->where(function (Builder $q) use ($usuario, $departamentos) {
                $q->where('solicitante_id', $usuario->id)
                    ->orWhere(function (Builder $qq) use ($departamentos) {
                        $qq->where('estado', '!=', HheeEstados::BORRADOR)
                            ->whereIn('departamento_id', $departamentos->all());
                    });
            });
        }

        return $query->where('solicitante_id', $usuario->id);
    }

    /**
     * Versión "por instancia" de aplicar(): true si el usuario puede ver esta
     * solicitud puntual (mismas reglas, evaluadas en PHP).
     */
    public static function puedeVer(User $usuario, SolicitudHhee $solicitud): bool
    {
        if ((int) $solicitud->solicitante_id === (int) $usuario->id) {
            return true;
        }

        if ($solicitud->estado === HheeEstados::BORRADOR) {
            // Un borrador ajeno nunca es visible, sin importar rol de aprobador.
            return false;
        }

        if (HheeAprobadores::tieneAlcanceGlobal($usuario)) {
            return true;
        }

        return HheeAprobadores::departamentosConRol($usuario)->contains((int) $solicitud->departamento_id);
    }

    /**
     * Filtra $query a las solicitudes REALMENTE pendientes de LA FIRMA de
     * $usuario (GET /api/hhee/pendientes y filtro solo_pendientes_mias). A
     * diferencia de aplicar() (visibilidad), acá cada nivel se habilita por
     * separado:
     * - Nivel 1: estado pendiente_nivel1 en su alcance de nivel 1.
     * - Cada nivel final: estado pendiente_final, en su alcance de ESE nivel,
     *   solo para los departamentos que pasan por ese nivel (Juan Salinas no
     *   ve las de Calidad, RRHH ni Finanzas), solo si ESE nivel todavía no
     *   está firmado y, como los finales van en orden, solo si ya firmaron los
     *   anteriores (a Martín La Forgia le aparece cuando firmó Juan, o
     *   directo después del gerente en Calidad, RRHH y Finanzas).
     * - contingencia: cualquier solicitud con firmas pendientes.
     *
     * Excluye las propias salvo config('hhee.permitir_autoaprobacion').
     */
    public static function aplicarPendientesDeMiFirma(Builder $query, User $usuario): Builder
    {
        $tieneContingencia = HheeAprobadores::tieneRolContingenciaActivo($usuario);
        $reemplazos = HheeAprobadores::reemplazosDepartamentales();
        $omitidos = HheeAprobadores::departamentosOmitidosPorNivel();
        $finales = HheeAprobadores::nivelesFinales();
        $enParalelo = HheeAprobadores::finalesEnParalelo();

        $condiciones = [];

        foreach (HheeAprobadores::niveles() as $nivel) {
            $alcance = HheeAprobadores::alcanceDeNivel($usuario, $nivel);

            if ($alcance['global'] || !empty($alcance['departamentos'])) {
                $condiciones[$nivel] = $alcance;
            }
        }

        if (!$tieneContingencia && empty($condiciones)) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function (Builder $q) use ($tieneContingencia, $condiciones, $reemplazos, $usuario, $omitidos, $finales, $enParalelo) {
            if ($tieneContingencia) {
                // Todo lo que tenga firmas pendientes, salvo aquello que ya
                // firmó él mismo (si quiere cubrir otro nivel por
                // contingencia lo hace desde el detalle, no se le insiste en
                // la bandeja).
                $q->orWhere(fn (Builder $qq) => $qq
                    ->whereIn('estado', [HheeEstados::PENDIENTE_NIVEL1, HheeEstados::PENDIENTE_FINAL])
                    ->whereDoesntHave('aprobaciones', fn (Builder $a) => $a
                        ->where('aprobador_id', $usuario->id)
                        ->where('estado', 'aprobada')));

                return;
            }

            foreach ($condiciones as $nivel => $alcance) {
                $q->orWhere(function (Builder $qq) use ($nivel, $alcance, $reemplazos, $omitidos, $finales, $enParalelo) {
                    if (HheeAprobadores::esNivelFinal($nivel)) {
                        $qq->where('estado', HheeEstados::PENDIENTE_FINAL)
                            ->whereDoesntHave('aprobaciones', fn (Builder $a) => $a
                                ->where('nivel', $nivel)
                                ->where('estado', 'aprobada'));

                        // Departamentos que no pasan por este nivel.
                        if (!empty($omitidos[$nivel])) {
                            $qq->whereNotIn('departamento_id', $omitidos[$nivel]);
                        }

                        // En orden: cada final anterior tiene que estar
                        // firmado, o ser un nivel que el departamento saltea.
                        if (!$enParalelo) {
                            foreach ($finales as $anterior) {
                                if ($anterior >= $nivel) {
                                    break;
                                }

                                $qq->where(function (Builder $previo) use ($anterior, $omitidos) {
                                    $previo->whereHas('aprobaciones', fn (Builder $a) => $a
                                        ->where('nivel', $anterior)
                                        ->where('estado', 'aprobada'));

                                    if (!empty($omitidos[$anterior])) {
                                        $previo->orWhereIn('departamento_id', $omitidos[$anterior]);
                                    }
                                });
                            }
                        }
                    } else {
                        $qq->where('estado', HheeEstados::PENDIENTE_NIVEL1);
                    }

                    if ($alcance['global']) {
                        $reemplazados = $reemplazos[$nivel] ?? [];

                        if (!empty($reemplazados)) {
                            $qq->where(function (Builder $d) use ($reemplazados, $alcance) {
                                $d->whereNotIn('departamento_id', $reemplazados);

                                if (!empty($alcance['departamentos'])) {
                                    $d->orWhereIn('departamento_id', $alcance['departamentos']);
                                }
                            });
                        }
                    } else {
                        $qq->whereIn('departamento_id', $alcance['departamentos']);
                    }
                });
            }
        });

        if (!config('hhee.permitir_autoaprobacion', false)) {
            $query->where('solicitante_id', '!=', $usuario->id);
        }

        return $query;
    }
}
