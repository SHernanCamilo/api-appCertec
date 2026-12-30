<?php

namespace App\Http\Controllers\Herramientas;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Models\User;
use App\Services\Herramientas\GestorProyectosCargueService;
use App\Services\Herramientas\GestorProyectosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GestorProyectosController extends Controller
{
    public function __construct(
        private readonly GestorProyectosService $service,
        private readonly GestorProyectosCargueService $cargue,
    ) {
    }

    public function catalogos(CheckPermission $permisos): JsonResponse
    {
        $usuario = $this->usuario();
        $puede = [];
        foreach (['tareas-ver', 'tareas-crear', 'tareas-editar', 'tareas-eliminar', 'config-ver', 'config-crear', 'config-editar', 'config-eliminar'] as $accion) {
            $puede[$accion] = $permisos->autoriza($usuario, ['herr-gp-' . $accion]);
        }

        $incluirCorreo = $puede['tareas-crear'] || $puede['tareas-editar'];

        return $this->ok($this->service->catalogos($usuario, $incluirCorreo) + ['puede' => $puede]);
    }

    public function vistas(): JsonResponse
    {
        return $this->ok($this->service->vistas($this->usuario()));
    }

    public function dashboard(Request $request): JsonResponse
    {
        return $this->ok($this->service->dashboard($this->usuario(), $this->periodo($request, 'semana')));
    }

    public function reportes(Request $request): JsonResponse
    {
        return $this->ok($this->service->reportes($this->usuario(), $this->periodo($request, 'mes')));
    }

    public function proyectos(): JsonResponse
    {
        return $this->ok($this->service->listarProyectos($this->usuario()));
    }

    public function guardarProyecto(Request $request, ?int $id = null): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => 'required|string|max:160',
            'descripcion' => 'nullable|string|max:5000',
            'estado' => ['nullable', Rule::in(GestorProyectosService::ESTADOS_PROYECTO)],
            'id_responsable' => 'nullable|integer',
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        return $this->ok(
            $this->service->guardarProyecto($this->usuario(), $datos, $id),
            $id ? 'Proyecto actualizado' : 'Proyecto creado',
            $id ? 200 : 201
        );
    }

    public function eliminarProyecto(int $id): JsonResponse
    {
        $this->service->eliminarProyecto($this->usuario(), $id);

        return $this->ok(null, 'Proyecto eliminado');
    }

    public function tareas(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'vista' => 'nullable|string|max:20',
            'estado' => ['nullable', Rule::in(GestorProyectosService::ESTADOS_TAREA)],
            'prioridad' => ['nullable', Rule::in(GestorProyectosService::PRIORIDADES)],
            'id_proyecto' => 'nullable|integer',
            'id_responsable' => 'nullable|integer',
            'buscar' => 'nullable|string|max:200',
            'limite' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'abiertas' => 'nullable|boolean',
        ]);

        return $this->ok($this->service->listarTareas($this->usuario(), $filtros));
    }

    public function detalleTarea(int $id): JsonResponse
    {
        return $this->ok($this->service->detalleTarea($this->usuario(), $id));
    }

    public function crearTarea(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglasTarea('required'));

        return $this->ok($this->service->crearTarea($this->usuario(), $datos), 'Tarea creada', 201);
    }

    public function previsualizarCargue(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls|max:10240',
            'hoja' => 'nullable|string|max:80',
        ]);

        return $this->ok($this->cargue->previsualizar($this->usuario(), $request->file('archivo'), $datos['hoja'] ?? null));
    }

    public function cargarPlan(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'archivo' => 'required|file|mimes:xlsx,xls|max:10240',
            'hoja' => 'nullable|string|max:80',
        ]);

        return $this->ok(
            $this->cargue->cargar($this->usuario(), $request->file('archivo'), $datos['hoja'] ?? null),
            'Plan cargado',
            201
        );
    }

    public function actualizarTarea(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate($this->reglasTarea('sometimes|required'));

        return $this->ok($this->service->actualizarTarea($this->usuario(), $id, $datos), 'Tarea actualizada');
    }

    public function eliminarTarea(int $id): JsonResponse
    {
        $this->service->eliminarTarea($this->usuario(), $id);

        return $this->ok(null, 'Tarea eliminada');
    }

    public function comentar(Request $request, int $id): JsonResponse
    {
        $datos = $request->validate(['texto' => 'required|string|max:5000']);

        return $this->ok($this->service->comentar($this->usuario(), $id, $datos['texto']), 'Seguimiento agregado', 201);
    }

    public function crearSeguimiento(Request $request, int $id): JsonResponse
    {
        return $this->ok(
            $this->service->crearSeguimiento($this->usuario(), $id, $request->validate($this->reglasSeguimiento())),
            'Seguimiento agregado',
            201
        );
    }

    public function actualizarSeguimiento(Request $request, int $id): JsonResponse
    {
        return $this->ok(
            $this->service->actualizarSeguimiento($this->usuario(), $id, $request->validate($this->reglasSeguimiento())),
            'Seguimiento actualizado'
        );
    }

    public function eliminarSeguimiento(int $id): JsonResponse
    {
        $this->service->eliminarSeguimiento($this->usuario(), $id);

        return $this->ok(null, 'Seguimiento eliminado');
    }

    public function actividades(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'tipo' => 'nullable|string|max:20',
            'id_usuario' => 'nullable|integer',
            'page' => 'nullable|integer|min:1',
        ]);

        return $this->ok($this->service->listarActividades($this->usuario(), $filtros));
    }

    public function registrarActividad(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(GestorProyectosService::ACTIVIDADES_MANUALES)],
            'titulo' => 'required|string|max:200',
            'detalle' => 'nullable|string|max:5000',
            'id_proyecto' => 'nullable|integer',
        ]);

        return $this->ok($this->service->registrarActividad($this->usuario(), $datos), 'Actividad registrada', 201);
    }

    private function reglasSeguimiento(): array
    {
        return [
            'tipo' => ['required', Rule::in(GestorProyectosService::TIPOS_SEGUIMIENTO)],
            'detalle' => 'required|string|max:5000',
            'proximo_en' => 'nullable|date',
        ];
    }

    private function reglasTarea(string $obligatorio): array
    {
        return [
            'id_proyecto' => $obligatorio . '|integer',
            'titulo' => $obligatorio . '|string|max:200',
            'id_tarea_padre' => 'nullable|integer',
            'descripcion' => 'nullable|string|max:10000',
            'estado' => ['sometimes', 'required', Rule::in(GestorProyectosService::ESTADOS_TAREA)],
            'prioridad' => ['sometimes', 'required', Rule::in(GestorProyectosService::PRIORIDADES)],
            'id_responsables' => 'sometimes|array|max:30',
            'id_responsables.*' => 'integer',
            'fecha_inicio' => 'nullable|date',
            'fecha_vencimiento' => 'nullable|date',
            'estimacion_horas' => 'nullable|numeric|min:0|max:99999',
            'progreso' => 'sometimes|required|integer|min:0|max:100',
        ];
    }

    private function periodo(Request $request, string $porDefecto): string
    {
        $datos = $request->validate(['periodo' => ['nullable', Rule::in(GestorProyectosService::PERIODOS)]]);

        return $datos['periodo'] ?? $porDefecto;
    }

    private function usuario(): User
    {
        return auth('api')->user();
    }

    private function ok(mixed $data, ?string $mensaje = null, int $codigo = 200): JsonResponse
    {
        return response()->json(
            ['success' => true, 'data' => $data] + ($mensaje ? ['message' => $mensaje] : []),
            $codigo
        );
    }
}
