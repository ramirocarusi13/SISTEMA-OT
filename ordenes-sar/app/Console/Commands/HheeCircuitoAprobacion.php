<?php

namespace App\Console\Commands;

use App\Models\Departamento;
use App\Models\HheeRolAprobacion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Asigna las personas del circuito de firmas de HHEE (ver config/hhee.php),
 * que se firma EN ORDEN:
 *
 *   1. Firma de área: el gerente de cada departamento. Los de Producción,
 *      Mantenimiento, PC, etc. ya los cargó HheeRolesSeeder y no se tocan.
 *      Acá se asegura a los de los departamentos especiales:
 *        - Calidad: Florencia Civitate.
 *        - RRHH: Martín La Forgia.
 *        - Finanzas: Cintia Sánchez.
 *   2. Gerencia general: Juan Salinas, global (Calidad, RRHH y Finanzas no
 *      pasan por este nivel).
 *   3. Gerencia de RRHH: Martín La Forgia, global.
 *
 * También desactiva la fila vieja de Florencia como "aprobador final" de
 * Calidad (del circuito anterior), y avisa si hay otros gerentes de área
 * activos en Calidad, RRHH o Finanzas (no los desactiva: decidilo vos).
 *
 * Busca a cada persona por email (--salinas, --civitate, --laforgia,
 * --sanchez) o, si no se pasa, por nombre. Idempotente. Con --dry-run muestra
 * qué haría sin escribir nada.
 *
 *   php artisan hhee:circuito-aprobacion --dry-run
 *   php artisan hhee:circuito-aprobacion --salinas=juan.salinas@empresa.com
 */
class HheeCircuitoAprobacion extends Command
{
    protected $signature = 'hhee:circuito-aprobacion
        {--salinas= : Email de Juan Salinas}
        {--civitate= : Email de Florencia Civitate}
        {--laforgia= : Email de Martín La Forgia}
        {--sanchez= : Email de Cintia Sánchez}
        {--departamento-qc=Calidad : Nombre del departamento de Calidad}
        {--departamento-rrhh=RRHH : Nombre del departamento de RRHH}
        {--departamento-finanzas=Finanzas : Nombre del departamento de Finanzas}
        {--dry-run : Mostrar los cambios sin aplicarlos}';

    protected $description = 'Asigna el circuito de firmas de HHEE (gerentes de Calidad/RRHH/Finanzas, Salinas y La Forgia)';

    private bool $dryRun = false;

