<?php

declare(strict_types=1);

use App\Http\Controllers\Accounting\FichasTecnicas\FichAgremiacionPublicaController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichCupsController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichDashboardController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichDetalleController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichFichaController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichParametroController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichPdfController;
use App\Http\Controllers\Accounting\FichasTecnicas\FichValidacionController;
use Illuminate\Support\Facades\Route;

/**
 * Rutas del módulo Fichas Técnicas Médicas (Contabilidad).
 *
 * Se monta bajo el prefijo `api/fichas-tecnicas` con `auth:api` +
 * `check.user.active` aplicados desde `routes/api.php`.
 *
 * Sustituye la navegación por archivos del sistema JADE legacy, donde cada
 * pantalla era un .php con su propia consulta y control de acceso por
 * comparación de cadenas sobre `$_SESSION['rol']`.
 */

// ── Validación pública de la agremiación (enlace por correo, SIN autenticación) ──
// Estas rutas se montan dentro del grupo `auth:api` de routes/api.php, por eso se
// excluye ese middleware aquí. El acceso lo da el token (64 caracteres, solo se
// guarda su hash). URL: /api/fichas-tecnicas/publico/validacion-agremiacion/{token}
Route::prefix('publico/validacion-agremiacion')
    ->withoutMiddleware(['auth:api', 'check.user.active'])
    ->group(function (): void {
        Route::get('{token}', [FichAgremiacionPublicaController::class, 'resumen'])
            ->middleware('throttle:30,1');
        Route::get('{token}/pdf', [FichAgremiacionPublicaController::class, 'pdf'])
            ->middleware('throttle:20,1');
        Route::post('{token}', [FichAgremiacionPublicaController::class, 'decidir'])
            ->middleware('throttle:10,1');
    });

// ── Dashboard e indicadores ─────────────────────────────────────────────
Route::prefix('dashboard')->middleware('check.permission:fichas-ver,fichas-visible,fichas-bandeja-visible')->group(function (): void {
    Route::get('/',                [FichDashboardController::class, 'index']);
    Route::get('/indicadores',     [FichDashboardController::class, 'indicadores']);
    Route::get('/por-sucursal',    [FichDashboardController::class, 'porSucursal']);
    Route::get('/proximas-vencer', [FichDashboardController::class, 'proximasAVencer']);
    // KPIs compactos para las tarjetas de la bandeja (aprobadas / en proceso / rechazadas)
    Route::get('/resumen-bandeja', [FichDashboardController::class, 'resumenBandeja']);
});

// ── Catálogos y cascadas de formulario ──────────────────────────────────
// Deben declararse antes de `fichas/{id}` para no ser capturadas por el patrón.
// Lectura: cualquier perfil que use formularios, bandeja o parametrización.
// Escritura (POST/PUT/PATCH): solo ichas-parametrizar.
$lecturaCatalogos = 'check.permission:fichas-generar,fichas-editar,fichas-solicitar-modif,fichas-ver,fichas-bandeja-visible,fichas-parametrizar,fichas-param-visible';
$escrituraCatalogos = 'check.permission:fichas-parametrizar';

