<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Nómina de personal para cargar HHEE, armada con dos fuentes:
 *
 *  - Members (operarios, calidad, PC, mantenimiento…): Tablero Asistencias,
 *    GET {hhee.nomina.tablero_api}/employees, solo los activos. SOLO GET: los
 *    POST de esa API cambian asignaciones reales.
 *  - Oficina: los usuarios del Sistema OT (tabla users).
 *
 * Si alguien está en las dos, queda una sola vez (la del Tablero) vinculada a
 * su usuario del sistema. El Tablero no tiene legajo: esas filas van sin él.
 *
 * Si el Tablero no responde, la nómina sigue con los de oficina y un aviso. Lo
 * leído del Tablero se cachea unos minutos (solo cuando la lectura salió bien).
 */
class HheeNomina
{
    private const CACHE_KEY = 'hhee:nomina:tablero:v1';

    /** Departamentos del Tablero con su nombre lindo (las claves sin tildes ni dígitos). */
    private const NOMBRES_DEPARTAMENTO = [
        'PRODUCCION' => 'Producción',
        'INGENIERIA' => 'Ingeniería',
        'CALIDAD' => 'Calidad',
        'MANTENIMIENTO' => 'Mantenimiento',
    ];

    /**
     * @return array{disponible: bool, avisos: string[], empleados: array<int, array{legajo: ?string, user_id: ?int, nombre: string, puesto: ?string, departamento: string, origen: string}>}
     */
    public static function obtener(): array
    {
        $members = self::members();
        $oficina = self::oficina();
        $avisos = [];

        if ($members === null) {
            $avisos[] = 'No se pudo leer el Tablero de Asistencias: por ahora solo aparece el personal de oficina.';
            $members = [];
        }

        // Los de oficina que ya están en el Tablero no se repiten: se vincula su usuario.
        $porClave = [];
        foreach ($members as $i => $member) {
            $porClave[self::claveNombre($member['nombre'])] = $i;
        }

        foreach ($oficina as $usuario) {
            $clave = self::claveNombre($usuario['nombre']);

            if (isset($porClave[$clave])) {
                $members[$porClave[$clave]]['user_id'] ??= $usuario['user_id'];

                continue;
            }

            $members[] = $usuario;
            $porClave[$clave] = array_key_last($members);
        }

        usort($members, fn ($a, $b) => [self::orden($a['departamento']), self::orden($a['nombre'])]
            <=> [self::orden($b['departamento']), self::orden($b['nombre'])]);

        return [
            'disponible' => $members !== [],
            'avisos' => $avisos,
            'empleados' => array_values($members),
        ];
    }

    public static function limpiarCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** Members activos del Tablero, o null si no se pudo leer. */
    private static function members(): ?array
    {
        $url = rtrim((string) config('hhee.nomina.tablero_api'), '/');

        if ($url === '') {
            return null;
        }

        $cacheado = Cache::get(self::CACHE_KEY);
        if (is_array($cacheado)) {
            return $cacheado;
        }

        try {
            $respuesta = Http::acceptJson()
                ->timeout(max((int) config('hhee.nomina.timeout', 10), 1))
                ->get("{$url}/employees");

            $filas = $respuesta->successful() ? $respuesta->json() : null;

            if (!is_array($filas)) {
                throw new \RuntimeException("HTTP {$respuesta->status()}");
            }
        } catch (\Throwable $e) {
            Log::warning('HHEE: no se pudo leer la nómina del Tablero Asistencias: ' . $e->getMessage());

            return null;
        }

        $members = self::desdeTablero($filas);

        $minutos = max((int) config('hhee.nomina.cache_minutos', 10), 0);
        if ($minutos > 0) {
            Cache::put(self::CACHE_KEY, $members, now()->addMinutes($minutos));
        }

        return $members;
    }

    private static function desdeTablero(array $filas): array
    {
        $excluir = array_map(fn ($n) => self::claveNombre($n), config('hhee.nomina.excluir', []));
        $vistos = [];
        $members = [];

        foreach ($filas as $fila) {
            if (!is_array($fila) || !($fila['activo'] ?? false)) {
                continue;
            }

            // En el Tablero el nombre completo está en "email"; las cuentas
            // genéricas (logistica@…, calidad@…) tienen un email de verdad.
            $nombre = self::limpiarNombre((string) ($fila['email'] ?? ''));
            $clave = self::claveNombre($nombre);

            if ($nombre === '' || str_contains($nombre, '@') || in_array($clave, $excluir, true) || isset($vistos[$clave])) {
                continue;
            }
            $vistos[$clave] = true;

            $members[] = [
                'legajo' => null,
                'user_id' => null,
                'nombre' => self::titulo($nombre),
                'puesto' => self::puestoTablero($fila),
                'departamento' => self::departamentoTablero($fila),
                'origen' => 'tablero',
            ];
        }

        return $members;
    }

