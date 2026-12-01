<?php

declare(strict_types=1);

namespace App\Http\Controllers\TalentoHumano\CuadroTurnos;

use App\Http\Controllers\Controller;
use App\Http\Resources\TalentoHumano\PerfilJornadaResource;
use App\Models\TalentoHumano\CuadroTurnos\PerfilJornada;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * CRUD de perfiles de jornada (catálogo informativo).
 *
 * Los perfiles son globales (id_empresa null) o propios de una empresa.
 * Los globales son los perfiles base de Colombia (Asistencial, Administrativo…).
 * Cada empresa puede agregar los suyos propios sin tocar los globales.
 */
final class PerfilJornadaController extends Controller
{
    /**
     * GET /turnos/perfiles-jornada
     * Lista todos los perfiles activos accesibles para la empresa indicada.
     * Incluye los globales (id_empresa null) y los propios de esa empresa.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $idEmpresa = $request->filled('id_empresa')
            ? (int) $request->id_empresa
            : null;

        $perfiles = PerfilJornada::query()
            ->activos()
            ->when(
                $idEmpresa !== null,
                fn ($q) => $q->paraEmpresa($idEmpresa),
                fn ($q) => $q->whereNull('id_empresa'),  // sin empresa: solo globales
            )
            ->orderBy('id_empresa')   // globales primero
            ->orderBy('nombre')
            ->get();

        return PerfilJornadaResource::collection($perfiles);
    }

    /**
     * GET /turnos/perfiles-jornada/{id}
     * Devuelve un perfil con sus defaults.
     */
    public function show(PerfilJornada $perfilJornada): PerfilJornadaResource
    {
        return new PerfilJornadaResource($perfilJornada);
    }

    /**
     * POST /turnos/perfiles-jornada
     * Crea un perfil personalizado para una empresa.
     * No permite crear perfiles globales desde la API (solo vía seeder/migración).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_empresa'                        => 'required|integer|exists:ent_empresas,id',
            'codigo'                            => ['required','string','max:30', Rule::unique('humtal_perfiles_jornada','codigo')],
            'nombre'                            => 'required|string|max:100',
            'descripcion'                       => 'nullable|string|max:500',
            'icono'                             => 'nullable|string|max:50',
            'horas_max_dia_defecto'             => 'required|numeric|min:1|max:24',
            'horas_max_semana_defecto'          => 'required|numeric|min:1|max:168',
            'horas_extra_max_dia_defecto'       => 'required|numeric|min:0|max:12',
            'horas_extra_max_semana_defecto'    => 'required|numeric|min:0|max:60',
            'descanso_min_entre_turnos_defecto' => 'required|numeric|min:0|max:24',
            'dias_descanso_min_semana_defecto'  => 'required|integer|min:0|max:6',
        ]);

        $perfil = PerfilJornada::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Perfil de jornada creado.',
            'data'    => new PerfilJornadaResource($perfil),
        ], 201);
    }

    /**
     * PUT /turnos/perfiles-jornada/{id}
     * Actualiza un perfil. Los perfiles globales (id_empresa null) no se pueden
     * modificar desde la API para proteger los valores de referencia.
     */
    public function update(Request $request, PerfilJornada $perfilJornada): JsonResponse
    {
        if ($perfilJornada->id_empresa === null) {
            return response()->json([
                'success' => false,
                'message' => 'Los perfiles globales de referencia no se pueden modificar. Crea uno propio para tu empresa.',
            ], 403);
        }

        $data = $request->validate([
            'nombre'                            => 'sometimes|string|max:100',
            'descripcion'                       => 'nullable|string|max:500',
            'icono'                             => 'nullable|string|max:50',
            'horas_max_dia_defecto'             => 'sometimes|numeric|min:1|max:24',
            'horas_max_semana_defecto'          => 'sometimes|numeric|min:1|max:168',
            'horas_extra_max_dia_defecto'       => 'sometimes|numeric|min:0|max:12',
            'horas_extra_max_semana_defecto'    => 'sometimes|numeric|min:0|max:60',
            'descanso_min_entre_turnos_defecto' => 'sometimes|numeric|min:0|max:24',
            'dias_descanso_min_semana_defecto'  => 'sometimes|integer|min:0|max:6',
            'activo'                            => 'sometimes|boolean',
        ]);

        $perfilJornada->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Perfil actualizado.',
            'data'    => new PerfilJornadaResource($perfilJornada),
        ]);
    }

    /**
     * DELETE /turnos/perfiles-jornada/{id}
     * Desactiva (soft-delete lógico) un perfil de empresa.
     * No borra físicamente para no romper referencias en config_cargo.
     */
    public function destroy(PerfilJornada $perfilJornada): JsonResponse
    {
        if ($perfilJornada->id_empresa === null) {
            return response()->json([
                'success' => false,
                'message' => 'Los perfiles globales no se pueden eliminar.',
            ], 403);
        }

        $perfilJornada->update(['activo' => false]);

        return response()->json([
            'success' => true,
            'message' => 'Perfil desactivado.',
        ]);
    }
}
