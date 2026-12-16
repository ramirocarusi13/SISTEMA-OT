<?php

use App\Support\HheeEstados;

return [

    /*
    |--------------------------------------------------------------------------
    | Roles de aprobación por nivel
    |--------------------------------------------------------------------------
    |
    | Matriz nivel -> roles que pueden firmar ese nivel (hhee_roles_aprobacion.rol).
    | TODOS los niveles respetan departamento_id de la fila en
    | hhee_roles_aprobacion: NULL = alcance global, un id concreto = solo ese
    | departamento.
    |
    | Circuito, EN ORDEN (cada firma espera a la anterior):
    |   1. Firma de área: el gerente del departamento de quien carga.
    |   2. Gerencia general: Juan Salinas (rol 'aprobador_final', global).
    |   3. Gerencia de RRHH: Martín La Forgia (rol 'gerencia_general', global;
    |      el nombre del rol quedó de un circuito anterior).
    |
    | Por departamento (ver 'niveles_omitidos_por_departamento'):
    |   - Producción, Mantenimiento, PC (y el resto): gerente -> Juan -> Martín.
    |   - Calidad: Florencia Civitate (gerente) -> Martín.
    |   - RRHH: Martín La Forgia (gerente). Firma una sola vez: su firma de
    |     área cubre también la de RRHH (ver HheeFlujo::firmasAutomaticas()).
    |   - Finanzas: Cintia Sánchez (gerente) -> Martín.
    |
    | Las personas se asignan con: php artisan hhee:circuito-aprobacion
    | (ver App\Console\Commands\HheeCircuitoAprobacion).
    |
    | Estados: pendiente_nivel1 (falta el área) y pendiente_final (falta al
    | menos una firma final). Con 'niveles_finales' de un solo nivel el módulo
    | se comporta como el circuito viejo de 2 firmas.
    |
    | NO hardcodear estos roles en controllers: usar App\Support\HheeAprobadores
    | (única fuente de verdad de autorización de firmas).
    |
    */

    'niveles' => [
        1 => ['jefe', 'gerente_area'],
        2 => ['aprobador_final'],
        3 => ['gerencia_general', 'rrhh', 'presidencia'],
    ],

    // Niveles de la etapa "aprobación final" (estado pendiente_final), en el
    // orden en que se firman. El último (gerencia de RRHH) solo se firma de
    // forma automática si quien acaba de firmar el nivel anterior es también
    // su aprobador y no es el solicitante (ver HheeFlujo::firmasAutomaticas()).
    'niveles_finales' => [2, 3],

    // false (default): los niveles finales se firman EN ORDEN, cada uno
    // después del anterior. true: se habilitan todos juntos cuando firma el
    // área y se firman en cualquier orden.
    'finales_en_paralelo' => false,

    // nivel -> departamentos (por nombre; sin importar mayúsculas ni tildes)
    // que NO pasan por ese nivel. Juan Salinas no firma las de Calidad, RRHH
    // ni Finanzas: después del gerente va directo a Martín La Forgia.
    'niveles_omitidos_por_departamento' => [
        2 => ['Calidad', 'QC', 'RRHH', 'Recursos Humanos', 'Finanzas'],
    ],

    // Niveles en los que un aprobador asignado a un departamento REEMPLAZA a
    // los globales para ese departamento. Hoy ninguno (Calidad ya no tiene un
    // aprobador final propio: saltea el nivel 2).
    'niveles_reemplazo_departamental' => [],

    // Etiqueta de cada nivel para el front, mails y avisos.
    'niveles_labels' => [
        1 => 'Firma de área',
        2 => 'Gerencia general',
        3 => 'Gerencia de RRHH',
    ],

    // Rol "comodín" que puede firmar CUALQUIER nivel pendiente (ver
    // App\Support\HheeAprobadores). La firma queda marcada es_contingencia=1,
    // salvo que el usuario también tenga el rol legítimo de ese nivel (en ese
    // caso la firma es normal, con rol_aprobador = el rol legítimo).
    'rol_contingencia' => 'contingencia',

    // rol (hhee_roles_aprobacion.rol) -> label en español, para catálogos del
    // front (ver SolicitudHheeController::catalogos()).
    'roles_labels' => [
        'jefe' => 'Jefe',
        'gerente_area' => 'Gerente de área',
        'aprobador_final' => 'Gerencia general',
        'gerencia_general' => 'Gerencia de RRHH',
        'rrhh' => 'RRHH',
        'presidencia' => 'Presidencia',
        'contingencia' => 'Contingencia',
    ],

    /*
    |--------------------------------------------------------------------------
    | Catálogo de estados (fuente de verdad: App\Support\HheeEstados)
    |--------------------------------------------------------------------------
    |
    | NO duplicar este mapeo acá: se referencia la constante de la clase, igual
    | que config('ot.php') hace con App\Support\PrioridadOT.
    |
    */

    'estados_labels' => HheeEstados::ESTADOS_LABELS,

    /*
    |--------------------------------------------------------------------------
    | Reglas de horas (formulario FO-008-RRH)
    |--------------------------------------------------------------------------
    */

    // Tope de horas totales (desglose teórico, suma de los 4 tipos) por
    // empleado en una solicitud. Ver App\Support\HheeFlujo::validarDesglose().
    'max_horas_por_empleado' => env('HHEE_MAX_HORAS', 12),

    // Si está en false (default), un aprobador NO puede firmar (ni por
    // contingencia) una solicitud de la que él mismo es el solicitante.
    'permitir_autoaprobacion' => env('HHEE_AUTOAPROBACION', false),

    // Rol (hhee_roles_aprobacion.rol) al que se notifica cuando una solicitud
    // se cierra (carga de horas reales). Ver App\Support\HheeNotificador::notificarCerrada().
    // NO hardcodear 'rrhh' en HheeNotificador: se referencia esta config.
    'rol_notificacion_cierre' => 'rrhh',

    // Tipos de hora del desglose (columnas hs_teoricas_*/hs_reales_* de
    // hhee_solicitud_detalles) -> label en español.
    'tipos_hora' => [
        '50' => '50%',
        '100' => '100%',
        '50n' => '50% nocturno',
        '100n' => '100% nocturno',
    ],

    /*
    |--------------------------------------------------------------------------
    | Sector (hhee_solicitudes.sector)
    |--------------------------------------------------------------------------
    |
    | Opciones fijas del campo "Sector" del formulario FO-008-RRH. Reemplaza
    | al selector libre de departamento_id: el usuario ya NO elige
    | departamento (sale siempre del solicitante logueado, ver
    | App\Support\HheeFlujo::crear()/actualizar()), pero sí elige un sector
    | descriptivo de estas 4 opciones fijas.
    |
    */

    'sectores' => ['Administración', 'Calidad', 'Corte', 'Costura', 'Mantenimiento', 'PC', 'Staff'],

    /*
    |--------------------------------------------------------------------------
    | Motivos de horas extras (hhee_solicitud_detalles.motivo)
    |--------------------------------------------------------------------------
    |
    | Desplegable fijo del motivo por empleado. Se guarda el texto tal cual en
    | la columna `motivo` (las solicitudes viejas con motivo libre no se tocan).
    | Para agregar uno nuevo, sumarlo acá: el front lo toma de /hhee/catalogos.
    |
    */

    'motivos' => ['Nuevo proyecto', 'Mantenimiento', 'Reparaciones', 'Stock / volumen', 'Otros'],

    // Motivos que obligan a completar las observaciones de la solicitud (para
    // explicar el motivo). Ver HheeFlujo::validarObservacionesPorMotivo().
    'motivos_requieren_observacion' => ['Otros'],

    /*
    |--------------------------------------------------------------------------
    | Quién puede CARGAR solicitudes (de group leader para arriba)
    |--------------------------------------------------------------------------
    |
    | Puede crear/editar/enviar solicitudes quien cumpla al menos una:
    | - users.rol está en esta lista;
    | - tiene un rol de aprobación HHEE activo (hhee_roles_aprobacion);
    | - está habilitado a mano en hhee_habilitados_carga (casos puntuales).
    | El resto de los usuarios solo puede ver sus solicitudes. Ver
    | App\Support\HheePermisos::puedeCargar().
    |
    */

    'roles_pueden_cargar' => ['group_leader', 'gerente', 'admin'],

    /*
    |--------------------------------------------------------------------------
    | Planificación por rango de fechas ("desde/hasta")
    |--------------------------------------------------------------------------
    |
    | Para cargar HHEE de antemano: se elige un rango y los días de la semana
    | y se genera una solicitud por día (mismo personal, motivo y horario),
    | todas con el mismo planificacion_id. Tope de días por planificación para
    | no generar cientos de solicitudes por error. Ver
    | App\Support\HheeFlujo::planificar().
    |
    */

    'max_dias_planificacion' => (int) env('HHEE_MAX_DIAS_PLANIFICACION', 62),

    /*
    |--------------------------------------------------------------------------
    | Nómina (ver App\Support\HheeNomina)
    |--------------------------------------------------------------------------
    |
    | Members: API del Tablero Asistencias (la de 192.168.8.16:8011/production),
    | GET /employees, SOLO LECTURA. Oficina: usuarios del Sistema OT. Lo del
    | Tablero se cachea unos minutos para no pegarle en cada apertura del form.
    | Si desde el contenedor no llega a la IP, usar
    | HHEE_TABLERO_API=http://host.docker.internal:6565/api en el .env.
    |
    */

    'nomina' => [
        'tablero_api' => env('HHEE_TABLERO_API', 'http://192.168.8.16:6565/api'),
        'timeout' => (int) env('HHEE_TABLERO_TIMEOUT', 10),
        'cache_minutos' => (int) env('HHEE_NOMINA_CACHE_MINUTOS', 10),
        // Cuentas de prueba del Tablero que no son personas.
        'excluir' => ['PRUEBAS', 'PRUEBA', 'TEST'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Integración servidor-a-servidor con APP-RRHH
    |--------------------------------------------------------------------------
    |
    | APP-RRHH (Laravel aparte, :8587) consulta las HHEE leyendo la base
    | ordenes_sar directamente (solo lectura), pero para GESTIONAR (aprobar/
    | rechazar la firma final) llama a esta API server-to-server, autenticada
    | por este key compartido (header X-Integracion-Key, ver
    | App\Http\Middleware\VerificarIntegracionHhee), NO por auth:api/Passport.
    |
    | NUNCA hardcodear el valor acá: sale de env('HHEE_INTEGRACION_KEY'), un
    | secreto random de 32+ caracteres generado a mano y cargado en el .env de
    | cada entorno (dev/prod tienen valores DISTINTOS). Si no está configurado
    | (null), el middleware responde 503 en vez de dejar pasar por error.
    |
    */

    'integracion_key' => env('HHEE_INTEGRACION_KEY'),

];
