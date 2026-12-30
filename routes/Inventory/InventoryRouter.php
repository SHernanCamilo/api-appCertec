<?php

use Illuminate\Support\Facades\Route;

// =========================================================================
// PRODUCTOS (Farmacia)
// =========================================================================
Route::post('productos/bulk-validate', [App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class, 'validateBulkProducts']);
Route::get('productos/cum/validar', [App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class, 'validateCum']);
Route::apiResource('productos', App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class);

// Dashboard
Route::get('dashboard/stats', [App\Http\Controllers\Inventory\Pharmacy\InvDashboardController::class, 'getStats']);

// Reportes unificados de Farmacia (tablero BI: pedidos + OC + recepciones)
Route::get('reportes/dashboard', [App\Http\Controllers\Inventory\Pharmacy\InvReporteController::class, 'dashboard']);
// Tablero de tiempos de gestión (Pedido → OC → Recepción)
Route::get('reportes/tiempos', [App\Http\Controllers\Inventory\Pharmacy\InvReporteController::class, 'tiempos']);
// Trazabilidad de un producto a través de las órdenes de compra
Route::get('reportes/trazabilidad-producto', [App\Http\Controllers\Inventory\Pharmacy\InvReporteController::class, 'trazabilidadProducto']);

// Pedidos
// Las rutas específicas van ANTES del apiResource para que el wildcard {pedido} no las capture.
Route::get('pedidos/sucursales-disponibles', [App\Http\Controllers\Inventory\Pharmacy\InvPedidoController::class, 'sucursalesDisponibles']);
// Confirmar/aprobar y rechazar un pedido: solo el Jefe de Almacén (permiso 'confirmar-pedido').
Route::patch('pedidos/{pedido}/confirmar', [App\Http\Controllers\Inventory\Pharmacy\InvPedidoController::class, 'confirmar'])
    ->middleware('check.permission:confirmar-pedido');
Route::patch('pedidos/{pedido}/rechazar', [App\Http\Controllers\Inventory\Pharmacy\InvPedidoController::class, 'rechazar'])
    ->middleware('check.permission:confirmar-pedido');
Route::patch('pedidos/{pedido}/estado', [App\Http\Controllers\Inventory\Pharmacy\InvPedidoController::class, 'cambiarEstado']);
Route::apiResource('pedidos', App\Http\Controllers\Inventory\Pharmacy\InvPedidoController::class);

// Órdenes de Compra
// Las rutas específicas van ANTES del apiResource para que el wildcard {orden} no las capture.
Route::get('ordenes-compra/sucursales-disponibles', [App\Http\Controllers\Inventory\Pharmacy\InvOrdenCompraController::class, 'sucursalesDisponibles']);
Route::get('ordenes-compra/proveedores', [App\Http\Controllers\Inventory\Pharmacy\InvOrdenCompraController::class, 'proveedores']);
Route::post('ordenes-compra/sync', [App\Http\Controllers\Inventory\Pharmacy\InvOrdenCompraController::class, 'sync']);
Route::patch('ordenes-compra/{orden}/estado', [App\Http\Controllers\Inventory\Pharmacy\InvOrdenCompraController::class, 'cambiarEstado']);
Route::apiResource('ordenes-compra', App\Http\Controllers\Inventory\Pharmacy\InvOrdenCompraController::class);

// Recepciones Técnicas
// Rutas específicas ANTES del apiResource para que el wildcard {recepcion} no las capture.
Route::get('recepciones/tabla-muestreo', [App\Http\Controllers\Inventory\Pharmacy\InvRecepcionController::class, 'tablaMuestreo']);
Route::patch('recepciones/{recepcion}/confirmar', [App\Http\Controllers\Inventory\Pharmacy\InvRecepcionController::class, 'confirmar']);
// Finalizar la recepción técnica de una OC: SOLO el Jefe de Almacén (permiso confirmar-recepcion).
Route::patch('recepciones/{compra}/confirmar-tecnica', [App\Http\Controllers\Inventory\Pharmacy\InvRecepcionController::class, 'confirmarTecnica'])
    ->middleware('check.permission:confirmar-recepcion');
Route::apiResource('recepciones', App\Http\Controllers\Inventory\Pharmacy\InvRecepcionController::class);

