<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Models\TalentoHumano\CuadroTurnos\CtParametro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CtParametroController extends Controller
{
    /** GET /api/turnos/parametros-cuadro */
    public function index(Request $request): JsonResponse
    {
        $query = CtParametro::query()->orderBy('grupo')->orderBy('nombre');

        if ($request->filled('grupo')) {
            $query->where('grupo', $request->grupo);
        }

        return response()->json([
            'success' => true,
            'data'    => $query->get(),
        ]);
    }

    /** PUT /api/turnos/parametros-cuadro/{clave} */
    public function update(Request $request, string $clave): JsonResponse
    {
        $parametro = CtParametro::where('clave', $clave)->firstOrFail();

        $data = $request->validate([
            'activo' => 'required|boolean',
            'valor'  => 'nullable|string|max:500',
        ]);

        $parametro->update([
            'activo'        => $data['activo'],
            'valor'         => $data['valor'] ?? $parametro->valor,
            'modificado_por' => auth()->id(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Parámetro actualizado.',
            'data'    => $parametro->fresh(),
        ]);
    }
}
