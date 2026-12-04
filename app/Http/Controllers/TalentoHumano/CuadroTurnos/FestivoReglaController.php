<?php

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivoRegla;
use App\Services\TalentoHumano\CuadroTurnos\FestivoColombiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reglas parametrizables de festivos + generacion por anio.
 *
 * GET    /turnos/festivos/reglas
 * POST   /turnos/festivos/reglas
 * PUT    /turnos/festivos/reglas/{id}
 * DELETE /turnos/festivos/reglas/{id}
 * GET    /turnos/festivos/reglas/previsualizar?anio=2027
 * POST   /turnos/festivos/generar   { anio }
 */
class FestivoReglaController extends Controller
{
    public function __construct(private FestivoColombiaService $service)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => CtFestivoRegla::query()->orderBy('base')->orderBy('mes')->orderBy('dia')->orderBy('dias_desde_pascua')->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $regla = CtFestivoRegla::create($this->validar($request));

        return response()->json(['success' => true, 'message' => 'Regla creada.', 'data' => $regla], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $regla = CtFestivoRegla::findOrFail($id);
        $regla->update($this->validar($request));

        return response()->json(['success' => true, 'message' => 'Regla actualizada.', 'data' => $regla->fresh()]);
    }

    /**
     * Las reglas no se borran: se desactivan para conservar el historial de por que existe un festivo.
     */
    public function destroy(int $id): JsonResponse
    {
        CtFestivoRegla::findOrFail($id)->update(['activo' => false]);

        return response()->json(['success' => true, 'message' => 'Regla desactivada.']);
    }

    /**
     * Muestra las fechas que resultarian de las reglas activas, sin guardar nada.
     */
    public function previsualizar(Request $request): JsonResponse
    {
        $request->validate(['anio' => 'required|integer|min:1983|max:2100']);
        $anio = (int) $request->anio;

        $fechas = CtFestivoRegla::query()->activas()->vigentesEnAnio($anio)->get()
            ->map(fn (CtFestivoRegla $r) => [
                'regla'  => $r->nombre,
                'fecha'  => optional($this->service->calcularFecha($r, $anio))->toDateString(),
            ])
            ->filter(fn ($f) => $f['fecha'])
            ->sortBy('fecha')
            ->values();

        return response()->json(['success' => true, 'data' => $fechas]);
    }

    public function generar(Request $request): JsonResponse
    {
        $request->validate(['anio' => 'required|integer|min:1983|max:2100']);

        $resultado = $this->service->generarAnio((int) $request->anio);

        return response()->json([
            'success' => true,
            'message' => "Festivos {$resultado['anio']}: {$resultado['creados']} creados, {$resultado['actualizados']} actualizados, {$resultado['omitidos']} omitidos.",
            'data'    => $resultado,
        ]);
    }

    private function validar(Request $request): array
    {
        $data = $request->validate([
            'pais'               => 'sometimes|string|size:2',
            'nombre'             => 'required|string|max:150',
            'base'               => 'required|in:fecha,pascua',
            'mes'                => 'required_if:base,fecha|nullable|integer|between:1,12',
            'dia'                => 'required_if:base,fecha|nullable|integer|between:1,31',
            'dias_desde_pascua'  => 'required_if:base,pascua|nullable|integer|between:-60,100',
            'traslada_lunes'     => 'boolean',
            'vigente_desde_anio' => 'required|integer|min:1983|max:2100',
            'vigente_hasta_anio' => 'nullable|integer|gte:vigente_desde_anio|max:2100',
            'activo'             => 'boolean',
        ]);

        // Los campos que no aplican a la base elegida se limpian.
        if ($data['base'] === 'pascua') {
            $data['mes'] = $data['dia'] = null;
        } else {
            $data['dias_desde_pascua'] = null;
        }

        return $data;
    }
}
