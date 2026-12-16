<?php

namespace App\Support;

use App\Models\Departamento;
use App\Models\HheeRolAprobacion;
use App\Models\SolicitudHhee;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Única fuente de verdad de autorización de aprobadores de HHEE. Cruza los
 * roles ACTIVOS de hhee_roles_aprobacion contra la matriz nivel -> roles de
 * config('hhee.niveles'). Los controllers/HheeFlujo NUNCA deben repetir esta
 * lógica a mano.
 *
 * Reglas (ver config/hhee.php):
 * - Cada nivel matchea si departamento_id de la fila es NULL (alcance global)
 *   o igual al departamento_id de la solicitud.
 * - Reemplazo departamental (config('hhee.niveles_reemplazo_departamental')):
 *   en esos niveles, si un departamento tiene un aprobador PROPIO (fila con
 *   ese departamento_id), los globales NO firman ese departamento.
 * - Niveles omitidos (config('hhee.niveles_omitidos_por_departamento')):
 *   algunos departamentos no pasan por ciertos niveles. Ej.: Calidad, RRHH y
 *   Finanzas no pasan por Juan Salinas (nivel 2).
 * - Etapa final (config('hhee.niveles_finales')): esos niveles se firman en
 *   orden, cuando ya firmó el nivel 1 (o en paralelo si
 *   config('hhee.finales_en_paralelo')).
 * - contingencia: puede firmar CUALQUIER nivel pendiente. Si el usuario
 *   además tiene el rol legítimo para ese nivel, la firma es "normal".
 * - Autoaprobación: la valida App\Support\HheeFlujo, no esta clase.
 *
 * Diseño interno: los métodos "por usuario" (pegan a la base) son delgados y
 * delegan el matching en los métodos "...DeRoles()/...EnRoles()", que son
 * PUROS (reciben una Collection de roles + primitivos), testeables sin DB.
 */
class HheeAprobadores
{
    // =========================================================================
    // Configuración del circuito
    // =========================================================================

    /** @return int[] todos los niveles configurados, ordenados. */
    public static function niveles(): array
    {
        $niveles = array_map('intval', array_keys(config('hhee.niveles', [])));
        sort($niveles);

        return $niveles;
    }

    /**
     * Niveles de la etapa final (estado pendiente_final), que se firman en
     * paralelo. Si no está configurado, el último nivel (circuito viejo).
     *
     * @return int[]
     */
    public static function nivelesFinales(): array
    {
        $niveles = self::niveles();
        $finales = array_map('intval', (array) config('hhee.niveles_finales', []));
        $finales = array_values(array_intersect($finales, $niveles));

        if (empty($finales)) {
            return empty($niveles) ? [] : [max($niveles)];
        }

        sort($finales);

        return $finales;
    }

    /**
     * Nivel superior (el último de la etapa final: gerencia de RRHH). Solo se
     * firma automáticamente en casos acotados (ver HheeFlujo::firmasAutomaticas()).
     */
    public static function nivelSuperior(): ?int
    {
        $finales = self::nivelesFinales();

        return empty($finales) ? null : max($finales);
    }

    /** True si los niveles finales se firman todos juntos, sin orden. */
    public static function finalesEnParalelo(): bool
    {
        return (bool) config('hhee.finales_en_paralelo', false);
    }

    /**
     * Niveles finales por los que pasa una solicitud de ese departamento, en
     * orden (sin los omitidos para el departamento).
     *
     * @return int[]
     */
    public static function nivelesFinalesDe(?int $departamentoId): array
    {
        $omitidos = self::nivelesOmitidosPara($departamentoId);

        return array_values(array_diff(self::nivelesFinales(), $omitidos));
    }

    /**
     * Todos los niveles del circuito de una solicitud de ese departamento:
     * el de área y los finales que le corresponden.
     *
     * @return int[]
     */
    public static function nivelesDeCircuito(?int $departamentoId): array
    {
        $noFinales = array_values(array_diff(self::niveles(), self::nivelesFinales()));

        return array_merge($noFinales, self::nivelesFinalesDe($departamentoId));
    }

    /**
     * Niveles que un departamento NO firma (config
     * 'niveles_omitidos_por_departamento').
     *
     * @return int[]
     */
    public static function nivelesOmitidosPara(?int $departamentoId): array
    {
        if ($departamentoId === null) {
            return [];
        }

        $omitidos = [];
        foreach (self::departamentosOmitidosPorNivel() as $nivel => $ids) {
            if (in_array((int) $departamentoId, $ids, true)) {
                $omitidos[] = $nivel;
            }
        }

        return $omitidos;
    }

