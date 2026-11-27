<?php

namespace App\Http\Controllers;

use App\Models\ProveedorSalud;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProveedorSaludController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ProveedorSalud::query();

        $busqueda = trim((string) $request->query('q', ''));
        if ($busqueda !== '') {
            $query->where(function ($filtro) use ($busqueda) {
                $filtro->where('codigo_reps', 'like', "%{$busqueda}%")
                    ->orWhere('nombre', 'like', "%{$busqueda}%")
                    ->orWhere('departamento', 'like', "%{$busqueda}%")
                    ->orWhere('municipio', 'like', "%{$busqueda}%");
            });
        }

        foreach (['departamento', 'municipio'] as $campo) {
            $valor = trim((string) $request->query($campo, ''));
            if ($valor !== '') {
                $query->where($campo, $valor);
            }
        }

        $proveedores = $query
            ->orderBy('departamento')
            ->orderBy('municipio')
            ->orderBy('nombre')
            ->orderBy('codigo_reps')
            ->get();

        return response()->json($proveedores);
    }

    public function store(Request $request): JsonResponse
    {
        $datos = $this->validar($request);
        $proveedor = ProveedorSalud::create($datos);

        return response()->json($proveedor, 201);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(ProveedorSalud::findOrFail($id));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $proveedor = ProveedorSalud::findOrFail($id);
        $proveedor->update($this->validar($request, $id));

        return response()->json($proveedor);
    }

    public function destroy(int $id): JsonResponse
    {
        ProveedorSalud::findOrFail($id)->delete();

        return response()->json(['message' => 'Proveedor eliminado']);
    }

    private function validar(Request $request, ?int $id = null): array
    {
        $datos = $request->validate([
            'codigo_reps' => [
                'required',
                'string',
                'max:40',
                Rule::unique('org_proveedores_salud', 'codigo_reps')->ignore($id),
            ],
            'nombre' => ['required', 'string', 'max:255'],
            'departamento' => ['required', 'string', 'max:120'],
            'municipio' => ['required', 'string', 'max:120'],
        ]);

        $datos['codigo_reps'] = trim($datos['codigo_reps']);
        $datos['nombre'] = trim($datos['nombre']);
        $datos['departamento'] = trim($datos['departamento']);
        $datos['municipio'] = trim($datos['municipio']);

        return $datos;
    }
}