// =========================================================================
// ACTIVOS FIJOS — Toma de inventario y trazabilidad
//
// El maestro de activos es de solo lectura (vista Fabric ra.VW_Fixed_DetalleActivos).
// Lo que se escribe son las novedades encontradas en sitio (inv_traz_activo).
//
// Las rutas específicas van ANTES de /{placa} para que no las capture el wildcard.
// =========================================================================
Route::prefix('activos-fijos')->group(function () {
    $controller = App\Http\Controllers\Inventory\InvActivoFijoController::class;

    Route::get('columnas', [$controller, 'columnas']);
    Route::get('opciones', [$controller, 'opciones']);
    Route::get('buscar', [$controller, 'buscar']);

    Route::get('trazabilidad/resumen', [$controller, 'resumen']);
    Route::get('trazabilidad', [$controller, 'trazabilidad']);

    Route::get('exportar', [$controller, 'exportar']);
    Route::get('exportar-csv', [$controller, 'exportarCsv']);
    Route::get('exportar-pdf', [$controller, 'exportarPdf']);
    Route::get('localizaciones', [$controller, 'localizaciones']);
    Route::get('responsables', [$controller, 'responsables']);
    Route::get('validar-periodicidad', [$controller, 'validarPeriodicidad']);

    // Localidades / Ubicaciones (cobertura de inventario)
    Route::get('localidades/activos', [$controller, 'activosPorLocalidad']);
    Route::get('localidades/exportar', [$controller, 'exportarLocalidades']);
    Route::get('localidades', [$controller, 'localidades']);
    Route::get('unidades-funcionales', [$controller, 'unidadesFuncionales']);
    Route::get('empleados', [$controller, 'empleados']);
    Route::get('centros-costo', [$controller, 'centrosCosto']);

    Route::post('novedad', [$controller, 'registrarNovedad']);
    Route::post('novedad-externa', [$controller, 'registrarNovedadExterna']);

    Route::get('{placa}/exportar', [$controller, 'exportarHistorialActivo'])->where('placa', '[A-Za-z0-9\-_.]+');
    Route::get('{placa}/historial', [$controller, 'historial'])->where('placa', '[A-Za-z0-9\-_.]+');
    Route::get('{placa}', [$controller, 'show'])->where('placa', '[A-Za-z0-9\-_.]+');
});

// =========================================================================
// TIPOS DE INVENTARIO — Parametrización
// =========================================================================
Route::prefix('tipos-inventario')->group(function () {
    $controller = App\Http\Controllers\Inventory\TiposInventarioController::class;

    Route::get('/', [$controller, 'index']);
    Route::post('/', [$controller, 'store']);
    Route::put('{id}', [$controller, 'update']);
    Route::delete('{id}', [$controller, 'destroy']);
    Route::patch('{id}/estado', [$controller, 'toggleEstado']);
});

