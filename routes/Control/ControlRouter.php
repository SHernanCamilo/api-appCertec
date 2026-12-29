<?php

use App\Http\Controllers\Control\AccesosControlController;
use App\Http\Controllers\Control\AuditoriaControlController;
use App\Http\Controllers\Control\EmpresasControlController;
use App\Http\Controllers\Control\MfaControlController;
use App\Http\Controllers\Control\PlataformaController;
use App\Http\Controllers\Control\RolesControlController;
use Illuminate\Support\Facades\Route;

/*
 * Administrador de la plataforma (base de control). Se incluye desde routes/api.php bajo el prefijo "control".
 * Cada ruta exige un permiso (ver App\Services\Control\Permisos\CatalogoPermisos). El super administrador los tiene todos.
 * Todo lo que modifica o consulta datos del panel exige además la verificación en dos pasos vigente (mfa.plataforma).
 */

Route::middleware(['auth:api', 'check.user.active'])->group(function () {
    // Cualquier usuario autenticado puede preguntar qué ve del Administrador (la interfaz lo usa para el menú)
    Route::get('yo', [PlataformaController::class, 'yo']);

    // Verificación en dos pasos: antes de la exigencia de MFA, con límite de intentos por minuto
    Route::get('mfa/estado', [MfaControlController::class, 'estado']);
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('mfa/iniciar', [MfaControlController::class, 'iniciar']);
        Route::post('mfa/confirmar', [MfaControlController::class, 'confirmar']);
        Route::post('mfa/verificar', [MfaControlController::class, 'verificar']);
    });

    Route::middleware('mfa.plataforma')->group(function () {
        Route::get('resumen', [PlataformaController::class, 'resumen'])->middleware('permiso.plataforma:admin.resumen.ver');

        // Empresas
        Route::get('empresas', [EmpresasControlController::class, 'index'])->middleware('permiso.plataforma:admin.empresas.ver,admin.accesos.ver,admin.auditoria.ver');
        Route::get('empresas/{id}', [EmpresasControlController::class, 'show'])->whereNumber('id')->middleware('permiso.plataforma:admin.empresas.ver');
        Route::post('empresas', [EmpresasControlController::class, 'store'])->middleware('permiso.plataforma:admin.empresas.crear');
        Route::put('empresas/{id}', [EmpresasControlController::class, 'update'])->whereNumber('id')->middleware('permiso.plataforma:admin.empresas.editar');
        Route::put('empresas/{id}/conexion', [EmpresasControlController::class, 'guardarConexion'])->whereNumber('id')->middleware('permiso.plataforma:admin.conexiones.editar');
        Route::post('empresas/{id}/conexion/probar', [EmpresasControlController::class, 'probarConexion'])->whereNumber('id')->middleware('permiso.plataforma:admin.conexiones.editar');
        // Estructura de la base propia de la empresa: consultar y preparar (crear tablas y vistas). Solo super administradores
        Route::get('empresas/{id}/estructura', [EmpresasControlController::class, 'estructura'])->whereNumber('id')->middleware('superadmin.plataforma');
        Route::post('empresas/{id}/estructura/preparar', [EmpresasControlController::class, 'prepararEstructura'])->whereNumber('id')->middleware(['superadmin.plataforma', 'throttle:6,1']);
        // Dominios de correo permitidos de la empresa (única fuente: base de control)
        Route::get('empresas/{id}/dominios', [EmpresasControlController::class, 'dominios'])->whereNumber('id')->middleware('permiso.plataforma:admin.empresas.ver');
        Route::post('empresas/{id}/dominios', [EmpresasControlController::class, 'guardarDominio'])->whereNumber('id')->middleware('permiso.plataforma:admin.empresas.editar');
        Route::put('empresas/{id}/dominios/{dominioId}', [EmpresasControlController::class, 'guardarDominio'])->whereNumber(['id', 'dominioId'])->middleware('permiso.plataforma:admin.empresas.editar');
        Route::delete('empresas/{id}/dominios/{dominioId}', [EmpresasControlController::class, 'eliminarDominio'])->whereNumber(['id', 'dominioId'])->middleware('permiso.plataforma:admin.empresas.editar');
        // Copiar la aplicación de Azure de otra empresa (el secreto no sale del servidor)
        Route::get('empresas/{id}/azure/{proposito}/origenes', [EmpresasControlController::class, 'origenesAzure'])->whereNumber('id')->middleware('permiso.plataforma:admin.azure.editar');
        Route::post('empresas/{id}/azure/{proposito}/copiar', [EmpresasControlController::class, 'copiarAzure'])->whereNumber('id')->middleware('permiso.plataforma:admin.azure.editar');
        Route::put('empresas/{id}/azure/{proposito}', [EmpresasControlController::class, 'guardarAzure'])->whereNumber('id')->middleware('permiso.plataforma:admin.azure.editar');

        // Configuración
        Route::get('configuraciones', [EmpresasControlController::class, 'configuracionGlobal'])->middleware('permiso.plataforma:admin.config.ver');
        Route::put('configuraciones', [EmpresasControlController::class, 'guardarConfiguracion'])->middleware('permiso.plataforma:admin.config.editar');

        // Accesos de usuarios
        Route::get('accesos/usuarios', [AccesosControlController::class, 'index'])->middleware('permiso.plataforma:admin.accesos.ver,admin.roles.ver');
        Route::get('accesos/usuarios/{id}', [AccesosControlController::class, 'show'])->whereNumber('id')->middleware('permiso.plataforma:admin.accesos.ver,admin.roles.ver');
        Route::put('accesos/usuarios/{id}/empresas/{empresaId}', [AccesosControlController::class, 'otorgar'])->whereNumber(['id', 'empresaId'])->middleware('permiso.plataforma:admin.accesos.editar');
        Route::delete('accesos/usuarios/{id}/empresas/{empresaId}', [AccesosControlController::class, 'revocar'])->whereNumber(['id', 'empresaId'])->middleware('permiso.plataforma:admin.accesos.editar');
        // Otorgar o quitar el rol de super administrador, o restablecer la verificación de otro, es exclusivo de un super administrador
        Route::put('accesos/usuarios/{id}/superadmin', [AccesosControlController::class, 'superadmin'])->whereNumber('id')->middleware('superadmin.plataforma');
        Route::delete('accesos/usuarios/{id}/mfa', [MfaControlController::class, 'restablecer'])->whereNumber('id')->middleware('superadmin.plataforma');

        // Roles y permisos del Administrador
        Route::get('permisos', [RolesControlController::class, 'permisos'])->middleware('permiso.plataforma:admin.roles.ver');
        Route::get('roles', [RolesControlController::class, 'index'])->middleware('permiso.plataforma:admin.roles.ver');
        Route::post('roles', [RolesControlController::class, 'store'])->middleware('permiso.plataforma:admin.roles.editar');
        Route::put('roles/{id}', [RolesControlController::class, 'update'])->whereNumber('id')->middleware('permiso.plataforma:admin.roles.editar');
        Route::delete('roles/{id}', [RolesControlController::class, 'destroy'])->whereNumber('id')->middleware('permiso.plataforma:admin.roles.editar');
        Route::put('accesos/usuarios/{id}/roles', [RolesControlController::class, 'asignar'])->whereNumber('id')->middleware('permiso.plataforma:admin.roles.editar');

        Route::get('auditoria', [AuditoriaControlController::class, 'index'])->middleware('permiso.plataforma:admin.auditoria.ver');
    });
});