    /**
     * nivel -> ids de los departamentos que no pasan por ese nivel. Los
     * departamentos se configuran por nombre y se comparan sin mayúsculas ni
     * tildes ("Producción" = "produccion").
     *
     * @return array<int, int[]>
     */
    public static function departamentosOmitidosPorNivel(): array
    {
        $config = (array) config('hhee.niveles_omitidos_por_departamento', []);

        if (empty($config)) {
            return [];
        }

        $departamentos = Departamento::query()->select('id', 'nombre')->get()
            ->map(fn ($d) => ['id' => (int) $d->id, 'nombre' => self::normalizarNombre((string) $d->nombre)]);

        $resultado = [];
        foreach ($config as $nivel => $nombres) {
            $buscados = array_map(fn ($n) => self::normalizarNombre((string) $n), (array) $nombres);

            $resultado[(int) $nivel] = $departamentos
                ->filter(fn ($d) => in_array($d['nombre'], $buscados, true))
                ->pluck('id')
                ->values()
                ->all();
        }

        return $resultado;
    }

    private static function normalizarNombre(string $nombre): string
    {
        return mb_strtolower(trim(Str::ascii($nombre)));
    }

    public static function esNivelFinal(int $nivel): bool
    {
        return in_array($nivel, self::nivelesFinales(), true);
    }

    public static function etiquetaNivel(int $nivel): string
    {
        $labels = config('hhee.niveles_labels', []);

        if (isset($labels[$nivel])) {
            return $labels[$nivel];
        }

        return $nivel === 1 ? 'Firma de área' : 'Aprobación final';
    }

    /**
     * Catálogo de niveles para el front: [{nivel, label, final}].
     */
    public static function catalogoNiveles(): array
    {
        return array_map(fn (int $nivel) => [
            'nivel' => $nivel,
            'label' => self::etiquetaNivel($nivel),
            'final' => self::esNivelFinal($nivel),
        ], self::niveles());
    }

    // =========================================================================
    // API pública "por usuario" (pegan a la base: consultan hhee_roles_aprobacion)
    // =========================================================================

    /**
     * Niveles que el usuario puede firmar para ESTA solicitud puntual, ya sea
     * por rol legítimo o por contingencia (sin mirar qué está pendiente: eso
     * lo resuelve HheeFlujo::nivelAFirmar()).
     *
     * @return int[]
     */
    public static function nivelesQuePuedeFirmar(User $usuario, SolicitudHhee $solicitud): array
    {
        return self::nivelesDeRoles(
            self::rolesActivosDeUsuario($usuario),
            (int) $solicitud->departamento_id,
            self::reemplazosDepartamentales()
        );
    }

    /**
     * True si, PARA ESE NIVEL puntual, el usuario firma por contingencia (no
     * tiene el rol legítimo del nivel pero sí el rol 'contingencia' activo).
     */
    public static function esContingencia(User $usuario, int $nivel, SolicitudHhee $solicitud): bool
    {
        return self::esContingenciaDeRoles(
            self::rolesActivosDeUsuario($usuario),
            $nivel,
            (int) $solicitud->departamento_id,
            self::reemplazosDepartamentales()
        );
    }

    /**
     * Rol con el que el usuario firmaría ese nivel: el legítimo si lo tiene,
     * o 'contingencia'. Null si no puede firmar ese nivel en absoluto.
     */
    public static function rolConQueFirma(User $usuario, int $nivel, SolicitudHhee $solicitud): ?string
    {
        $roles = self::rolesActivosDeUsuario($usuario);

        $rolLegitimo = self::rolLegitimoDeRoles($roles, $nivel, (int) $solicitud->departamento_id, self::reemplazosDepartamentales());
        if ($rolLegitimo !== null) {
            return $rolLegitimo;
        }

        return self::tieneRolContingenciaEnRoles($roles) ? config('hhee.rol_contingencia', 'contingencia') : null;
    }

    /**
     * Rol LEGÍTIMO (nunca contingencia) con el que el usuario firmaría ese
     * nivel para esta solicitud. Usado por las firmas automáticas (ver
     * HheeFlujo::firmasAutomaticas()), que jamás se disparan por contingencia.
     */
    public static function rolLegitimoParaNivel(User $usuario, int $nivel, SolicitudHhee $solicitud): ?string
    {
        return self::rolLegitimoDeRoles(
            self::rolesActivosDeUsuario($usuario),
            $nivel,
            (int) $solicitud->departamento_id,
            self::reemplazosDepartamentales()
        );
    }

