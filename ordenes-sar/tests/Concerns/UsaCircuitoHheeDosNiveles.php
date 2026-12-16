<?php

namespace Tests\Concerns;

/**
 * Corre el test con el circuito de HHEE de 2 firmas (área -> una sola firma
 * final de gerencia_general/rrhh/presidencia). El motor (HheeFlujo/
 * HheeAprobadores) sigue soportando esa configuración: estos tests cubren la
 * máquina de estados, permisos, contingencia, planificaciones, integración,
 * etc. El circuito real (gerente -> Juan Salinas -> Martín La Forgia, con
 * Calidad/RRHH/Finanzas sin Salinas) se prueba en
 * Tests\Feature\HheeCircuitoEnOrdenTest.
 *
 * Laravel llama solo a setUpUsaCircuitoHheeDosNiveles() (setUp + nombre del trait).
 */
trait UsaCircuitoHheeDosNiveles
{
    protected function setUpUsaCircuitoHheeDosNiveles(): void
    {
        config([
            'hhee.niveles' => [
                1 => ['jefe', 'gerente_area'],
                2 => ['gerencia_general', 'rrhh', 'presidencia'],
            ],
            'hhee.niveles_finales' => [2],
            'hhee.niveles_reemplazo_departamental' => [],
            'hhee.niveles_omitidos_por_departamento' => [],
        ]);
    }
}
