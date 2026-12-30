<?php

use App\Http\Controllers\Herramientas\GestorProyectosController;
use Illuminate\Support\Facades\Route;

$verAlguno = 'check.permission:herr-gp-inicio-ver,herr-gp-tareas-ver,herr-gp-reportes-ver,herr-gp-config-ver';
$verTareas = 'check.permission:herr-gp-tareas-ver,herr-gp-config-ver';
$editarTareas = 'check.permission:herr-gp-tareas-editar';

Route::controller(GestorProyectosController::class)->group(function () use ($verAlguno, $verTareas, $editarTareas) {
    Route::get('/catalogos', 'catalogos')->middleware($verAlguno);
    Route::get('/vistas', 'vistas')->middleware($verAlguno);
    Route::get('/dashboard', 'dashboard')->middleware('check.permission:herr-gp-inicio-ver');
    Route::get('/reportes', 'reportes')->middleware('check.permission:herr-gp-reportes-ver');

    Route::get('/proyectos', 'proyectos')->middleware($verAlguno);
    Route::post('/proyectos', 'guardarProyecto')->middleware('check.permission:herr-gp-config-crear,herr-gp-tareas-crear');
    Route::put('/proyectos/{id}', 'guardarProyecto')->whereNumber('id')->middleware('check.permission:herr-gp-config-editar,herr-gp-tareas-crear');
    Route::delete('/proyectos/{id}', 'eliminarProyecto')->whereNumber('id')->middleware('check.permission:herr-gp-config-eliminar,herr-gp-tareas-crear');

    Route::get('/tareas', 'tareas')->middleware($verTareas);
    Route::post('/tareas/cargue/previsualizar', 'previsualizarCargue')->middleware('check.permission:herr-gp-tareas-crear');
    Route::post('/tareas/cargue', 'cargarPlan')->middleware('check.permission:herr-gp-tareas-crear');
    Route::get('/tareas/{id}', 'detalleTarea')->whereNumber('id')->middleware($verTareas);
    Route::post('/tareas', 'crearTarea')->middleware('check.permission:herr-gp-tareas-crear');
    Route::match(['put', 'patch'], '/tareas/{id}', 'actualizarTarea')->whereNumber('id')->middleware($editarTareas);
    Route::delete('/tareas/{id}', 'eliminarTarea')->whereNumber('id')->middleware('check.permission:herr-gp-tareas-eliminar');
    Route::post('/tareas/{id}/comentarios', 'comentar')->whereNumber('id')->middleware($editarTareas);
    Route::post('/tareas/{id}/seguimientos', 'crearSeguimiento')->whereNumber('id')->middleware($editarTareas);
    Route::patch('/seguimientos/{id}', 'actualizarSeguimiento')->whereNumber('id')->middleware($editarTareas);
    Route::delete('/seguimientos/{id}', 'eliminarSeguimiento')->whereNumber('id')->middleware($editarTareas);

    Route::get('/actividades', 'actividades')->middleware('check.permission:herr-gp-reportes-ver');
    Route::post('/actividades', 'registrarActividad')->middleware('check.permission:herr-gp-tareas-crear');
});