Route::prefix('parametros')->group(function () use ($lecturaCatalogos, $escrituraCatalogos): void {
    Route::get('/opciones', [FichParametroController::class, 'opciones'])->middleware($lecturaCatalogos);

    Route::get('/especialidades/{idEspecialidad}/profesionales', [FichParametroController::class, 'profesionalesPorEspecialidad'])
        ->whereNumber('idEspecialidad')->middleware($lecturaCatalogos);

    // Búsqueda de profesionales desde Fabric (sustituye fich_profesionales local).
    // GET /fichas-tecnicas/parametros/profesionales/buscar?q=MARIA&limit=30
    Route::get('/profesionales/buscar', [FichParametroController::class, 'buscarProfesionales'])->middleware($lecturaCatalogos);
    Route::get('/tipos-servicio/{idTipoServicio}/observaciones', [FichParametroController::class, 'observacionesPorTipoServicio'])
        ->whereNumber('idTipoServicio')->middleware($lecturaCatalogos);

    // Alcance de la ficha: sucursales por empresa y sedes por sucursal(es).
    Route::get('/empresas/{idEmpresa}/sucursales', [FichParametroController::class, 'sucursalesPorEmpresa'])
        ->whereNumber('idEmpresa')->middleware($lecturaCatalogos);
    Route::get('/sucursales/{idSucursal}/sedes', [FichParametroController::class, 'sedesPorSucursal'])
        ->whereNumber('idSucursal')->middleware($lecturaCatalogos);
    Route::get('/sedes', [FichParametroController::class, 'sedesPorSucursal'])->middleware($lecturaCatalogos);

    Route::post('/profesionales/{idProfesional}/especialidades', [FichParametroController::class, 'asignarEspecialidades'])
        ->whereNumber('idProfesional')->middleware($escrituraCatalogos);
    Route::post('/obs-items/{idObsItem}/tipos-servicio', [FichParametroController::class, 'asignarTiposServicio'])
        ->whereNumber('idObsItem')->middleware($escrituraCatalogos);

    // CRUD genérico: agremiaciones | profesionales | especialidades |
    // tipos-servicio | objetos-contrato | obs-items | homologos
    $catalogos = 'agremiaciones|profesionales|especialidades|tipos-servicio|objetos-contrato|obs-items|homologos|formas-pago';

    Route::get('/{catalogo}',                    [FichParametroController::class, 'index'])->where('catalogo', $catalogos)->middleware($lecturaCatalogos);
    Route::post('/{catalogo}',                   [FichParametroController::class, 'store'])->where('catalogo', $catalogos)->middleware($escrituraCatalogos);
    Route::put('/{catalogo}/{id}',               [FichParametroController::class, 'update'])->where('catalogo', $catalogos)->whereNumber('id')->middleware($escrituraCatalogos);
    Route::patch('/{catalogo}/{id}/estado',      [FichParametroController::class, 'cambiarEstado'])->where('catalogo', $catalogos)->whereNumber('id')->middleware($escrituraCatalogos);
});

// ── Tarifarios: CUPS, homólogos y SOAT ──────────────────────────────────
Route::prefix('cups')->middleware('check.permission:fichas-cups-buscar')->group(function (): void {
    Route::get('/',              [FichCupsController::class, 'buscarCups']);
    Route::get('/autocompletar', [FichCupsController::class, 'autocompletarCups']);
    Route::get('/grupos',        [FichCupsController::class, 'grupos']);
    Route::get('/subgrupos',     [FichCupsController::class, 'subgrupos']);
    Route::get('/{codeCups}/homologos', [FichCupsController::class, 'homologosDeCups'])
        ->where('codeCups', '[0-9A-Za-z\.\-]{1,10}');
    Route::get('/{cups}/fichas', [FichCupsController::class, 'fichasPorCups'])
        ->where('cups', '[0-9A-Za-z\.\-]{1,10}');
});

Route::prefix('homologos')->middleware('check.permission:fichas-cups-buscar')->group(function (): void {
    Route::get('/',              [FichCupsController::class, 'buscarHomologos']);
    Route::get('/autocompletar', [FichCupsController::class, 'autocompletarHomologos']);
});

Route::get('tarifarios/{manual}', [FichCupsController::class, 'tarifario'])
    ->where('manual', 'iss|soat|institucional')
    ->middleware('check.permission:fichas-cups-buscar');

Route::prefix('soat')->middleware('check.permission:fichas-cups-buscar')->group(function (): void {
    Route::get('/',           [FichCupsController::class, 'buscarSoat']);
    Route::get('/vigencias',  [FichCupsController::class, 'vigenciasSoat']);
});

// ── Verificación previa de conflictos de profesionales ──────────────────
// RN-01 devuelve alertas informativas; RN-02 devuelve bloqueos.
Route::post('fichas/verificar-conflictos', [FichFichaController::class, 'verificarConflictos'])
    ->middleware('check.permission:fichas-generar,fichas-editar,fichas-solicitar-modif');

// ── RN-03: estado de la ventana de envío a autorización ─────────────────
// El frontend la consulta para deshabilitar el botón con el mismo criterio
// que valida el backend, en lugar de replicar la regla del día 21.
Route::get('flujo/ventana-envio', [FichValidacionController::class, 'ventanaEnvio'])
    ->middleware('check.permission:fichas-enviar,fichas-generar,fichas-editar,fichas-ver');

