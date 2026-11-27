<?php

namespace App\Http\Controllers\Fabric;

use App\Http\Controllers\Controller;
use App\Models\BiFormParametro;
use App\Models\User;
use App\Services\PermissionCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BiFormParametrosController extends Controller
{
    public function __construct(
        private readonly PermissionCacheService $permisos
    ) {}

    public function show(Request $request, string $formulario): JsonResponse
    {
        if (! $this->esTraslado($formulario)) {
            return response()->json(['success' => false, 'message' => 'Formulario no permitido.'], 404);
        }
        if ($respuesta = $this->negar($request, 'traslado-asistencial-visible', 'bi-form-traslado-guardar', 'bi-form-traslado-confirmar', 'bi-form-traslado-excel', 'bi-form-traslado-pdf', 'bi-form-traslado-consentimiento', 'bi-form-traslado-parametros')) {
            return $respuesta;
        }
        try {
            $row = BiFormParametro::query()
                ->where('formulario_codigo', $formulario)
                ->first();

            return response()->json([
                'success' => true,
                'data' => $this->toItem($formulario, $row),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => true,
                'data' => $this->toItem($formulario, null),
            ]);
        }
    }

    public function upsert(Request $request, string $formulario): JsonResponse
    {
        if (! $this->esTraslado($formulario)) {
            return response()->json(['success' => false, 'message' => 'Formulario no permitido.'], 404);
        }
        if ($respuesta = $this->negar($request, 'bi-form-traslado-parametros')) {
            return $respuesta;
        }

        $payload = $request->validate([
            'campos' => ['required', 'array', 'max:400'],
            'campos.*.key' => ['required', 'string', 'max:120'],
            'campos.*.visible' => ['required', 'boolean'],
            'campos.*.requerido' => ['required', 'boolean'],
            'campos.*.label' => ['required', 'string', 'max:255'],
            'campos.*.opciones' => ['nullable', 'array', 'max:500'],
            'campos.*.opciones.*.codigo' => ['nullable', 'string', 'max:80'],
            'campos.*.opciones.*.descripcion' => ['nullable', 'string', 'max:255'],
            'campos.*.opciones.*.departamento' => ['nullable', 'string', 'max:120'],
            'campos.*.opciones.*.municipio' => ['nullable', 'string', 'max:120'],
        ]);

        $row = BiFormParametro::updateOrCreate(
            ['formulario_codigo' => $formulario],
            [
                'campos' => $payload['campos'],
                'usuario_actualiza_id' => (int) $request->user()->id,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Parámetros guardados correctamente',
            'data' => $this->toItem($formulario, $row),
        ]);
    }

    private function toItem(string $formulario, ?BiFormParametro $row): array
    {
        return [
            'formulario' => $formulario,
            'campos' => $row?->campos ?? [],
            'updatedAt' => optional($row?->updated_at)?->toIso8601String(),
        ];
    }

    private function esTraslado(string $formulario): bool
    {
        return in_array($formulario, ['traslado-primario', 'traslado-secundario'], true);
    }

    private function negar(Request $request, string ...$codigos): ?JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'No tiene permiso para esta acción.',
            ], 403);
        }

        foreach ($codigos as $codigo) {
            if ($this->permisos->hasPermission($user, $codigo)) {
                return null;
            }
        }

        return response()->json([
            'success' => false,
            'message' => 'No tiene permiso para esta acción.',
        ], 403);
    }
}