    /**
     * Usuarios con rol ACTIVO y LEGÍTIMO para ese nivel y departamento (sin
     * contingencia): destinatarios de "pendiente de tu firma". Respeta el
     * reemplazo departamental.
     */
    public static function aprobadoresDeNivel(int $nivel, ?int $departamentoId): Collection
    {
        $rolesNivel = config("hhee.niveles.$nivel", []);

        if (empty($rolesNivel)) {
            return collect();
        }

        $tienePropio = in_array((int) $departamentoId, self::reemplazosDepartamentales()[$nivel] ?? [], true);

        $userIds = HheeRolAprobacion::query()
            ->whereIn('rol', $rolesNivel)
            ->where('activo', true)
            ->where(function ($q) use ($departamentoId, $tienePropio) {
                $q->where('departamento_id', $departamentoId);

                if (!$tienePropio) {
                    $q->orWhereNull('departamento_id');
                }
            })
            ->pluck('user_id')
            ->unique();

        return User::whereIn('id', $userIds)->get();
    }

    /** True si el usuario tiene al menos un rol de aprobación activo. */
    public static function esAprobador(User $usuario): bool
    {
        return self::rolesActivosDeUsuario($usuario)->isNotEmpty();
    }

    /**
     * True si el usuario ve TODAS las solicitudes (no borrador) sin filtro de
     * departamento: contingencia, o algún rol de aprobación global
     * (departamento_id NULL).
     */
    public static function tieneAlcanceGlobal(User $usuario): bool
    {
        $roles = self::rolesActivosDeUsuario($usuario);

        if (self::tieneRolContingenciaEnRoles($roles)) {
            return true;
        }

        $rolesDeNiveles = collect(config('hhee.niveles', []))->flatten()->all();

        return $roles->contains(fn ($rolFila) => $rolFila->departamento_id === null
            && in_array($rolFila->rol, $rolesDeNiveles, true));
    }

