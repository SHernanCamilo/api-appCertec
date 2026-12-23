<?php

namespace App\Http\Controllers\TalentoHumano;

use App\Http\Controllers\Controller;
use App\Services\TalentoHumano\EventoParametroReglaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EventoParametroReglaController extends Controller
{
    public function __construct(private readonly EventoParametroReglaService $service)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->service->obtener()]);
    }

    public function update(Request $request): JsonResponse
    {
        $request->validate([
            'duracion_minima_minutos' => 'required|integer|min:0|max:1440',
            'duracion_maxima_horas' => 'nullable|numeric|min:0',
            'suma_horas_maxima' => 'nullable|numeric|min:0',
            'cruce_activo' => 'required|boolean',
            'cruce_estados' => 'required|array|min:1',
            'cruce_estados.*' => 'integer|between:1,6',
            'permitir_fechas_pasadas' => 'required|boolean',
            'permitir_fechas_futuras' => 'required|boolean',
            'dias_atras' => 'nullable|integer|min:0',
            'dias_adelante' => 'nullable|integer|min:0',
            'redondeo_desde' => 'required|numeric|min:0.01|max:0.99',
            'estados_editar' => 'required|array|min:1',
            'estados_editar.*' => 'integer|between:1,6',
            'permitir_corregir_rechazo' => 'required|boolean',
            'estados_anular' => 'required|array|min:1',
            'estados_anular.*' => 'integer|between:1,6',
            'rechazo_devuelve_aprobar' => 'required|boolean',
            'rechazo_devuelve_autorizar' => 'required|boolean',
            'rechazo_devuelve_digitalizar' => 'required|boolean',
            'campos_bloqueados_correccion' => 'nullable|array',
            'campos_bloqueados_correccion.*' => 'in:empleado,unidad_funcional,empleado_cubre',
            'comentario_obligatorio_crear' => 'required|boolean',
            'comentario_obligatorio_aprobar' => 'required|boolean',
            'comentario_obligatorio_rechazar' => 'required|boolean',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Reglas de eventos guardadas',
            'data' => $this->service->guardar($request->all()),
        ]);
    }
}