// ── Fichas técnicas ─────────────────────────────────────────────────────
Route::prefix('fichas')->group(function (): void {
    Route::get('/',      [FichFichaController::class, 'index'])
        ->middleware('check.permission:fichas-ver,fichas-visible,fichas-bandeja-visible');
    Route::post('/',     [FichFichaController::class, 'store'])
        ->middleware('check.permission:fichas-generar');

    Route::prefix('{id}')->whereNumber('id')->group(function (): void {
        Route::get('/',    [FichFichaController::class, 'show'])->middleware('check.permission:fichas-ver');
        Route::put('/',    [FichFichaController::class, 'update'])->middleware('check.permission:fichas-editar');
        Route::delete('/', [FichFichaController::class, 'destroy'])->middleware('check.permission:fichas-cancelar');

        Route::get('/historial', [FichFichaController::class, 'historial'])->middleware('check.permission:fichas-ver');
        Route::get('/versiones', [FichFichaController::class, 'versiones'])->middleware('check.permission:fichas-ver');
        Route::put('/profesionales', [FichFichaController::class, 'sincronizarProfesionales'])
            ->middleware('check.permission:fichas-editar');

        // Servicios / ítems (paso 2)
        Route::get('/detalles',                [FichDetalleController::class, 'index'])->middleware('check.permission:fichas-ver');
        Route::post('/detalles',               [FichDetalleController::class, 'store'])->middleware('check.permission:fichas-editar');
        Route::put('/detalles/{idDetalle}',    [FichDetalleController::class, 'update'])->whereNumber('idDetalle')
            ->middleware('check.permission:fichas-editar');
        Route::delete('/detalles/{idDetalle}', [FichDetalleController::class, 'destroy'])->whereNumber('idDetalle')
            ->middleware('check.permission:fichas-editar');

        // Observaciones generales (paso 3)
        Route::post('/observaciones',                     [FichDetalleController::class, 'storeObservacion'])
            ->middleware('check.permission:fichas-editar');
        Route::delete('/observaciones/{idObservacion}',    [FichDetalleController::class, 'destroyObservacion'])->whereNumber('idObservacion')
            ->middleware('check.permission:fichas-editar');

        // Flujo de doble validación — endpoint unificado.
        // El estado destino lo resuelve el backend según el estado actual.
        Route::post('/validar/{accion}', [FichValidacionController::class, 'procesar'])
            ->where('accion', 'enviar|autorizar|aprobar|rechazar|reenviar')
            // Permiso exacto por acción: FichAutorizacionService::garantizar en el controlador.
            ->middleware('check.permission:fichas-enviar,fichas-autorizar,fichas-aprobar,fichas-rechazar');

        // Validación de la agremiación: estado para la UI y reenvío del enlace por correo.
        Route::get('/agremiacion', [FichValidacionController::class, 'agremiacion'])
            ->middleware('check.permission:fichas-ver');
        Route::post('/agremiacion/reenviar', [FichValidacionController::class, 'reenviarAgremiacion'])
            ->middleware('check.permission:fichas-aprobar,fichas-enviar');
        Route::get('/consecutivo-sugerido', [FichValidacionController::class, 'consecutivoSugerido'])
            ->middleware('check.permission:fichas-aprobar');

        // Acciones habilitadas + trazabilidad del flujo para el usuario actual.
        Route::get('/acciones',     [FichValidacionController::class, 'acciones'])->middleware('check.permission:fichas-ver');
        Route::get('/trazabilidad', [FichValidacionController::class, 'trazabilidad'])->middleware('check.permission:fichas-ver');

        // Modificación de una ficha aprobada/vigente: crea nueva versión (OS)
        // y reinicia el flujo de aprobación.
        Route::post('/solicitar-modificacion', [FichValidacionController::class, 'solicitarModificacion'])
            ->middleware('check.permission:fichas-solicitar-modif');

        // Actualizaciones (OS) — creación directa
        Route::post('/actualizaciones', [FichFichaController::class, 'crearActualizacion'])
            ->middleware('check.permission:fichas-solicitar-modif');

        // PDF
        Route::get('/pdf',         [FichPdfController::class, 'generar'])->middleware('check.permission:fichas-pdf');
        Route::get('/pdf/base64',  [FichPdfController::class, 'base64'])->middleware('check.permission:fichas-pdf');
        Route::get('/pdf/preview', [FichPdfController::class, 'preview'])->middleware('check.permission:fichas-pdf');
    });
});