// =========================================================================
// ROPA HOSPITALARIA — Parámetros (prendas, cupos y constantes)
// =========================================================================
Route::prefix('ropa-hospitalaria')->group(function () {
    $controller = App\Http\Controllers\Inventory\Ropa\RopaParametroController::class;
    $lectura = 'check.permission:inv-ropa-param-ver,inv-ropa-param-visible,inv-ropa-toma-ver,inv-ropa-toma-visible,inv-ropa-rep-ver,inv-ropa-rep-visible';

    Route::get('prendas', [$controller, 'prendas'])->middleware($lectura);
    Route::post('prendas', [$controller, 'crearPrenda'])->middleware('check.permission:inv-ropa-param-crear');
    Route::put('prendas/{id}', [$controller, 'actualizarPrenda'])->middleware('check.permission:inv-ropa-param-editar')->whereNumber('id');
    Route::delete('prendas/{id}', [$controller, 'eliminarPrenda'])->middleware('check.permission:inv-ropa-param-eliminar')->whereNumber('id');

    Route::get('unidades', [$controller, 'unidades'])->middleware($lectura);
    Route::put('unidades/{id}/cupo', [$controller, 'guardarCupo'])->middleware('check.permission:inv-ropa-param-editar')->whereNumber('id');

    Route::get('constantes', [$controller, 'constantes'])->middleware('check.permission:inv-ropa-param-ver,inv-ropa-param-visible');
    Route::post('constantes', [$controller, 'crearConstante'])->middleware('check.permission:inv-ropa-param-crear');
    Route::put('constantes/{id}', [$controller, 'actualizarConstante'])->middleware('check.permission:inv-ropa-param-editar')->whereNumber('id');
    Route::delete('constantes/{id}', [$controller, 'eliminarConstante'])->middleware('check.permission:inv-ropa-param-eliminar')->whereNumber('id');

    $toma = App\Http\Controllers\Inventory\Ropa\RopaInventarioController::class;
    Route::get('reporte-propio', [$toma, 'reportePropio'])->middleware('check.permission:inv-ropa-rep-ver,inv-ropa-rep-visible');
    Route::get('inventario-general', [$toma, 'inventarioGeneral'])->middleware('check.permission:inv-ropa-general');
    Route::get('periodos', [$toma, 'periodos'])->middleware('check.permission:inv-ropa-rep-ver,inv-ropa-rep-visible,inv-ropa-general');
    Route::get('ubicaciones', [$toma, 'ubicaciones'])->middleware('check.permission:inv-ropa-rep-ver,inv-ropa-rep-visible,inv-ropa-general');
    Route::get('movimientos', [$toma, 'movimientos'])->middleware('check.permission:inv-ropa-general');
    Route::post('movimientos', [$toma, 'crearMovimiento'])->middleware(['check.permission:inv-ropa-general', 'check.permission:inv-ropa-movimiento']);
    Route::delete('movimientos/{id}', [$toma, 'quitarMovimiento'])->middleware(['check.permission:inv-ropa-general', 'check.permission:inv-ropa-movimiento'])->whereNumber('id');
    Route::get('inventarios', [$toma, 'index'])->middleware('check.permission:inv-ropa-toma-ver,inv-ropa-toma-visible,inv-ropa-rep-ver,inv-ropa-rep-visible');
    Route::post('inventarios', [$toma, 'abrir'])->middleware('check.permission:inv-ropa-toma-crear');
    Route::get('inventarios/apoyo', [$toma, 'apoyo'])->middleware('check.permission:inv-ropa-toma-ver,inv-ropa-toma-visible');
    Route::get('inventarios/borrador', [$toma, 'borradorUnidad'])->middleware('check.permission:inv-ropa-toma-ver,inv-ropa-toma-visible');
    Route::get('inventarios/{id}', [$toma, 'ver'])->middleware('check.permission:inv-ropa-toma-ver,inv-ropa-toma-visible')->whereNumber('id');
    Route::post('inventarios/{id}/lineas', [$toma, 'agregarLinea'])->middleware('check.permission:inv-ropa-toma-editar')->whereNumber('id');
    Route::put('inventarios/{id}/camas', [$toma, 'actualizarCamas'])->middleware('check.permission:inv-ropa-param-editar')->whereNumber('id');
    Route::delete('inventarios/{id}/lineas', [$toma, 'vaciar'])->middleware('check.permission:inv-ropa-toma-editar')->whereNumber('id');
    Route::delete('inventarios/{id}/lineas/{linea}', [$toma, 'quitarLinea'])->middleware('check.permission:inv-ropa-toma-editar')->whereNumber(['id', 'linea']);
    Route::post('inventarios/{id}/guardar', [$toma, 'guardar'])->middleware('check.permission:inv-ropa-toma-editar')->whereNumber('id');
    Route::post('inventarios/{id}/cerrar', [$toma, 'cerrar'])->middleware('check.permission:inv-ropa-toma-editar')->whereNumber('id');
});

// =========================================================================
// FRACTTAL — tickets de GLPI a solicitudes de trabajo
// =========================================================================
Route::prefix('fracttal')->group(function () {
    $controller = App\Http\Controllers\Inventory\Fracttal\FracttalIntegracionController::class;

    Route::get('dashboard', [$controller, 'dashboard']);
    Route::post('ejecutar', [$controller, 'ejecutar']);
    Route::post('middleware', [$controller, 'ejecutarMiddleware']);
});

// =========================================================================
// INVIMA (datos.gov.co)
// =========================================================================
Route::prefix('invima')->group(function () {
    Route::get('buscar', [App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class, 'searchInvima']);
    Route::get('validar/{code}', [App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class, 'validateInvima']);
    Route::get('mvd', [App\Http\Controllers\Inventory\Pharmacy\InvProductoController::class, 'searchMvd']);
});