    /**
     * Departamentos (ids únicos) en los que el usuario tiene algún rol de
     * aprobación de alcance acotado (cualquier nivel). Para visibilidad.
     */
    public static function departamentosConRol(User $usuario): Collection
    {
        $rolesDeNiveles = collect(config('hhee.niveles', []))->flatten()->all();

        return self::rolesActivosDeUsuario($usuario)
            ->filter(fn ($rolFila) => $rolFila->departamento_id !== null && in_array($rolFila->rol, $rolesDeNiveles, true))
            ->pluck('departamento_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    public static function tieneRolContingenciaActivo(User $usuario): bool
    {
        return self::tieneRolContingenciaEnRoles(self::rolesActivosDeUsuario($usuario));
    }

    /**
     * Alcance del usuario para UN nivel: ['global' => bool, 'departamentos' =>
     * int[]] según sus filas legítimas de ese nivel (sin contingencia). Usado
     * por AlcanceHhee::aplicarPendientesDeMiFirma().
     */
    public static function alcanceDeNivel(User $usuario, int $nivel): array
    {
        $rolesNivel = config("hhee.niveles.$nivel", []);
        $filas = self::rolesActivosDeUsuario($usuario)->filter(fn ($f) => in_array($f->rol, $rolesNivel, true));

        return [
            'global' => $filas->contains(fn ($f) => $f->departamento_id === null),
            'departamentos' => $filas->whereNotNull('departamento_id')->pluck('departamento_id')
                ->map(fn ($id) => (int) $id)->unique()->values()->all(),
        ];
    }

    /**
     * Niveles que el usuario puede firmar EN GENERAL (sin una solicitud
     * puntual). Para el catálogo del front ('mis_niveles').
     */
    public static function nivelesGenerales(User $usuario): array
    {
        $roles = self::rolesActivosDeUsuario($usuario);

        if (self::tieneRolContingenciaEnRoles($roles)) {
            return self::niveles();
        }

        $niveles = [];
        foreach (config('hhee.niveles', []) as $nivel => $rolesNivel) {
            if ($roles->contains(fn ($rolFila) => in_array($rolFila->rol, $rolesNivel, true))) {
                $niveles[] = (int) $nivel;
            }
        }

        return collect($niveles)->unique()->sort()->values()->all();
    }

    /** True si es aprobador de nivel 1 en al menos un departamento (o global). */
    public static function esAprobadorNivel1(User $usuario): bool
    {
        $alcance = self::alcanceDeNivel($usuario, 1);

        return $alcance['global'] || !empty($alcance['departamentos']);
    }

    /** True si tiene una fila de nivel 1 con departamento_id NULL. */
    public static function esAprobadorNivel1Global(User $usuario): bool
    {
        return self::alcanceDeNivel($usuario, 1)['global'];
    }

    /** Departamentos para los que es aprobador de nivel 1 con alcance acotado. */
    public static function departamentosNivel1(User $usuario): Collection
    {
        return collect(self::alcanceDeNivel($usuario, 1)['departamentos']);
    }

    /** True si tiene un rol legítimo de algún nivel final. */
    public static function esAprobadorNivelFinal(User $usuario): bool
    {
        foreach (self::nivelesFinales() as $nivel) {
            $alcance = self::alcanceDeNivel($usuario, $nivel);
            if ($alcance['global'] || !empty($alcance['departamentos'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * nivel -> ids de departamento que tienen un aprobador PROPIO activo en
     * ese nivel, solo para los niveles con reemplazo departamental.
     *
     * @return array<int, int[]>
     */
    public static function reemplazosDepartamentales(): array
    {
        $reemplazos = [];

        foreach ((array) config('hhee.niveles_reemplazo_departamental', []) as $nivel) {
            $nivel = (int) $nivel;
            $rolesNivel = config("hhee.niveles.$nivel", []);

            $reemplazos[$nivel] = empty($rolesNivel) ? [] : HheeRolAprobacion::query()
                ->whereIn('rol', $rolesNivel)
                ->where('activo', true)
                ->whereNotNull('departamento_id')
                ->pluck('departamento_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return $reemplazos;
    }

    // =========================================================================
    // Lógica PURA (sin DB). Cada fila de $roles necesita ->rol y
    // ->departamento_id. $reemplazos: nivel -> deptos con aprobador propio
    // (ver reemplazosDepartamentales()); vacío = sin reemplazo.
    // =========================================================================

    public static function nivelesDeRoles(Collection $roles, ?int $departamentoId, array $reemplazos = []): array
    {
        if (self::tieneRolContingenciaEnRoles($roles)) {
            return self::niveles();
        }

        $niveles = [];
        foreach (self::niveles() as $nivel) {
            if (self::rolLegitimoDeRoles($roles, $nivel, $departamentoId, $reemplazos) !== null) {
                $niveles[] = $nivel;
            }
        }

        return $niveles;
    }

    public static function esContingenciaDeRoles(Collection $roles, int $nivel, ?int $departamentoId, array $reemplazos = []): bool
    {
        if (self::rolLegitimoDeRoles($roles, $nivel, $departamentoId, $reemplazos) !== null) {
            return false;
        }

        return self::tieneRolContingenciaEnRoles($roles);
    }

    /**
     * Primer rol (en el orden de config('hhee.niveles.N')) que la Collection
     * matchea para ese nivel y departamento. Una fila global no matchea si el
     * departamento tiene aprobador propio en un nivel con reemplazo.
     */
    public static function rolLegitimoDeRoles(Collection $roles, int $nivel, ?int $departamentoId, array $reemplazos = []): ?string
    {
        $rolesNivel = config("hhee.niveles.$nivel", []);
        $globalReemplazado = $departamentoId !== null
            && in_array((int) $departamentoId, $reemplazos[$nivel] ?? [], true);

        foreach ($rolesNivel as $rolBuscado) {
            $match = $roles->first(function ($rolFila) use ($rolBuscado, $departamentoId, $globalReemplazado) {
                if ($rolFila->rol !== $rolBuscado) {
                    return false;
                }

                if ($rolFila->departamento_id === null) {
                    return !$globalReemplazado;
                }

                return (int) $rolFila->departamento_id === (int) $departamentoId;
            });

            if ($match) {
                return $rolBuscado;
            }
        }

        return null;
    }

    public static function tieneRolContingenciaEnRoles(Collection $roles): bool
    {
        $rolContingencia = config('hhee.rol_contingencia', 'contingencia');

        return $roles->contains(fn ($rolFila) => $rolFila->rol === $rolContingencia);
    }

    // =========================================================================
    // Helpers internos
    // =========================================================================

    /** Roles de aprobación ACTIVOS del usuario (tabla chica, sin memoizar). */
    private static function rolesActivosDeUsuario(User $usuario): Collection
    {
        return HheeRolAprobacion::where('user_id', $usuario->id)->where('activo', true)->get();
    }
}
