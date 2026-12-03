<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\PlantillaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\GrupoController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CuadroController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\AsignacionController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\NovedadController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\UnidadFuncionalController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\FestivoController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\FestivoReglaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CalculoHorasController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\TurnosTerceroController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\FrecuenciaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CargaMasivaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\TipoRecargoController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\ParametroJornadaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\PerfilJornadaController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\HoraExtraController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CierreCuadroController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\ConceptoController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CtParametroController;
use App\Http\Controllers\TalentoHumano\CuadroTurnos\CambioSolicitudController;
use App\Http\Controllers\CuadroTurnoPermisoController;

/**
 * Rutas del módulo Cuadro de Turnos
 *
 * Prefijo: /api/turnos
 * Middleware: auth:api, check.user.active
 */

// NOTA: Las rutas públicas `cambios-solicitudes/responder/{token}` (verRespuesta / responder)
// se registran SIN auth directamente en routes/api.php, fuera de este archivo.

Route::middleware(['auth:api'])->group(function () {

    // =========================================================================
    // PERMISOS DE CUADRO DE TURNOS
    // =========================================================================
    Route::get('cuadro-turno-permisos/usuario-completo/{userId}', [CuadroTurnoPermisoController::class, 'usuarioCompleto']);
    Route::get('cuadro-turno-permisos/debug', [CuadroTurnoPermisoController::class, 'debug']);
    Route::get('cuadro-turno-permisos/usuarios', [CuadroTurnoPermisoController::class, 'listarUsuarios']);
    Route::get('cuadro-turno-permisos/empresas', [CuadroTurnoPermisoController::class, 'listarEmpresas']);
    Route::get('cuadro-turno-permisos/sedes', [CuadroTurnoPermisoController::class, 'listarSedes']);
    Route::get('cuadro-turno-permisos/unidades-funcionales-con-prefijo/{sedeId}', [CuadroTurnoPermisoController::class, 'listarUnidadesPorSedeConPrefijo']);
    Route::get('cuadro-turno-permisos/unidades-funcionales/{sedeId}', [CuadroTurnoPermisoController::class, 'listarUnidadesPorSede']);
    Route::get('cuadro-turno-permisos/usuario/{userId}', [CuadroTurnoPermisoController::class, 'permisosPorUsuario']);
    Route::get('cuadro-turno-permisos', [CuadroTurnoPermisoController::class, 'index']);
    Route::post('cuadro-turno-permisos', [CuadroTurnoPermisoController::class, 'store']);
    Route::delete('cuadro-turno-permisos/{id}', [CuadroTurnoPermisoController::class, 'destroy']);
    Route::post('cuadro-turno-permisos/asignar-multiples', [CuadroTurnoPermisoController::class, 'asignarMultiples']);

    // =========================================================================
    // UNIDADES FUNCIONALES
    // =========================================================================
    Route::get('unidades-funcionales/del-usuario', [UnidadFuncionalController::class, 'delUsuario']);
    Route::get('unidades-funcionales/{id}/empleados', [UnidadFuncionalController::class, 'empleados']);
    // Endpoint combinado: empleados + ensure cuadro + verificar bloqueo (1 sola peticion)
    Route::get('unidades-funcionales/{id}/contexto-cuadro', [UnidadFuncionalController::class, 'contextoCuadro']);
    Route::apiResource('unidades-funcionales', UnidadFuncionalController::class)
        ->names('turnos.unidades-funcionales');

    // =========================================================================
    // PLANTILLAS DE TURNO
    // =========================================================================
    Route::apiResource('plantillas', PlantillaController::class);

    // =========================================================================
    // TIPOS DE NOVEDAD (catálogo)
    // =========================================================================
    Route::get('novedad-tipos', [PlantillaController::class, 'indexNovedadTipos']);
    Route::post('novedad-tipos', [PlantillaController::class, 'storeNovedadTipo']);
    Route::put('novedad-tipos/{id}', [PlantillaController::class, 'updateNovedadTipo']);

    // =========================================================================
    // GRUPOS
    // =========================================================================
    Route::apiResource('grupos', GrupoController::class);

    // Encargados del grupo
    Route::post('grupos/{id}/encargado', [GrupoController::class, 'asignarEncargado']);
    Route::get('grupos/{id}/encargado/historial', [GrupoController::class, 'historialEncargados']);

    // Empleados del grupo
    Route::get('grupos/{id}/empleados', [GrupoController::class, 'listarEmpleados']);
    Route::post('grupos/{id}/empleados', [GrupoController::class, 'agregarEmpleado']);
    Route::delete('grupos/{id}/empleados/{idEmpleado}', [GrupoController::class, 'retirarEmpleado']);

    // =========================================================================
    // CUADROS DE TURNO
    // =========================================================================
    Route::apiResource('cuadros', CuadroController::class)->except(['update']);

    // Transiciones de estado
    Route::get('cuadros/{id}/historial', [CuadroController::class, 'historial']);
    Route::get('cuadros/{id}/roster', [CuadroController::class, 'roster']);
    Route::post('cuadros/{id}/publicar', [CuadroController::class, 'publicar']);
    Route::post('cuadros/{id}/cerrar', [CuadroController::class, 'cerrar']);

    // Grilla y asignación masiva
    Route::get('cuadros/{id}/grilla', [CuadroController::class, 'grilla']);
    Route::post('cuadros/{id}/asignaciones', [CuadroController::class, 'asignarMasivo']);

    // Turnos de un empleado en un período
    Route::get('empleados/{idEmpleado}/turnos', [AsignacionController::class, 'turnosEmpleado']);

    // Vista individual: cuadro completo del empleado (turnos + totales de horas por categoría + festivos)
    Route::get('empleados/{idEmpleado}/cuadro-mes', [AsignacionController::class, 'cuadroMesEmpleado']);
    
    // Eliminar todo el cuadro de turnos del empleado en un mes/año
    Route::delete('empleados/{idEmpleado}/cuadro-mes', [AsignacionController::class, 'eliminarCuadroMesEmpleado']);

    // Reportes
    Route::get('reportes/resumen-horas', [\App\Http\Controllers\TalentoHumano\CuadroTurnos\ReporteController::class, 'resumenHoras']);

    // Cambios de turno con trazabilidad (intercambio y cobertura)
    Route::get('cambios-turno', [\App\Http\Controllers\TalentoHumano\CuadroTurnos\CambioTurnoController::class, 'index']);
    Route::post('cambios-turno', [\App\Http\Controllers\TalentoHumano\CuadroTurnos\CambioTurnoController::class, 'store']);

    // Asegura que exista un cuadro mensual para una UNIDAD FUNCIONAL (lo crea si no existe)
    Route::post('cuadros/ensure', [AsignacionController::class, 'ensureCuadroUnidad']);

    // =========================================================================
    // ASIGNACIONES INDIVIDUALES
    // =========================================================================
    Route::apiResource('asignaciones', AsignacionController::class)->except(['index']);

    // =========================================================================
    // FESTIVOS
    // =========================================================================
    Route::get('festivos', [FestivoController::class, 'index']);
    Route::post('festivos', [FestivoController::class, 'store']);
    // Reglas parametrizables y generacion por anio (antes de las rutas con {id})
    Route::get('festivos/reglas', [FestivoReglaController::class, 'index']);
    Route::get('festivos/reglas/previsualizar', [FestivoReglaController::class, 'previsualizar']);
    Route::post('festivos/reglas', [FestivoReglaController::class, 'store']);
    Route::put('festivos/reglas/{id}', [FestivoReglaController::class, 'update']);
    Route::delete('festivos/reglas/{id}', [FestivoReglaController::class, 'destroy']);
    Route::post('festivos/generar', [FestivoReglaController::class, 'generar']);
    Route::post('festivos/sincronizar', [FestivoController::class, 'sincronizar']);
    Route::get('festivos/test-conexion', [FestivoController::class, 'testConexion']);
    Route::put('festivos/{id}', [FestivoController::class, 'update']);
    Route::delete('festivos/{id}', [FestivoController::class, 'destroy']);

    // =========================================================================
    // CÁLCULO DE HORAS (4 categorías: normales, nocturnas, festivas, festivas_nocturnas)
    // =========================================================================
    Route::get('calculo/empleado/{idEmpleado}', [CalculoHorasController::class, 'porEmpleadoMes']);
    Route::get('calculo/empleado/{idEmpleado}/rango', [CalculoHorasController::class, 'porEmpleadoRango']);

    // =========================================================================
    // NOVEDADES
    // =========================================================================
    Route::apiResource('novedades', NovedadController::class);

    // Aprobación / rechazo
    Route::post('novedades/{id}/aprobar', [NovedadController::class, 'aprobar']);
    Route::post('novedades/{id}/rechazar', [NovedadController::class, 'rechazar']);

    // =========================================================================
    // TERCEROS: Mapeo + Asignación a Unidades Funcionales
    // =========================================================================
    Route::get('unidades/{unidadId}/todos-empleados', [TurnosTerceroController::class, 'getEmpleadosPorUnidad']);
    Route::post('unidades/{unidadId}/terceros', [TurnosTerceroController::class, 'asignarTercero']);
    Route::delete('unidades/{unidadId}/terceros/{terceroId}', [TurnosTerceroController::class, 'desasignarTercero']);
    Route::get('terceros/por-empresa/{empresaId}', [TurnosTerceroController::class, 'getTercerosPorEmpresa']);
    Route::get('mapeo-unidades/pendientes/{empresaId}', [TurnosTerceroController::class, 'getUnidadesSinMapeo']);
    Route::post('mapeo-unidades', [TurnosTerceroController::class, 'guardarMapeoUnidad']);

    // =========================================================================
    // FRECUENCIAS (Programación recurrente de turnos)
    // =========================================================================
    Route::get('frecuencias/tipos', [FrecuenciaController::class, 'tipos']);
    Route::post('frecuencias/previsualizar', [FrecuenciaController::class, 'previsualizar']);
    Route::post('frecuencias/generar-directo', [FrecuenciaController::class, 'generarDirecto']);
    Route::post('frecuencias/{id}/generar', [FrecuenciaController::class, 'generar']);
    Route::apiResource('frecuencias', FrecuenciaController::class);

    // =========================================================================
    // CARGA MASIVA (Excel: descargar formato + importar)
    // =========================================================================
    Route::get('carga-masiva/formato', [CargaMasivaController::class, 'descargarFormato']);
    Route::post('carga-masiva/importar', [CargaMasivaController::class, 'importar']);

    // =========================================================================
    // PARAMETRIZACIÓN (Recargos + Jornada)
    // =========================================================================
    Route::apiResource('tipos-recargo', TipoRecargoController::class);
    Route::get('parametros-jornada/vigente', [ParametroJornadaController::class, 'vigente']);
    Route::apiResource('parametros-jornada', ParametroJornadaController::class)->except(['show']);
        Route::apiResource('perfiles-jornada', PerfilJornadaController::class)->except(['show']);

    // =========================================================================
    // HORAS EXTRAS (registro manual)
    // =========================================================================
    Route::get('horas-extras', [HoraExtraController::class, 'index']);
    Route::post('horas-extras', [HoraExtraController::class, 'store']);
    Route::delete('horas-extras/{id}', [HoraExtraController::class, 'destroy']);

    // =========================================================================
    // CIERRE DE CUADRO DE TURNOS
    // =========================================================================
    Route::get('cierre-cuadro/parametros', [CierreCuadroController::class, 'parametros']);
    Route::post('cierre-cuadro/parametros', [CierreCuadroController::class, 'guardarParametro']);
    Route::get('cierre-cuadro/estado', [CierreCuadroController::class, 'estado']);
    Route::post('cierre-cuadro/bloquear', [CierreCuadroController::class, 'bloquear']);
    Route::post('cierre-cuadro/desbloquear', [CierreCuadroController::class, 'desbloquear']);
    Route::post('cierre-cuadro/ejecutar-automatico', [CierreCuadroController::class, 'ejecutarAutomatico']);
    Route::get('cierre-cuadro/historial', [CierreCuadroController::class, 'historial']);
    Route::get('cierre-cuadro/verificar', [CierreCuadroController::class, 'verificar']);

    // =========================================================================
    // CONCEPTOS DE CUADRO (fórmulas de cálculo)
    // =========================================================================
    Route::get('conceptos/variables', [ConceptoController::class, 'variables']);
    Route::post('conceptos/probar-formula', [ConceptoController::class, 'probarFormula']);
    Route::apiResource('conceptos', ConceptoController::class);

    // =========================================================================
    // PARÁMETROS DEL CUADRO DE TURNOS
    // =========================================================================
    Route::get('parametros-cuadro', [CtParametroController::class, 'index']);
    Route::put('parametros-cuadro/{clave}', [CtParametroController::class, 'update']);

    // =========================================================================
    // SOLICITUDES DE CONSENTIMIENTO PARA CAMBIO DE TURNO
    // (las rutas públicas /responder/{token} están fuera del grupo auth:api)
    // =========================================================================
    Route::get('cambios-solicitudes', [CambioSolicitudController::class, 'index']);
    Route::post('cambios-solicitudes', [CambioSolicitudController::class, 'store']);
    Route::delete('cambios-solicitudes/{id}', [CambioSolicitudController::class, 'cancel']);
});