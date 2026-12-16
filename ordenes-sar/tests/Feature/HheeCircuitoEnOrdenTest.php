<?php

namespace Tests\Feature;

use App\Models\Departamento;
use App\Models\HheeRolAprobacion;
use App\Models\SolicitudHhee;
use App\Models\User;
use App\Support\HheeFlujo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * Circuito real de firmas de HHEE (config/hhee.php, sin overrides), EN ORDEN:
 *   - Producción, Mantenimiento, PC (y el resto): gerente -> Juan Salinas
 *     (gerencia general) -> Martín La Forgia (gerencia de RRHH).
 *   - Calidad: Florencia Civitate -> Martín.
 *   - RRHH: Martín (gerente del área), una sola firma.
 *   - Finanzas: Cintia Sánchez -> Martín.
 * Y el motivo "Otros" con observaciones obligatorias.
 */
class HheeCircuitoEnOrdenTest extends TestCase
{
    use RefreshDatabase;

    private Departamento $produccion;
    private Departamento $calidad;
    private Departamento $rrhh;
    private Departamento $finanzas;
    private User $glProduccion;
    private User $gerenteProduccion;
    private User $glCalidad;
    private User $glRrhh;
    private User $glFinanzas;
    private User $salinas;
    private User $civitate;
    private User $laforgia;
    private User $sanchez;

    protected function setUp(): void
    {
        parent::setUp();

        $this->produccion = Departamento::create(['nombre' => 'Producción']);
        $this->calidad = Departamento::create(['nombre' => 'Calidad']);
        $this->rrhh = Departamento::create(['nombre' => 'RRHH']);
        $this->finanzas = Departamento::create(['nombre' => 'Finanzas']);
        $gerencia = Departamento::create(['nombre' => 'Gerencia']);

        $this->glProduccion = $this->usuario($this->produccion, 'GL Produccion');
        $this->gerenteProduccion = $this->usuario($this->produccion, 'Gerente Produccion', 'gerente');
        $this->glCalidad = $this->usuario($this->calidad, 'GL Calidad');
        $this->glRrhh = $this->usuario($this->rrhh, 'GL RRHH');
        $this->glFinanzas = $this->usuario($this->finanzas, 'GL Finanzas');
        $this->salinas = $this->usuario($gerencia, 'Juan Salinas', 'gerente');
        $this->civitate = $this->usuario($this->calidad, 'Florencia Civitate', 'gerente');
        $this->laforgia = $this->usuario($this->rrhh, 'Martin La Forgia', 'gerente');
        $this->sanchez = $this->usuario($this->finanzas, 'Cintia Sanchez', 'gerente');

        $this->rol($this->gerenteProduccion, 'gerente_area', $this->produccion->id);
        $this->rol($this->civitate, 'gerente_area', $this->calidad->id);
        $this->rol($this->laforgia, 'gerente_area', $this->rrhh->id);
        $this->rol($this->sanchez, 'gerente_area', $this->finanzas->id);
        $this->rol($this->salinas, 'aprobador_final', null);
        $this->rol($this->laforgia, 'gerencia_general', null);
    }

    private function usuario(Departamento $depto, string $nombre, string $rol = 'group_leader'): User
    {
        return User::factory()->create(['name' => $nombre, 'departamento_id' => $depto->id, 'rol' => $rol, 'turno' => 'Turno Mañana']);
    }

    private function rol(User $user, string $rol, ?int $departamentoId): void
    {
        HheeRolAprobacion::create(['user_id' => $user->id, 'rol' => $rol, 'departamento_id' => $departamentoId, 'activo' => true]);
    }

    private function payload(array $overrides = [], array $detalle = []): array
    {
        return array_merge([
            'fecha_hhee' => now()->toDateString(),
            'sector' => 'Corte',
            'enviar' => true,
            'detalles' => [array_merge([
                'nombre' => 'Operario Uno',
                'motivo' => 'Mantenimiento',
                'necesita_transporte' => false,
                'hora_desde' => '14:00',
                'hora_hasta' => '18:00',
            ], $detalle)],
        ], $overrides);
    }

    private function enviarComo(User $user, array $overrides = [], array $detalle = []): int
    {
        Passport::actingAs($user);
        $respuesta = $this->postJson('/api/hhee/solicitudes', $this->payload($overrides, $detalle));
        $respuesta->assertStatus(201);

        return (int) $respuesta->json('id');
    }

    private function aprobarComo(User $user, int $id): \Illuminate\Testing\TestResponse
    {
        Passport::actingAs($user);

        return $this->postJson("/api/hhee/solicitudes/{$id}/aprobar");
    }

