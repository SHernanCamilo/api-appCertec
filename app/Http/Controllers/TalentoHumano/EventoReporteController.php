<?php

namespace App\Http\Controllers\TalentoHumano;

use App\Http\Controllers\Controller;
use App\Services\TalentoHumano\EventoReporteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventoReporteController extends Controller
{
    public function __construct(private readonly EventoReporteService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'fecha_desde' => 'required|date_format:Y-m-d',
            'fecha_hasta' => 'required|date_format:Y-m-d',
            'empresa_id' => 'nullable|integer',
            'sucursal_id' => 'nullable|integer',
            'sede_id' => 'nullable|integer',
            'estado' => 'nullable|integer|between:1,6',
        ]);

        $user = auth('api')->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Usuario no autenticado'], 401);
        }

        try {
            return response()->json([
                'success' => true,
                'data' => $this->service->generar($user, $request->all()),
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['success' => false, 'message' => 'Error al generar el reporte de eventos'], 500);
        }
    }
}