    /** Personal de oficina: los usuarios del Sistema OT. */
    private static function oficina(): array
    {
        return User::query()
            ->with('departamento:id,nombre')
            ->get(['id', 'name', 'rol', 'departamento_id'])
            ->map(fn (User $u) => [
                'legajo' => null,
                'user_id' => (int) $u->id,
                'nombre' => self::limpiarNombre((string) $u->name),
                'puesto' => $u->rol ? Str::ucfirst(str_replace('_', ' ', (string) $u->rol)) : null,
                'departamento' => self::nombreConocido((string) $u->departamento?->nombre) ?: 'Sin sector',
                'origen' => 'oficina',
            ])
            ->filter(fn ($e) => $e['nombre'] !== '')
            ->values()
            ->all();
    }

    /**
     * Producción se agrupa por área (Costura, Corte, MH…) para que coincida
     * con el sector de la solicitud; el resto por departamento.
     */
    private static function departamentoTablero(array $fila): string
    {
        $departamento = self::sinTildes((string) ($fila['departamento'] ?? ''));
        $departamento = trim(preg_replace('/\d+/', '', $departamento));
        $area = trim((string) ($fila['area'] ?? ''));

        // El Tablero a veces manda "null" como texto.
        $departamento = $departamento === 'NULL' ? '' : $departamento;
        $area = strtoupper($area) === 'NULL' ? '' : $area;

        if (($departamento === 'PRODUCCION' || $departamento === '') && $area !== '') {
            return self::nombreSector($area);
        }

        return $departamento !== '' ? self::nombreSector($departamento) : 'Sin sector';
    }

    /** Nombre de departamento del sistema, con tilde si es uno conocido ("Produccion" -> "Producción"). */
    private static function nombreConocido(string $nombre): string
    {
        $nombre = trim($nombre);

        return self::NOMBRES_DEPARTAMENTO[self::sinTildes($nombre)] ?? $nombre;
    }

    private static function nombreSector(string $nombre): string
    {
        $clave = self::sinTildes($nombre);

        if (isset(self::NOMBRES_DEPARTAMENTO[$clave])) {
            return self::NOMBRES_DEPARTAMENTO[$clave];
        }

        // Siglas (PC, IT, MH) quedan en mayúsculas.
        return mb_strlen($nombre) <= 3 ? mb_strtoupper($nombre) : self::titulo($nombre);
    }

    /** "M2 · TL · Turno A": línea asignada, si es TL/GL y el turno. */
    private static function puestoTablero(array $fila): ?string
    {
        $partes = [];

        $linea = $fila['linea']['linea']['codigo'] ?? null;
        if (is_string($linea) && trim($linea) !== '') {
            $partes[] = trim($linea);
        }
        if ((string) ($fila['gl'] ?? '') === '1') {
            $partes[] = 'GL';
        } elseif ((string) ($fila['tl'] ?? '') === '1') {
            $partes[] = 'TL';
        }
        $turno = trim((string) ($fila['turno'] ?? ''));
        if ($turno !== '') {
            $partes[] = "Turno {$turno}";
        }

        return $partes ? implode(' · ', $partes) : null;
    }

    private static function limpiarNombre(string $nombre): string
    {
        return trim(preg_replace('/\s+/u', ' ', $nombre));
    }

    private static function titulo(string $texto): string
    {
        return mb_convert_case(mb_strtolower($texto), MB_CASE_TITLE, 'UTF-8');
    }

    private static function sinTildes(string $texto): string
    {
        return mb_strtoupper(trim(Str::ascii($texto)));
    }

    /**
     * Clave para reconocer a la misma persona en las dos fuentes: el Tablero
     * escribe "APELLIDO NOMBRE" y el sistema "Nombre Apellido", así que se
     * comparan las palabras sin importar el orden, las mayúsculas ni las tildes.
     */
    private static function claveNombre(string $nombre): string
    {
        $palabras = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($nombre)), -1, PREG_SPLIT_NO_EMPTY);
        sort($palabras);

        return implode(' ', $palabras);
    }

    private static function orden(string $texto): string
    {
        return strtolower(Str::ascii($texto));
    }
}