    private function idsPendientesDe(User $user): array
    {
        Passport::actingAs($user);

        return collect($this->getJson('/api/hhee/pendientes')->json('solicitudes'))->pluck('id')->all();
    }

    /** nivel => id de quien firmó. */
    private function firmantes(int $id): array
    {
        return SolicitudHhee::with('aprobaciones')->find($id)->aprobaciones
            ->sortBy('nivel')
            ->mapWithKeys(fn ($a) => [(int) $a->nivel => (int) $a->aprobador_id])
            ->all();
    }

    private function avisado(int $id, User $user): bool
    {
        return \DB::table('notificaciones')
            ->where('solicitud_hhee_id', $id)
            ->where('usuario_creador_id', $user->id)
            ->where('tipo', 'hhee')
            ->exists();
    }

    // =========================================================================
    // Producción: gerente -> Juan -> Martín, en ese orden.
    // =========================================================================

    public function test_produccion_firma_gerente_despues_salinas_y_despues_la_forgia(): void
    {
        $id = $this->enviarComo($this->glProduccion);

        $this->assertNotContains($id, $this->idsPendientesDe($this->salinas));
        $this->assertNotContains($id, $this->idsPendientesDe($this->laforgia));

        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');

        // Le toca a Juan. Martín todavía no la ve ni la puede firmar.
        $this->assertContains($id, $this->idsPendientesDe($this->salinas));
        $this->assertNotContains($id, $this->idsPendientesDe($this->laforgia));
        $this->aprobarComo($this->laforgia, $id)->assertStatus(403);

        $this->aprobarComo($this->salinas, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');

        // Ahora le toca a Martín.
        $this->assertNotContains($id, $this->idsPendientesDe($this->salinas));
        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');

        $this->assertSame(
            [1 => $this->gerenteProduccion->id, 2 => $this->salinas->id, 3 => $this->laforgia->id],
            $this->firmantes($id)
        );
        $this->assertNotNull(SolicitudHhee::find($id)->fecha_aprobacion_final);
    }

    public function test_produccion_avisa_a_cada_uno_cuando_le_toca(): void
    {
        $id = $this->enviarComo($this->glProduccion);
        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk();

        $this->assertTrue($this->avisado($id, $this->salinas));
        $this->assertFalse($this->avisado($id, $this->laforgia));

        $this->aprobarComo($this->salinas, $id)->assertOk();

        $this->assertTrue($this->avisado($id, $this->laforgia));
    }

    public function test_rechazo_de_salinas_rechaza_la_solicitud(): void
    {
        $id = $this->enviarComo($this->glProduccion);
        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk();

        Passport::actingAs($this->salinas);
        $this->postJson("/api/hhee/solicitudes/{$id}/rechazar", ['motivo' => 'No corresponde'])
            ->assertOk()
            ->assertJsonPath('estado', 'rechazada');
    }

    public function test_flags_del_detalle_indican_el_circuito_y_quien_firma(): void
    {
        $id = $this->enviarComo($this->glProduccion);
        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk();

        Passport::actingAs($this->salinas);
        $this->getJson("/api/hhee/solicitudes/{$id}")
            ->assertOk()
            ->assertJsonPath('flags.puede_aprobar', true)
            ->assertJsonPath('flags.nivel_a_firmar', 2)
            ->assertJsonPath('flags.niveles_pendientes', [2])
            ->assertJsonPath('flags.niveles_circuito', [1, 2, 3]);

        Passport::actingAs($this->laforgia);
        $this->getJson("/api/hhee/solicitudes/{$id}")->assertJsonPath('flags.puede_aprobar', false);
    }

    public function test_la_forgia_con_contingencia_firma_en_lugar_de_salinas_y_despues_lo_suyo(): void
    {
        $this->rol($this->laforgia, 'contingencia', null);

        $id = $this->enviarComo($this->glProduccion);
        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk();

        // Juan no está: Martín cubre su firma por contingencia (queda marcada).
        Passport::actingAs($this->laforgia);
        $this->getJson("/api/hhee/solicitudes/{$id}")
            ->assertJsonPath('flags.nivel_a_firmar', 2)
            ->assertJsonPath('flags.firma_por_contingencia', true);

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');
        $nivel2 = SolicitudHhee::find($id)->aprobacionNivel(2)->first();
        $this->assertTrue((bool) $nivel2->es_contingencia);

        // Después firma su propio nivel, ya sin contingencia.
        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
        $this->assertFalse((bool) SolicitudHhee::find($id)->aprobacionNivel(3)->first()->es_contingencia);
    }

    // =========================================================================
    // Calidad, RRHH y Finanzas: sin Juan Salinas.
    // =========================================================================

    public function test_calidad_firma_civitate_y_despues_la_forgia_sin_salinas(): void
    {
        $id = $this->enviarComo($this->glCalidad);

        $this->aprobarComo($this->civitate, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');

        $solicitud = SolicitudHhee::find($id);
        $this->assertSame([3], HheeFlujo::nivelesPendientes($solicitud));
        $this->assertNull($solicitud->aprobacionNivel(2)->first());

        $this->assertNotContains($id, $this->idsPendientesDe($this->salinas));
        $this->aprobarComo($this->salinas, $id)->assertStatus(403);
        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));
        $this->assertTrue($this->avisado($id, $this->laforgia));

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
        $this->assertSame([1 => $this->civitate->id, 3 => $this->laforgia->id], $this->firmantes($id));

        Passport::actingAs($this->laforgia);
        $this->getJson("/api/hhee/solicitudes/{$id}")->assertJsonPath('flags.niveles_circuito', [1, 3]);
    }

