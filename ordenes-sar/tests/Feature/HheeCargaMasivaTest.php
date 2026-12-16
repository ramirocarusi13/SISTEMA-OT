<?php

namespace Tests\Feature;

use App\Models\Departamento;
use App\Models\HheeRolAprobacion;
use App\Models\SolicitudHhee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Pedido de RRHH (oct-2026): carga masiva de HHEE por sector con la nómina de
 * APP-RRHH, desplegable de motivos, sector Administración y solo group leader
 * para arriba puede cargar. La nómina hoy sale del Tablero Asistencias +
 * los usuarios del sistema. Ver App\Support\HheeNomina / HheePermisos.
 */
class HheeCargaMasivaTest extends TestCase
{
    use RefreshDatabase;

    private function departamento(string $nombre = 'Producción'): Departamento
    {
        return Departamento::create(['nombre' => $nombre]);
    }

    private function usuario(string $rol, array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'departamento_id' => $this->departamento('Depto ' . uniqid())->id,
            'rol' => $rol,
            'turno' => 'Turno Mañana',
        ], $overrides));
    }

    private function detalle(array $overrides = []): array
    {
        return array_merge([
            'nombre' => 'Pérez, Juan',
            'motivo' => 'Reparaciones',
            'necesita_transporte' => false,
            'hora_desde' => '14:00',
            'hora_hasta' => '18:00',
        ], $overrides);
    }

    private function payload(array $detalles, array $overrides = []): array
    {
        return array_merge([
            'fecha_hhee' => now()->toDateString(),
            'sector' => 'Administración',
            'detalles' => $detalles,
        ], $overrides);
    }

    /**
     * API del Tablero Asistencias falsa (GET /employees): members activos, uno
     * inactivo, una cuenta genérica, una de prueba y un departamento "null".
     */
    private function nominaFalsa(): void
    {
        config([
            'hhee.nomina.tablero_api' => 'http://tablero.test/api',
            'hhee.nomina.cache_minutos' => 0,
        ]);

        $member = fn (array $datos) => array_merge(
            ['departamento' => 'PRODUCCION', 'area' => null, 'turno' => 'A', 'tl' => '0', 'gl' => '0', 'activo' => true, 'linea' => null],
            $datos
        );

        Http::fake([
            'tablero.test/api/employees' => Http::response([
                $member(['id' => 1, 'email' => 'PEREZ JUAN', 'area' => 'CORTE']),
                $member(['id' => 2, 'email' => 'GOMEZ  ANA', 'area' => 'COSTURA', 'turno' => 'B', 'tl' => '1', 'linea' => ['linea' => ['codigo' => 'M2']]]),
                $member(['id' => 3, 'email' => 'Laura Diaz', 'departamento' => 'CALIDAD']),
                $member(['id' => 4, 'email' => 'BAJA VIEJA', 'area' => 'CORTE', 'activo' => false]),
                $member(['id' => 5, 'email' => 'logistica@sewtech.com', 'departamento' => null, 'turno' => null]),
                $member(['id' => 6, 'email' => 'PRUEBAS', 'departamento' => 'CALIDAD']),
                $member(['id' => 7, 'email' => 'MANSILLA CARLOS', 'departamento' => 'MANTENIMIENTO10', 'area' => 'MANTENIMIENTO', 'gl' => '1']),
                $member(['id' => 8, 'email' => 'DURAN MATIAS', 'departamento' => 'null', 'turno' => 'C']),
            ]),
        ]);
    }

    // =========================================================================
    // Permiso de carga (GL para arriba)
    // =========================================================================

    public function test_team_member_no_puede_crear_solicitudes(): void
    {
        Passport::actingAs($this->usuario('team_member'));

        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(403);
        $this->getJson('/api/hhee/catalogos')->assertJsonPath('puede_cargar', false);
        $this->assertSame(0, SolicitudHhee::count());
    }

    public function test_group_leader_y_gerente_pueden_crear(): void
    {
        // 'admin' también está en config('hhee.roles_pueden_cargar'), pero el
        // enum users.rol de la migración original no lo incluye (sqlite lo
        // rechaza), así que acá se prueban los dos roles de la jerarquía.
        foreach (['group_leader', 'gerente'] as $rol) {
            Passport::actingAs($this->usuario($rol));
            $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(201);
        }

        $this->assertSame(2, SolicitudHhee::count());
    }

    public function test_analista_no_puede_crear(): void
    {
        Passport::actingAs($this->usuario('analista'));

        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(403);
    }

    public function test_aprobador_hhee_puede_crear_aunque_su_rol_de_usuario_sea_team_member(): void
    {
        $jefe = $this->usuario('team_member');
        HheeRolAprobacion::create(['user_id' => $jefe->id, 'rol' => 'jefe', 'departamento_id' => $jefe->departamento_id, 'activo' => true]);

        Passport::actingAs($jefe);
        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(201);
    }

    public function test_habilitado_a_mano_puede_crear_y_si_se_desactiva_ya_no(): void
    {
        $administrativo = $this->usuario('team_member');
        DB::table('hhee_habilitados_carga')->insert([
            'user_id' => $administrativo->id,
            'activo' => true,
            'observacion' => 'Carga las HHEE de Administración',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Passport::actingAs($administrativo);
        $this->getJson('/api/hhee/catalogos')->assertJsonPath('puede_cargar', true);
        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(201);

        DB::table('hhee_habilitados_carga')->where('user_id', $administrativo->id)->update(['activo' => false]);
        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle()]))->assertStatus(403);
    }

    // =========================================================================
    // Motivos y sector
    // =========================================================================

    public function test_motivo_fuera_del_desplegable_da_422(): void
    {
        Passport::actingAs($this->usuario('group_leader'));

        $this->postJson('/api/hhee/solicitudes', $this->payload([$this->detalle(['motivo' => 'Cualquier cosa'])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('detalles.0.motivo');
    }

    public function test_acepta_todos_los_motivos_y_el_sector_administracion(): void
    {
        Passport::actingAs($this->usuario('group_leader'));

        $detalles = [];
        foreach (config('hhee.motivos') as $i => $motivo) {
            $detalles[] = $this->detalle(['nombre' => "Empleado {$i}", 'motivo' => $motivo]);
        }

        $respuesta = $this->postJson('/api/hhee/solicitudes', $this->payload($detalles, ['observaciones' => 'Detalle del motivo Otros']));
        $respuesta->assertStatus(201);
        $respuesta->assertJsonPath('sector', 'Administración');
        $respuesta->assertJsonCount(count(config('hhee.motivos')), 'detalles');
    }

    // =========================================================================
    // Carga masiva con legajo de la nómina
    // =========================================================================

    public function test_carga_masiva_guarda_el_legajo_y_calcula_horas_de_cada_empleado(): void
    {
        Passport::actingAs($this->usuario('group_leader'));

        $respuesta = $this->postJson('/api/hhee/solicitudes', $this->payload([
            $this->detalle(['legajo' => '101', 'nombre' => 'Pérez, Juan']),
            $this->detalle(['legajo' => '102', 'nombre' => 'Gómez, Ana']),
            $this->detalle(['legajo' => '201', 'nombre' => 'Díaz, Luis']),
        ]));

        $respuesta->assertStatus(201);
        $respuesta->assertJsonPath('total_empleados', 3);
        $respuesta->assertJsonPath('detalles.0.legajo', '101');
        $this->assertEquals(12.0, (float) $respuesta->json('total_horas_teoricas'));
    }

    public function test_mismo_legajo_dos_veces_es_duplicado(): void
    {
        Passport::actingAs($this->usuario('group_leader'));

        $this->postJson('/api/hhee/solicitudes', $this->payload([
            $this->detalle(['legajo' => '101', 'nombre' => 'Pérez, Juan']),
            $this->detalle(['legajo' => '101', 'nombre' => 'Perez Juan']),
        ]))->assertStatus(422)->assertJsonValidationErrors('detalles.1');
    }

    public function test_dos_homonimos_con_distinto_legajo_no_son_duplicado(): void
    {
        Passport::actingAs($this->usuario('group_leader'));

        $this->postJson('/api/hhee/solicitudes', $this->payload([
            $this->detalle(['legajo' => '301', 'nombre' => 'López, Carlos']),
            $this->detalle(['legajo' => '302', 'nombre' => 'López, Carlos']),
        ]))->assertStatus(201);
    }

    // =========================================================================
    // Nómina (members del Tablero Asistencias + oficina del sistema)
    // =========================================================================

    /** @return array<string, array> nombre => empleado */
    private function nominaPorNombre(): array
    {
        $respuesta = $this->getJson('/api/hhee/nomina')->assertStatus(200);

        return collect($respuesta->json('empleados'))->keyBy('nombre')->all();
    }

    public function test_nomina_trae_los_members_activos_del_tablero(): void
    {
        $this->nominaFalsa();
        Passport::actingAs($this->usuario('group_leader', ['name' => 'Gl Oficina']));

        $nomina = $this->nominaPorNombre();

        // Producción se agrupa por área; el resto por departamento.
        $this->assertSame(['legajo' => null, 'user_id' => null, 'nombre' => 'Perez Juan', 'puesto' => 'Turno A', 'departamento' => 'Corte', 'origen' => 'tablero'], $nomina['Perez Juan']);
        $this->assertSame('Costura', $nomina['Gomez Ana']['departamento']);
        $this->assertSame('M2 · TL · Turno B', $nomina['Gomez Ana']['puesto']);
        $this->assertSame('Calidad', $nomina['Laura Diaz']['departamento']);
        $this->assertSame('Mantenimiento', $nomina['Mansilla Carlos']['departamento']);
        $this->assertSame('GL · Turno A', $nomina['Mansilla Carlos']['puesto']);
        $this->assertSame('Sin sector', $nomina['Duran Matias']['departamento']);

        // Ni inactivos, ni cuentas genéricas, ni de prueba.
        $this->assertArrayNotHasKey('Baja Vieja', $nomina);
        $this->assertArrayNotHasKey('logistica@sewtech.com', $nomina);
        $this->assertArrayNotHasKey('Pruebas', $nomina);

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->url() === 'http://tablero.test/api/employees');
    }

    public function test_nomina_suma_los_de_oficina_y_no_repite_a_quien_esta_en_los_dos(): void
    {
        $this->nominaFalsa();
        $sistemas = $this->departamento('Produccion');
        $gl = $this->usuario('group_leader', ['name' => 'Juan Pérez', 'departamento_id' => $sistemas->id]);
        $this->usuario('analista', ['name' => 'Sofia Administrativa', 'departamento_id' => $sistemas->id]);
        Passport::actingAs($gl);

        $nomina = $this->nominaPorNombre();

        // "PEREZ JUAN" del Tablero y "Juan Pérez" del sistema son la misma persona.
        $this->assertArrayNotHasKey('Juan Pérez', $nomina);
        $this->assertSame($gl->id, $nomina['Perez Juan']['user_id']);

        $this->assertSame(
            ['legajo' => null, 'user_id' => User::where('name', 'Sofia Administrativa')->value('id'), 'nombre' => 'Sofia Administrativa', 'puesto' => 'Analista', 'departamento' => 'Producción', 'origen' => 'oficina'],
            $nomina['Sofia Administrativa']
        );
    }

    public function test_si_el_tablero_no_responde_quedan_los_de_oficina_con_un_aviso(): void
    {
        config(['hhee.nomina.tablero_api' => 'http://tablero.test/api', 'hhee.nomina.cache_minutos' => 0]);
        Http::fake(['tablero.test/*' => Http::response('caído', 500)]);
        Passport::actingAs($this->usuario('group_leader', ['name' => 'Gl Oficina']));

        $respuesta = $this->getJson('/api/hhee/nomina')->assertStatus(200);

        $respuesta->assertJsonPath('disponible', true);
        $respuesta->assertJsonCount(1, 'avisos');
        $this->assertSame(['Gl Oficina'], collect($respuesta->json('empleados'))->pluck('nombre')->all());
    }

    public function test_lo_del_tablero_se_cachea(): void
    {
        $this->nominaFalsa();
        config(['hhee.nomina.cache_minutos' => 10]);
        Passport::actingAs($this->usuario('group_leader'));

        $this->getJson('/api/hhee/nomina')->assertStatus(200);
        $this->getJson('/api/hhee/nomina')->assertStatus(200);

        Http::assertSentCount(1);
    }

    public function test_nomina_solo_para_quien_puede_cargar(): void
    {
        $this->nominaFalsa();
        Passport::actingAs($this->usuario('team_member'));

        $this->getJson('/api/hhee/nomina')->assertStatus(403);
    }
}
