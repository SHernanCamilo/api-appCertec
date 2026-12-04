<?php

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Services\TalentoHumano\CuadroTurnos\AccessControlService;
use App\Services\TalentoHumano\CuadroTurnos\ReporteHorasService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /turnos/reportes/resumen-horas?id_unidad=&anio=&mes=
 */
class ReporteController extends Controller
{
    public function resumenHoras(Request $request, ReporteHorasService $service): JsonResponse
    {
        $datos = $request->validate([
            'id_unidad' => 'required|integer|exists:config_unidades_funcionales,id',
            'anio'      => 'required|integer|min:2020|max:2100',
            'mes'       => 'required|integer|min:1|max:12',
        ]);

        if (!(new AccessControlService(auth()->user()))->tieneAccesoUnidad((int) $datos['id_unidad'])) {
            return response()->json(['success' => false, 'message' => 'No tienes acceso a esta unidad.'], 403);
        }

        return response()->json([
            'success' => true,
            'data'    => $service->resumen((int) $datos['id_unidad'], (int) $datos['anio'], (int) $datos['mes']),
        ]);
    }
}