    public function test_si_civitate_carga_la_solicitud_solo_falta_la_forgia(): void
    {
        $id = $this->enviarComo($this->civitate);

        $solicitud = SolicitudHhee::find($id);
        $this->assertSame('pendiente_final', $solicitud->estado);
        $this->assertSame([3], HheeFlujo::nivelesPendientes($solicitud));
        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
    }

    public function test_rrhh_firma_solo_la_forgia_una_vez(): void
    {
        $id = $this->enviarComo($this->glRrhh);

        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));
        $this->assertNotContains($id, $this->idsPendientesDe($this->salinas));

        // Martín firma como gerente de RRHH y eso cubre también su firma final.
        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
        $this->assertSame([1 => $this->laforgia->id, 3 => $this->laforgia->id], $this->firmantes($id));
        $this->assertFalse($this->avisado($id, $this->salinas));
    }

    public function test_finanzas_firma_sanchez_y_despues_la_forgia_sin_salinas(): void
    {
        $id = $this->enviarComo($this->glFinanzas);

        $this->aprobarComo($this->sanchez, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');

        $this->assertNotContains($id, $this->idsPendientesDe($this->salinas));
        $this->aprobarComo($this->salinas, $id)->assertStatus(403);
        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
        $this->assertSame([1 => $this->sanchez->id, 3 => $this->laforgia->id], $this->firmantes($id));
    }

    // =========================================================================
    // Opción de finales en paralelo (no es la configuración actual).
    // =========================================================================

    public function test_con_finales_en_paralelo_martin_puede_firmar_antes_que_salinas(): void
    {
        config(['hhee.finales_en_paralelo' => true]);

        $id = $this->enviarComo($this->glProduccion);
        $this->aprobarComo($this->gerenteProduccion, $id)->assertOk();

        $this->assertContains($id, $this->idsPendientesDe($this->salinas));
        $this->assertContains($id, $this->idsPendientesDe($this->laforgia));

        $this->aprobarComo($this->laforgia, $id)->assertOk()->assertJsonPath('estado', 'pendiente_final');
        $this->aprobarComo($this->salinas, $id)->assertOk()->assertJsonPath('estado', 'aprobada');
    }

    // =========================================================================
    // Motivo "Otros".
    // =========================================================================

    public function test_motivo_otros_exige_observaciones(): void
    {
        Passport::actingAs($this->glProduccion);

        $this->postJson('/api/hhee/solicitudes', $this->payload(['observaciones' => '   '], ['motivo' => 'Otros']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('observaciones');

        $this->postJson('/api/hhee/solicitudes', $this->payload(['observaciones' => 'Inventario anual'], ['motivo' => 'Otros']))
            ->assertStatus(201);

        // Con otro motivo las observaciones siguen siendo opcionales.
        $this->postJson('/api/hhee/solicitudes', $this->payload())->assertStatus(201);
    }

    public function test_motivo_otros_exige_observaciones_tambien_en_planificacion(): void
    {
        Passport::actingAs($this->glProduccion);

        $payload = $this->payload([], ['motivo' => 'Otros']);
        unset($payload['fecha_hhee']);
        $payload += ['fecha_desde' => now()->toDateString(), 'fecha_hasta' => now()->addDays(3)->toDateString(), 'dias_semana' => [1, 2, 3, 4, 5, 6, 7]];

        $this->postJson('/api/hhee/planificaciones', $payload)->assertStatus(422)->assertJsonValidationErrors('observaciones');
    }
}