    public function handle(): int
    {
        $this->dryRun = (bool) $this->option('dry-run');

        $qc = $this->departamento($this->option('departamento-qc'));
        $rrhh = $this->departamento($this->option('departamento-rrhh'));
        $finanzas = $this->departamento($this->option('departamento-finanzas'));

        $salinas = $this->persona('Juan Salinas', $this->option('salinas'), ['%juan%salinas%', '%salinas%']);
        $civitate = $this->persona('Florencia Civitate', $this->option('civitate'), ['%florencia%civitate%', '%civitate%']);
        $laforgia = $this->persona('Martín La Forgia', $this->option('laforgia'), ['%mart%la%forgia%', '%laforgia%', '%la forgia%']);
        $sanchez = $this->persona('Cintia Sánchez', $this->option('sanchez'), ['%cintia%s_nchez%', '%cintia%sanchez%']);

        $faltantes = 0;

        DB::transaction(function () use ($qc, $rrhh, $finanzas, $salinas, $civitate, $laforgia, $sanchez, &$faltantes) {
            $asignaciones = [
                ['Florencia Civitate', $civitate, 'gerente_area', $qc, $this->option('departamento-qc')],
                ['Martín La Forgia', $laforgia, 'gerente_area', $rrhh, $this->option('departamento-rrhh')],
                ['Cintia Sánchez', $sanchez, 'gerente_area', $finanzas, $this->option('departamento-finanzas')],
                ['Juan Salinas', $salinas, 'aprobador_final', 'global', null],
                ['Martín La Forgia', $laforgia, 'gerencia_general', 'global', null],
            ];

            foreach ($asignaciones as [$nombre, $usuario, $rol, $departamento, $nombreDepartamento]) {
                if (!$usuario) {
                    $faltantes++;
                    $this->warn("✗ {$nombre}: no existe como usuario del Sistema OT. Crealo y volvé a correr el comando (o pasá su email).");

                    continue;
                }

                if ($departamento === null) {
                    $faltantes++;
                    $this->warn("✗ {$nombre}: no existe el departamento \"{$nombreDepartamento}\" en el Sistema OT.");

                    continue;
                }

                $this->asignar($usuario, $rol, $departamento === 'global' ? null : $departamento);
            }

            // Circuito anterior: Florencia era aprobadora final de Calidad. Ya no
            // hace falta (Calidad saltea gerencia general).
            if ($qc) {
                HheeRolAprobacion::where('rol', 'aprobador_final')
                    ->where('departamento_id', $qc->id)
                    ->where('activo', true)
                    ->get()
                    ->each(function (HheeRolAprobacion $fila) use ($qc) {
                        $nombre = optional(User::find($fila->user_id))->name ?? "usuario {$fila->user_id}";
                        $this->info("− Desactivo {$nombre} como aprobador_final (solo {$qc->nombre}): Calidad ya no pasa por gerencia general.");

                        if (!$this->dryRun) {
                            $fila->update(['activo' => false]);
                        }
                    });
            }

            // Otros gerentes de área en los departamentos especiales.
            foreach ([[$qc, $civitate], [$rrhh, $laforgia], [$finanzas, $sanchez]] as [$departamento, $esperado]) {
                if (!$departamento) {
                    continue;
                }

                $otros = HheeRolAprobacion::whereIn('rol', ['jefe', 'gerente_area'])
                    ->where('departamento_id', $departamento->id)
                    ->where('activo', true)
                    ->when($esperado, fn ($q) => $q->where('user_id', '!=', $esperado->id))
                    ->pluck('user_id');

                if ($otros->isNotEmpty()) {
                    $nombres = User::whereIn('id', $otros)->pluck('name')->implode(', ');
                    $this->warn("! En {$departamento->nombre} también pueden poner la firma de área: {$nombres}. Si no corresponde, desactivalos en hhee_roles_aprobacion.");
                }
            }
        });

        if ($this->dryRun) {
            $this->comment('Dry-run: no se escribió nada.');
        }

        return $faltantes > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function asignar(User $usuario, string $rol, ?Departamento $departamento): void
    {
        $clave = ['user_id' => $usuario->id, 'rol' => $rol, 'departamento_id' => $departamento?->id];
        $alcance = $departamento ? "solo {$departamento->nombre}" : 'global';
        $fila = HheeRolAprobacion::where($clave)->first();

        if ($fila && $fila->activo) {
            $this->line("= {$usuario->name}: ya es {$rol} ({$alcance}).");

            return;
        }

        $this->info(($fila ? '↻ Reactivo' : '+ Asigno') . " {$usuario->name} como {$rol} ({$alcance}).");

        if ($this->dryRun) {
            return;
        }

        HheeRolAprobacion::updateOrCreate($clave, [
            'activo' => true,
            'observacion' => 'Circuito HHEE en orden (hhee:circuito-aprobacion)',
        ]);
    }

    /** Departamento por nombre, sin importar mayúsculas ni tildes. */
    private function departamento(?string $nombre): ?Departamento
    {
        if (!$nombre) {
            return null;
        }

        $buscado = mb_strtolower(trim(Str::ascii($nombre)));

        return Departamento::all()->first(fn ($d) => mb_strtolower(trim(Str::ascii((string) $d->nombre))) === $buscado);
    }

    private function persona(string $nombre, ?string $email, array $patrones): ?User
    {
        if ($email) {
            return User::where('email', $email)->first();
        }

        foreach ($patrones as $patron) {
            $encontrados = User::where('name', 'like', $patron)->get();

            if ($encontrados->count() === 1) {
                return $encontrados->first();
            }

            if ($encontrados->count() > 1) {
                $this->warn("Hay varios usuarios que coinciden con {$nombre}: " . $encontrados->pluck('name')->implode(', ') . '. Pasá el email.');

                return null;
            }
        }

        return null;
    }
}
