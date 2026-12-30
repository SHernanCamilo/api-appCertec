<?php

namespace App\Services\Herramientas;

use App\Http\Middleware\CheckPermission;
use App\Models\Empresa;
use App\Models\Herramientas\HerrGpActividad;
use App\Models\Herramientas\HerrGpProyecto;
use App\Models\Herramientas\HerrGpSeguimiento;
use App\Models\Herramientas\HerrGpTarea;
use App\Models\User;
use App\Models\UsuarioContexto;
use App\Services\SecuenciaNumericaService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GestorProyectosService
{
    public const ESTADOS_TAREA = ['pendiente', 'en_progreso', 'en_revision', 'bloqueada', 'hecha'];
    public const PRIORIDADES = ['baja', 'media', 'alta', 'critica'];
    public const ESTADOS_PROYECTO = ['activo', 'pausado', 'cerrado'];
    public const PERIODOS = ['semana', 'mes', 'trimestre', 'anio'];

    /** Actividades que registra una persona; las demás las genera el sistema. */
    public const ACTIVIDADES_MANUALES = ['nota', 'reunion', 'llamada', 'correo'];
    public const TIPOS_SEGUIMIENTO = ['avance', 'reunion', 'decision', 'bloqueo'];

    /** Horas en las que el autor puede corregir o borrar su seguimiento. */
    private const HORAS_CORRECCION = 24;

    private const TAREAS_POR_PAGINA = 50;
    private const TAREAS_POR_PAGINA_MAX = 100;

    /** @var array<string, bool> */
    private array $permisoCache = [];

    private const ETIQUETA_SEGUIMIENTO = [
        'avance' => 'Avance',
        'reunion' => 'Reunión',
        'decision' => 'Decisión',
        'bloqueo' => 'Bloqueo',
    ];

    private const ETIQUETA_ESTADO = [
        'pendiente' => 'Pendiente',
        'en_progreso' => 'En progreso',
        'en_revision' => 'En revisión',
        'bloqueada' => 'Bloqueada',
        'hecha' => 'Hecha',
    ];

    public function __construct(
        private readonly SecuenciaNumericaService $secuencias,
        private readonly CheckPermission $permisos,
    ) {
    }

    /** @return list<int> */
    public function idsProyectosVisibles(User $user): array
    {
        return $this->consultaProyectos($this->empresaId($user), $user)->pluck('id')->all();
    }

    public function empresaId(User $user): int
    {
        // El contexto guardado puede apuntar a una empresa que ya no existe
        // o a una de la que el usuario ya no forma parte.
        $empresa = UsuarioContexto::obtenerContexto($user)?->empresa;
        if ($empresa) {
            if ($this->puedeOperarEmpresa($user, (int) $empresa->id)) {
                return (int) $empresa->id;
            }

            throw ValidationException::withMessages([
                'empresa' => 'No tienes acceso a la empresa activa.',
            ]);
        }

        $primera = $user->empresas()->first();
        if (! $primera && $user->veTodasLasEmpresas()) {
            $primera = Empresa::query()->where('estado', 1)->orderBy('id')->first();
        }
        if (! $primera) {
            throw ValidationException::withMessages([
                'empresa' => 'No hay una empresa activa para este usuario.',
            ]);
        }

        return (int) $primera->id;
    }

    public function catalogos(User $user, bool $incluirCorreo = false): array
    {
        $empresaId = $this->empresaId($user);
        $camposUsuario = $incluirCorreo ? ['id', 'name', 'email', 'cargo'] : ['id', 'name', 'cargo'];

        return [
            'id_usuario' => $user->id,
            'estados_tarea' => self::ESTADOS_TAREA,
            'prioridades' => self::PRIORIDADES,
            'estados_proyecto' => self::ESTADOS_PROYECTO,
            'proyectos' => $this->consultaProyectos($empresaId, $user)
                ->orderBy('nombre')
                ->get(['id', 'codigo', 'nombre', 'estado', 'color']),
            'ver_todo' => $this->veTodo($user),
            'usuarios' => $this->usuariosEmpresa($empresaId)
                ->orderBy('name')
                ->get($camposUsuario),
            'vistas' => $this->contarVistas($user, $empresaId),
        ];
    }

    public function vistas(User $user): array
    {
        return $this->contarVistas($user, $this->empresaId($user));
    }

    // ── Inicio ──────────────────────────────────────────────────────────────

    public function dashboard(User $user, string $periodo = 'semana'): array
    {
        $empresaId = $this->empresaId($user);
        $cubos = $this->cubos($periodo);
        $tareas = $this->tareasParaMetricas($user, $empresaId, $cubos['inicio_previo']);

        $actual = $this->metricas($tareas, $cubos['inicio'], $cubos['fin']);
        $previo = $this->metricas($tareas, $cubos['inicio_previo'], $cubos['fin_previo']);
        $serie = $this->serie($tareas, $cubos['items']);

        $cola = $this->consultaTareas($empresaId, $user)
            ->whereNull('id_tarea_padre')
            ->where('estado', '!=', 'hecha')
            ->orderByRaw("FIELD(prioridad, 'critica', 'alta', 'media', 'baja')")
            ->orderByRaw('fecha_vencimiento IS NULL, fecha_vencimiento')
            ->get()
            ->map(fn (HerrGpTarea $tarea) => $this->mapTarea($tarea, $user, false));

        // Incluye subtareas: la agenda del día muestra el trabajo abierto, no solo las tareas raíz.
        $agenda = $this->consultaTareas($empresaId, $user)
            ->where('estado', '!=', 'hecha')
            ->where(function (Builder $query) {
                $query->whereNotNull('fecha_inicio')->orWhereNotNull('fecha_vencimiento');
            })
            ->orderByRaw('fecha_vencimiento IS NULL, fecha_vencimiento')
            ->orderBy('titulo')
            ->get()
            ->map(fn (HerrGpTarea $tarea) => $this->mapTarea($tarea, $user, false));

        return [
            'periodo' => $periodo,
            'kpis' => [
                'completadas' => $actual['completadas'],
                'completadas_variacion' => $this->variacion($actual['completadas'], $previo['completadas']),
                'completadas_diferencia' => $actual['completadas'] - $previo['completadas'],
                'abiertas' => $actual['abiertas'],
                'abiertas_diferencia' => $actual['abiertas'] - $previo['abiertas'],
                'en_progreso' => $this->consultaTareas($empresaId, $user)->where('estado', 'en_progreso')->count(),
                'vencidas' => $actual['vencidas'],
                'vencidas_diferencia' => $actual['vencidas'] - $previo['vencidas'],
                'a_tiempo' => $actual['a_tiempo'],
                'a_tiempo_diferencia' => $actual['a_tiempo'] !== null && $previo['a_tiempo'] !== null
                    ? $actual['a_tiempo'] - $previo['a_tiempo']
                    : null,
            ],
            'serie' => $serie,
            'carga' => $this->cargaPorProyecto($user, $empresaId, $tareas, $cubos['items']),
            'cola' => $cola,
            'agenda' => $agenda,
            'seguimientos' => $this->seguimientosPendientes($user, $empresaId),
        ];
    }

    // ── Proyectos ───────────────────────────────────────────────────────────

    public function listarProyectos(User $user): array
    {
        return $this->consultaProyectos($this->empresaId($user), $user)
            ->orderBy('nombre')
            ->get()
            ->map(fn (HerrGpProyecto $proyecto) => $this->mapProyecto($proyecto, $user))
            ->all();
    }

    public function guardarProyecto(User $user, array $datos, ?int $id = null): array
    {
        $empresaId = $this->empresaId($user);
        $this->validarUsuario($empresaId, $datos['id_responsable'] ?? null, 'id_responsable');

        $proyecto = DB::transaction(function () use ($user, $datos, $id, $empresaId) {
            if ($id) {
                $proyecto = $this->consultaProyectos($empresaId, $user)->findOrFail($id);
                $this->exigirGestionProyecto($user, $proyecto, 'editar');
            } else {
                $this->exigirCrearProyecto($user);
                $proyecto = new HerrGpProyecto([
                    'id_empresa' => $empresaId,
                    'id_creador' => $user->id,
                    'codigo' => $this->siguienteCodigo($empresaId, 'HERR-GP-CONFIG', 'herr_gp_proyectos'),
                ]);
            }

            $proyecto->fill([
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'] ?? null,
                'estado' => $datos['estado'] ?? 'activo',
                'id_responsable' => $datos['id_responsable'] ?? null,
                'fecha_inicio' => $datos['fecha_inicio'] ?? null,
                'fecha_fin' => $datos['fecha_fin'] ?? null,
                'color' => $datos['color'] ?? '#3b82f6',
            ])->save();

            if (! $id) {
                $this->registrar($empresaId, $user->id, 'proyecto', 'Proyecto creado', $proyecto->nombre, null, $proyecto->id);
            }

            return $proyecto;
        });

        return $this->mapProyecto($this->consultaProyectos($empresaId, $user)->findOrFail($proyecto->id), $user);
    }

    public function eliminarProyecto(User $user, int $id): void
    {
        $proyecto = $this->consultaProyectos($this->empresaId($user), $user)->findOrFail($id);
        $this->exigirGestionProyecto($user, $proyecto, 'eliminar');

        if ($proyecto->tareas()->exists()) {
            throw ValidationException::withMessages([
                'proyecto' => 'No se puede eliminar un proyecto que tiene tareas.',
            ]);
        }

        $proyecto->delete();
    }

    // ── Tareas ──────────────────────────────────────────────────────────────

    public function listarTareas(User $user, array $filtros): array
    {
        $query = $this->consultaTareas($this->empresaId($user), $user);

        if (! empty($filtros['vista'])) {
            $this->aplicarVista($query, $user, (string) $filtros['vista']);
        }
        if (! empty($filtros['abiertas'])) {
            $query->where('estado', '!=', 'hecha');
        }
        foreach (['estado', 'prioridad', 'id_proyecto'] as $campo) {
            if (! empty($filtros[$campo])) {
                $query->where($campo, $filtros[$campo]);
            }
        }
        if (! empty($filtros['id_responsable'])) {
            $this->deResponsable($query, (int) $filtros['id_responsable']);
        }
        if (! empty($filtros['buscar'])) {
            $buscar = '%' . addcslashes(trim((string) $filtros['buscar']), '\\%_') . '%';
            $query->where(function (Builder $q) use ($buscar) {
                $q->where('titulo', 'like', $buscar)
                    ->orWhere('codigo', 'like', $buscar)
                    ->orWhere('descripcion', 'like', $buscar);
            });
        }

        $porPagina = min(
            self::TAREAS_POR_PAGINA_MAX,
            max(1, (int) ($filtros['limite'] ?? self::TAREAS_POR_PAGINA))
        );
        $pagina = $query
            ->orderByRaw("FIELD(estado, 'bloqueada', 'en_progreso', 'en_revision', 'pendiente', 'hecha')")
            ->orderByRaw('fecha_vencimiento IS NULL, fecha_vencimiento')
            ->orderByDesc('id')
            ->paginate($porPagina, ['*'], 'page', (int) ($filtros['page'] ?? 1));

        return [
            'items' => collect($pagina->items())->map(fn (HerrGpTarea $tarea) => $this->mapTarea($tarea, $user, false)),
            'total' => $pagina->total(),
            'pagina' => $pagina->currentPage(),
            'ultima' => $pagina->lastPage(),
        ];
    }

    public function detalleTarea(User $user, int $id): array
    {
        $empresaId = $this->empresaId($user);
        $tarea = $this->consultaTareas($empresaId, $user)->findOrFail($id);

        return [
            'tarea' => $this->mapTarea($tarea, $user),
            'subtareas' => $this->consultaTareas($empresaId, $user)
                ->where('id_tarea_padre', $id)
                ->orderBy('id')
                ->get()
                ->map(fn (HerrGpTarea $subtarea) => $this->mapTarea($subtarea, $user)),
            'actividades' => $this->consultaActividades($empresaId)
                ->where('id_tarea', $id)
                ->where('tipo', '!=', 'comentario')
                ->limit(100)
                ->get()
                ->map(fn (HerrGpActividad $actividad) => $this->mapActividad($actividad)),
            'seguimientos' => HerrGpSeguimiento::query()
                ->where('id_empresa', $empresaId)
                ->where('id_tarea', $id)
                ->with('usuario:id,name,cargo')
                ->orderByDesc('id')
                ->get()
                ->map(fn (HerrGpSeguimiento $s) => $this->mapSeguimiento($s, $user)),
        ];
    }

    public function crearSeguimiento(User $user, int $idTarea, array $datos): array
    {
        $empresaId = $this->empresaId($user);
        $tarea = $this->consultaTareas($empresaId, $user)->findOrFail($idTarea);

        $id = DB::transaction(function () use ($user, $tarea, $datos, $empresaId) {
            $actividad = $this->registrar(
                $empresaId,
                $user->id,
                'comentario',
                'Seguimiento · ' . self::ETIQUETA_SEGUIMIENTO[$datos['tipo']],
                $datos['detalle'],
                $tarea->id,
                $tarea->id_proyecto
            );

            return HerrGpSeguimiento::query()->create([
                'id_empresa' => $empresaId,
                'id_tarea' => $tarea->id,
                'id_usuario' => $user->id,
                'tipo' => $datos['tipo'],
                'detalle' => $datos['detalle'],
                'proximo_en' => $datos['proximo_en'] ?? null,
                'id_actividad' => $actividad->id,
            ])->id;
        });

        return $this->mapSeguimiento(
            HerrGpSeguimiento::query()->with('usuario:id,name,cargo')->findOrFail($id),
            $user
        );
    }

    public function actualizarSeguimiento(User $user, int $id, array $datos): array
    {
        $empresaId = $this->empresaId($user);
        $seguimiento = $this->seguimientoPropio($user, $empresaId, $id);
        $seguimiento->fill([
            'tipo' => $datos['tipo'],
            'detalle' => $datos['detalle'],
            'proximo_en' => $datos['proximo_en'] ?? null,
        ])->save();

        if ($seguimiento->id_actividad) {
            HerrGpActividad::query()->whereKey($seguimiento->id_actividad)->update([
                'titulo' => 'Seguimiento · ' . self::ETIQUETA_SEGUIMIENTO[$seguimiento->tipo],
                'detalle' => $seguimiento->detalle,
            ]);
        }

        return $this->mapSeguimiento($seguimiento->load('usuario:id,name,cargo'), $user);
    }

    public function eliminarSeguimiento(User $user, int $id): void
    {
        $empresaId = $this->empresaId($user);
        DB::transaction(function () use ($user, $empresaId, $id) {
            $seguimiento = $this->seguimientoPropio($user, $empresaId, $id);
            if ($seguimiento->id_actividad) {
                HerrGpActividad::query()->whereKey($seguimiento->id_actividad)->delete();
            }
            $seguimiento->delete();
        });
    }

    public function crearTarea(User $user, array $datos): array
    {
        $empresaId = $this->empresaId($user);

        $id = DB::transaction(function () use ($user, $datos, $empresaId) {
            $tarea = new HerrGpTarea([
                'id_empresa' => $empresaId,
                'id_creador' => $user->id,
                'codigo' => $this->siguienteCodigo($empresaId, 'HERR-GP-TAREAS', 'herr_gp_tareas'),
                'estado' => 'pendiente',
                'prioridad' => 'media',
                'progreso' => 0,
            ]);
            $this->aplicarDatos($tarea, $datos, $empresaId, $user);
            $tarea->save();
            $this->guardarResponsables($tarea, $datos, $empresaId);
            $this->sincronizarAvancePadre($tarea->id_tarea_padre);

            $this->registrar($empresaId, $user->id, 'tarea', 'Tarea creada', $tarea->titulo, $tarea->id, $tarea->id_proyecto);

            return $tarea->id;
        });

        return $this->mapTarea($this->consultaTareas($empresaId, $user)->findOrFail($id), $user);
    }

    /** Actualiza solo los campos recibidos y deja constancia de los cambios relevantes. */
    public function actualizarTarea(User $user, int $id, array $datos): array
    {
        $empresaId = $this->empresaId($user);

        DB::transaction(function () use ($user, $id, $datos, $empresaId) {
            $tarea = HerrGpTarea::query()->where('id_empresa', $empresaId)->lockForUpdate()->findOrFail($id);
            $this->exigirTareaVisible($user, $tarea);
            $this->exigirGestionTarea($user, $tarea, 'editar');
            $antes = $tarea->replicate();
            $padreAnterior = $tarea->id_tarea_padre;
            // Con subtareas, el avance lo calcula el promedio de ellas.
            if ($tarea->subtareas()->exists()) {
                unset($datos['progreso']);
            }
            $this->aplicarDatos($tarea, $datos, $empresaId, $user);

            $cambios = $this->describirCambios($antes, $tarea);
            $cambiaProyecto = $tarea->isDirty('id_proyecto');
            $tarea->save();

            $cambioResponsables = $this->guardarResponsables($tarea, $datos, $empresaId);
            if ($cambioResponsables) {
                $cambios[] = $cambioResponsables;
            }
            if ($cambiaProyecto) {
                $tarea->subtareas()->update(['id_proyecto' => $tarea->id_proyecto]);
            }
            $this->sincronizarAvance($tarea);
            $this->sincronizarAvancePadre($padreAnterior);
            if ($tarea->id_tarea_padre !== $padreAnterior) {
                $this->sincronizarAvancePadre($tarea->id_tarea_padre);
            }
            foreach ($cambios as [$titulo, $detalle]) {
                $this->registrar($empresaId, $user->id, 'tarea', $titulo, $detalle, $tarea->id, $tarea->id_proyecto);
            }
        });

        return $this->mapTarea($this->consultaTareas($empresaId, $user)->findOrFail($id), $user);
    }

    public function eliminarTarea(User $user, int $id): void
    {
        $empresaId = $this->empresaId($user);

        DB::transaction(function () use ($user, $id, $empresaId) {
            $tarea = HerrGpTarea::query()->where('id_empresa', $empresaId)->findOrFail($id);
            $this->exigirTareaVisible($user, $tarea);
            $this->exigirGestionTarea($user, $tarea, 'eliminar');
            $padreId = $tarea->id_tarea_padre;
            $this->registrar(
                $empresaId,
                $user->id,
                'tarea',
                'Tarea eliminada',
                $tarea->codigo . ' · ' . $tarea->titulo,
                null,
                $tarea->id_proyecto
            );
            $tarea->subtareas()->delete();
            $tarea->delete();
            $this->sincronizarAvancePadre($padreId);
        });
    }

    // ── Actividad ───────────────────────────────────────────────────────────

    /** Un comentario es un seguimiento de avance, para no mantener dos formas de documentar. */
    public function comentar(User $user, int $idTarea, string $texto): array
    {
        return $this->crearSeguimiento($user, $idTarea, ['tipo' => 'avance', 'detalle' => $texto]);
    }

    public function registrarActividad(User $user, array $datos): array
    {
        $empresaId = $this->empresaId($user);
        $idProyecto = $datos['id_proyecto'] ?? null;
        if ($idProyecto) {
            $this->consultaProyectos($empresaId, $user)->findOrFail($idProyecto);
        }

        $actividad = $this->registrar(
            $empresaId,
            $user->id,
            $datos['tipo'],
            $datos['titulo'],
            $datos['detalle'] ?? null,
            null,
            $idProyecto
        );

        return $this->mapActividad($this->consultaActividades($empresaId)->findOrFail($actividad->id));
    }

    public function listarActividades(User $user, array $filtros): array
    {
        $empresaId = $this->empresaId($user);
        $query = $this->consultaActividades($empresaId);
        $this->restringirActividades($query, $user, $empresaId);

        if (! empty($filtros['tipo'])) {
            $query->whereIn('tipo', $filtros['tipo'] === 'tarea' ? ['tarea', 'proyecto'] : [$filtros['tipo']]);
        }
        if (! empty($filtros['id_usuario'])) {
            $query->where('id_usuario', (int) $filtros['id_usuario']);
        }

        $pagina = $query->paginate(40);

        return [
            'items' => collect($pagina->items())->map(fn (HerrGpActividad $a) => $this->mapActividad($a)),
            'total' => $pagina->total(),
            'pagina' => $pagina->currentPage(),
            'ultima' => $pagina->lastPage(),
        ];
    }

    // ── Analítica ───────────────────────────────────────────────────────────

    public function reportes(User $user, string $periodo = 'mes'): array
    {
        $empresaId = $this->empresaId($user);
        $cubos = $this->cubos($periodo);
        $tareas = $this->tareasParaMetricas($user, $empresaId, $cubos['inicio_previo']);
        $actual = $this->metricas($tareas, $cubos['inicio'], $cubos['fin']);
        $previo = $this->metricas($tareas, $cubos['inicio_previo'], $cubos['fin_previo']);

        $resumen = [];
        foreach (['creadas', 'completadas', 'abiertas', 'vencidas'] as $clave) {
            $resumen[$clave] = [
                'valor' => $actual[$clave],
                'variacion' => $this->variacion($actual[$clave], $previo[$clave]),
            ];
        }

        $base = $this->tareasVisibles($user, $empresaId);

        // Una tarea compartida cuenta completa para cada uno de sus responsables.
        $porAsignado = DB::table('herr_gp_tareas as t')
            ->leftJoin('herr_gp_tarea_responsables as r', 'r.id_tarea', '=', 't.id')
            ->leftJoin('users as u', 'u.id', '=', 'r.id_usuario')
            ->where('t.id_empresa', $empresaId)
            ->when(! $this->veTodo($user), function ($q) use ($user) {
                $q->where(function ($propia) use ($user) {
                    $propia->where('t.id_creador', $user->id)
                        ->orWhereExists(function ($existe) use ($user) {
                            $existe->selectRaw('1')
                                ->from('herr_gp_tarea_responsables as rp')
                                ->whereColumn('rp.id_tarea', 't.id')
                                ->where('rp.id_usuario', $user->id);
                        });
                });
            })
            ->groupBy('u.id', 'u.name')
            ->selectRaw("u.id as id_asignado, COALESCE(u.name, 'Sin asignar') as nombre, COUNT(*) as total,
                SUM(t.estado = 'hecha') as hechas,
                SUM(t.estado != 'hecha' AND t.fecha_vencimiento < ?) as vencidas,
                SUM(CASE WHEN t.estado != 'hecha' THEN COALESCE(t.estimacion_horas, 0) ELSE 0 END) as horas_abiertas", [Carbon::today()->toDateString()])
            ->orderByDesc('total')
            ->get()
            ->map(fn ($fila) => [
                'id_asignado' => $fila->id_asignado ? (int) $fila->id_asignado : null,
                'nombre' => $fila->nombre,
                'total' => (int) $fila->total,
                'hechas' => (int) $fila->hechas,
                'vencidas' => (int) $fila->vencidas,
                'horas_abiertas' => (float) $fila->horas_abiertas,
            ]);

        return [
            'periodo' => $periodo,
            'resumen' => $resumen,
            'serie' => $this->serie($tareas, $cubos['items']),
            'por_estado' => (clone $base)->selectRaw('estado, COUNT(*) as total')->groupBy('estado')->pluck('total', 'estado'),
            'por_prioridad' => (clone $base)->where('estado', '!=', 'hecha')
                ->selectRaw('prioridad, COUNT(*) as total')->groupBy('prioridad')->pluck('total', 'prioridad'),
            'por_proyecto' => $this->listarProyectos($user),
            'por_asignado' => $porAsignado,
        ];
    }

    // ── Métricas ────────────────────────────────────────────────────────────

    /**
     * Divide el periodo móvil que termina hoy en tramos, e indica el periodo
     * anterior de igual duración para comparar.
     */
    private function cubos(string $periodo): array
    {
        $hoy = Carbon::today();
        $dias = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
        $items = [];

        if ($periodo === 'anio') {
            $inicio = $hoy->copy()->startOfMonth()->subMonthsNoOverflow(11);
            for ($i = 0; $i < 12; $i++) {
                $desde = $inicio->copy()->addMonthsNoOverflow($i);
                $items[] = [
                    'desde' => $desde->timestamp,
                    'hasta' => $desde->copy()->endOfMonth()->min($hoy->copy()->endOfDay())->timestamp,
                    'etiqueta' => $dias[$desde->month - 1],
                ];
            }
            $inicioPrevio = $inicio->copy()->subMonthsNoOverflow(12);
        } else {
            [$cantidad, $paso] = ['semana' => [7, 1], 'mes' => [30, 1], 'trimestre' => [13, 7]][$periodo] ?? [7, 1];
            $inicio = $hoy->copy()->subDays($cantidad * $paso - 1);
            for ($i = 0; $i < $cantidad; $i++) {
                $desde = $inicio->copy()->addDays($i * $paso);
                $items[] = [
                    'desde' => $desde->timestamp,
                    'hasta' => $desde->copy()->addDays($paso - 1)->endOfDay()->timestamp,
                    'etiqueta' => $desde->day . ' ' . $dias[$desde->month - 1],
                ];
            }
            $inicioPrevio = $inicio->copy()->subDays($cantidad * $paso);
        }

        return [
            'items' => $items,
            'inicio' => $inicio->timestamp,
            'fin' => $hoy->copy()->endOfDay()->timestamp,
            'inicio_previo' => $inicioPrevio->timestamp,
            'fin_previo' => $inicio->timestamp - 1,
        ];
    }

    /** Tareas que siguen abiertas o se completaron desde la fecha dada, con fechas en timestamp. */
    private function tareasParaMetricas(User $user, int $empresaId, int $desde): Collection
    {
        return $this->tareasVisibles($user, $empresaId)
            ->where(fn (Builder $q) => $q->whereNull('completada_en')
                ->orWhere('completada_en', '>=', Carbon::createFromTimestamp($desde, config('app.timezone'))))
            ->get(['id', 'id_proyecto', 'created_at', 'completada_en', 'fecha_vencimiento'])
            ->map(fn (HerrGpTarea $t) => (object) [
                'proyecto' => $t->id_proyecto,
                'creada' => $t->created_at?->timestamp ?? 0,
                'completada' => $t->completada_en?->timestamp,
                // La tarea está en plazo hasta el final del día en que vence.
                'limite' => $t->fecha_vencimiento?->copy()->endOfDay()->timestamp,
            ]);
    }

    private function metricas(Collection $tareas, int $desde, int $hasta): array
    {
        $completadas = $tareas->filter(fn ($t) => $t->completada !== null && $t->completada >= $desde && $t->completada <= $hasta);
        $abiertas = $this->abiertasAl($tareas, $hasta);
        $conFecha = $completadas->filter(fn ($t) => $t->limite !== null);

        return [
            'creadas' => $tareas->filter(fn ($t) => $t->creada >= $desde && $t->creada <= $hasta)->count(),
            'completadas' => $completadas->count(),
            'abiertas' => $abiertas->count(),
            'vencidas' => $abiertas->filter(fn ($t) => $t->limite !== null && $t->limite < $hasta)->count(),
            'a_tiempo' => $conFecha->isEmpty()
                ? null
                : (int) round($conFecha->filter(fn ($t) => $t->completada <= $t->limite)->count() / $conFecha->count() * 100),
        ];
    }

    private function abiertasAl(Collection $tareas, int $momento): Collection
    {
        return $tareas->filter(fn ($t) => $t->creada <= $momento && ($t->completada === null || $t->completada > $momento));
    }

    private function serie(Collection $tareas, array $cubos): array
    {
        return array_map(
            fn (array $cubo) => ['etiqueta' => $cubo['etiqueta']] + $this->metricas($tareas, $cubo['desde'], $cubo['hasta']),
            $cubos
        );
    }

    /** Tareas abiertas por proyecto en hasta seis momentos del periodo. */
    private function cargaPorProyecto(User $user, int $empresaId, Collection $tareas, array $cubos): array
    {
        $paso = max(1, (int) ceil(count($cubos) / 6));
        $momentos = array_values(array_filter(
            $cubos,
            fn (int $i) => (count($cubos) - 1 - $i) % $paso === 0,
            ARRAY_FILTER_USE_KEY
        ));

        $abiertasHoy = $this->abiertasAl($tareas, end($cubos)['hasta'])->countBy('proyecto')->sortDesc();
        $principales = $abiertasHoy->keys()->take(4);
        $proyectos = $this->consultaProyectos($empresaId, $user)
            ->whereIn('id', $principales)
            ->get(['id', 'nombre', 'color'])
            ->sortBy(fn (HerrGpProyecto $p) => $principales->search($p->id))
            ->map(fn (HerrGpProyecto $p) => ['id' => $p->id, 'nombre' => $p->nombre, 'color' => $p->color])
            ->values();
        if ($abiertasHoy->count() > $principales->count()) {
            $proyectos->push(['id' => 0, 'nombre' => 'Otros', 'color' => '#64748b']);
        }

        return [
            'proyectos' => $proyectos,
            'barras' => array_map(function (array $cubo) use ($tareas, $proyectos, $principales) {
                $conteo = $this->abiertasAl($tareas, $cubo['hasta'])
                    ->countBy(fn ($t) => $principales->contains($t->proyecto) ? $t->proyecto : 0);

                return [
                    'etiqueta' => $cubo['etiqueta'],
                    'valores' => $proyectos->map(fn (array $p) => $conteo->get($p['id'], 0)),
                ];
            }, $momentos),
        ];
    }

    private function variacion(int $actual, int $previo): ?float
    {
        return $previo > 0 ? round(($actual - $previo) / $previo * 100, 1) : null;
    }

    // ── Apoyo ───────────────────────────────────────────────────────────────

    private function aplicarDatos(HerrGpTarea $tarea, array $datos, int $empresaId, User $user): void
    {
        $tarea->fill(array_intersect_key($datos, array_flip([
            'id_proyecto', 'id_tarea_padre', 'titulo', 'descripcion', 'estado', 'prioridad',
            'fecha_inicio', 'fecha_vencimiento', 'estimacion_horas', 'progreso',
        ])));

        if ($tarea->id_tarea_padre) {
            $padre = $this->consultaTareas($empresaId, $user)->find($tarea->id_tarea_padre);
            $valido = $padre
                && $padre->id !== $tarea->id
                && ! $padre->id_tarea_padre
                && ! ($tarea->exists && $tarea->subtareas()->exists());
            if (! $valido) {
                throw ValidationException::withMessages(['id_tarea_padre' => 'La tarea principal no es válida.']);
            }
            $tarea->id_proyecto = $padre->id_proyecto;
        }

        if ($tarea->isDirty('id_proyecto')
            && ! $this->consultaProyectos($empresaId, $user)->whereKey($tarea->id_proyecto)->exists()) {
            throw ValidationException::withMessages(['id_proyecto' => 'El proyecto no está disponible.']);
        }
        if ($tarea->fecha_inicio && $tarea->fecha_vencimiento && $tarea->fecha_vencimiento->lt($tarea->fecha_inicio)) {
            throw ValidationException::withMessages(['fecha_vencimiento' => 'El vencimiento no puede ser anterior al inicio.']);
        }

        if ($tarea->estado === 'hecha') {
            $tarea->progreso = 100;
            $tarea->completada_en ??= now();
        } else {
            // Al reabrir una tarea terminada, el 100 % deja de ser cierto.
            if ($tarea->getOriginal('estado') === 'hecha' && ! array_key_exists('progreso', $datos)) {
                $tarea->progreso = 0;
            }
            $tarea->completada_en = null;
        }
    }

    /** El avance de una tarea con subtareas es el promedio de ellas. Una subtarea hecha cuenta como 100 %. */
    private function sincronizarAvance(HerrGpTarea $tarea): void
    {
        $hijas = HerrGpTarea::query()->where('id_tarea_padre', $tarea->id)->get(['estado', 'progreso']);
        if ($hijas->isEmpty()) {
            return;
        }

        $promedio = (int) round($hijas->avg(fn (HerrGpTarea $hija) => $hija->estado === 'hecha' ? 100 : (int) $hija->progreso));
        if ((int) $tarea->progreso !== $promedio) {
            $tarea->progreso = $promedio;
            $tarea->save();
        }
    }

    private function sincronizarAvancePadre(?int $idPadre): void
    {
        if (! $idPadre) {
            return;
        }

        $padre = HerrGpTarea::query()->find($idPadre);
        if ($padre) {
            $this->sincronizarAvance($padre);
        }
    }

    /**
     * Reemplaza los responsables de una tarea ya guardada, si vienen en los datos.
     *
     * @return array{0: string, 1: string}|null Cambio para el historial.
     */
    private function guardarResponsables(HerrGpTarea $tarea, array $datos, int $empresaId): ?array
    {
        if (! array_key_exists('id_responsables', $datos)) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', $datos['id_responsables'])));
        $actuales = $tarea->responsables()->pluck('users.id')->all();
        $nuevos = array_diff($ids, $actuales);
        if (! $nuevos && count($ids) === count($actuales)) {
            return null;
        }
        // Solo se validan los que entran: alguien pudo salir de la empresa después de ser asignado.
        if ($nuevos && $this->usuariosEmpresa($empresaId)->whereKey($nuevos)->count() !== count($nuevos)) {
            throw ValidationException::withMessages(['id_responsables' => 'Una de las personas no pertenece a la empresa activa.']);
        }

        $tarea->responsables()->sync($ids);
        $nombres = $tarea->responsables()->pluck('users.name', 'users.id');
        $tarea->id_asignado = $nombres->keys()->first();
        $tarea->touch();

        return ['Cambio de responsables', $nombres->isEmpty() ? 'Sin asignar' : 'Asignada a ' . $nombres->implode(', ')];
    }

    private function deResponsable(Builder $query, int $idUsuario): Builder
    {
        return $query->whereHas('responsables', fn ($q) => $q->where('users.id', $idUsuario));
    }

    /** @return list<array{0: string, 1: string}> */
    private function describirCambios(HerrGpTarea $antes, HerrGpTarea $despues): array
    {
        $cambios = [];
        $fecha = fn ($valor) => $valor ? $valor->format('d/m/Y') : 'sin fecha';

        if ($antes->estado !== $despues->estado) {
            $cambios[] = [
                $despues->estado === 'hecha' ? 'Tarea completada' : 'Cambio de estado',
                self::ETIQUETA_ESTADO[$antes->estado] . ' → ' . self::ETIQUETA_ESTADO[$despues->estado],
            ];
        }
        if ($antes->prioridad !== $despues->prioridad) {
            $cambios[] = ['Cambio de prioridad', ucfirst($antes->prioridad) . ' → ' . ucfirst($despues->prioridad)];
        }
        if ($fecha($antes->fecha_inicio) !== $fecha($despues->fecha_inicio)
            || $fecha($antes->fecha_vencimiento) !== $fecha($despues->fecha_vencimiento)) {
            $cambios[] = ['Cambio de fechas', $fecha($despues->fecha_inicio) . ' – ' . $fecha($despues->fecha_vencimiento)];
        }

        return $cambios;
    }

    private function registrar(
        int $empresaId,
        int $idUsuario,
        string $tipo,
        string $titulo,
        ?string $detalle,
        ?int $idTarea,
        ?int $idProyecto
    ): HerrGpActividad {
        return HerrGpActividad::query()->create([
            'id_empresa' => $empresaId,
            'id_usuario' => $idUsuario,
            'tipo' => $tipo,
            'titulo' => $titulo,
            'detalle' => $detalle,
            'id_tarea' => $idTarea,
            'id_proyecto' => $idProyecto,
        ]);
    }

    /** Personas de la empresa y administradores, que operan en todas aunque no estén vinculados. */
    private function usuariosEmpresa(int $empresaId): Builder
    {
        return User::query()
            ->where('estado', 1)
            ->where(fn (Builder $q) => $q
                ->whereHas('empresas', fn ($e) => $e->where('ent_empresas.id', $empresaId))
                ->orWhereHas('rolesCustom', fn ($r) => $r
                    ->where('seg_roles_custom.estado', 1)
                    ->where(fn ($a) => $a->where('es_admin', 1)->orWhere('codigo', 'admin-sedes'))));
    }

    private function validarUsuario(int $empresaId, mixed $idUsuario, string $campo): void
    {
        if ($idUsuario && ! $this->usuariosEmpresa($empresaId)->whereKey((int) $idUsuario)->exists()) {
            throw ValidationException::withMessages([$campo => 'La persona no pertenece a la empresa activa.']);
        }
    }

    private function consultaProyectos(int $empresaId, User $user): Builder
    {
        $query = HerrGpProyecto::query()
            ->where('id_empresa', $empresaId)
            ->with('responsable:id,name,email')
            ->withCount([
                'tareas as tareas_totales',
                'tareas' => fn ($q) => $this->restringirAlcanceTareas($q, $user),
                'tareas as tareas_abiertas' => fn ($q) => $this->restringirAlcanceTareas($q->where('estado', '!=', 'hecha'), $user),
                'tareas as tareas_vencidas' => fn ($q) => $this->restringirAlcanceTareas(
                    $q->where('estado', '!=', 'hecha')->where('fecha_vencimiento', '<', Carbon::today()->toDateString()),
                    $user
                ),
            ]);

        if (! $this->veTodo($user)) {
            $query->where(function (Builder $q) use ($user) {
                $q->where('id_creador', $user->id)
                    ->orWhereHas('tareas', fn ($t) => $this->restringirAlcanceTareas($t, $user));
            });
        }

        return $query;
    }

    private function consultaTareas(int $empresaId, User $user): Builder
    {
        $query = HerrGpTarea::query()
            ->where('id_empresa', $empresaId)
            ->with([
                'proyecto:id,codigo,nombre,color',
                'responsables:users.id,users.name,users.cargo',
                'padre:id,codigo,titulo,id_creador,id_asignado',
                'padre.responsables:users.id',
                'ultimoSeguimiento',
            ])
            ->withCount([
                'subtareas' => fn ($q) => $this->restringirAlcanceTareas($q, $user),
                'subtareas as subtareas_hechas' => fn ($q) => $this->restringirAlcanceTareas($q->where('estado', 'hecha'), $user),
            ]);

        return $this->restringirAlcanceTareas($query, $user);
    }

    /** Quien consulta proyectos ve todo el gestor; el resto solo lo asignado o creado por sí mismo. */
    private function veTodo(User $user): bool
    {
        return $this->tienePermiso($user, 'herr-gp-config-ver');
    }

    private function tareasVisibles(User $user, int $empresaId): Builder
    {
        return $this->restringirAlcanceTareas(
            HerrGpTarea::query()->where('id_empresa', $empresaId),
            $user
        );
    }

    private function restringirAlcanceTareas(Builder $query, User $user): Builder
    {
        if ($this->veTodo($user)) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($user) {
            $q->where('id_creador', $user->id)
                ->orWhere('id_asignado', $user->id)
                ->orWhereHas('responsables', fn ($r) => $r->where('users.id', $user->id));
        });
    }

    private function puedeVerTarea(User $user, HerrGpTarea $tarea): bool
    {
        if ($this->veTodo($user)) {
            return true;
        }
        if ((int) $tarea->id_creador === (int) $user->id || (int) $tarea->id_asignado === (int) $user->id) {
            return true;
        }

        $tarea->loadMissing('responsables:users.id');

        return $tarea->responsables->contains(fn (User $responsable) => (int) $responsable->id === (int) $user->id);
    }

    private function exigirTareaVisible(User $user, HerrGpTarea $tarea): void
    {
        if ($this->puedeVerTarea($user, $tarea)) {
            return;
        }

        abort(404);
    }

    private function restringirActividades(Builder $query, User $user, int $empresaId): void
    {
        if ($this->veTodo($user)) {
            return;
        }

        $query->where(function (Builder $q) use ($user, $empresaId) {
            $q->where('id_usuario', $user->id)
                ->orWhereIn('id_tarea', $this->tareasVisibles($user, $empresaId)->select('id'))
                ->orWhere(function (Builder $proyecto) use ($user, $empresaId) {
                    $proyecto->whereNull('id_tarea')
                        ->whereIn('id_proyecto', HerrGpProyecto::query()
                            ->where('id_empresa', $empresaId)
                            ->where(function (Builder $visible) use ($user) {
                                $visible->where('id_creador', $user->id)
                                    ->orWhereHas('tareas', fn ($t) => $this->restringirAlcanceTareas($t, $user));
                            })
                            ->select('id'));
                });
        });
    }

    private function consultaActividades(int $empresaId): Builder
    {
        return HerrGpActividad::query()
            ->where('id_empresa', $empresaId)
            ->with(['usuario:id,name,cargo', 'tarea:id,codigo,titulo', 'proyecto:id,nombre,color'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    private function contarVistas(User $user, int $empresaId): array
    {
        $conteos = [];
        foreach (['asignadas', 'activas', 'semana', 'vencidas'] as $vista) {
            $query = $this->tareasVisibles($user, $empresaId);
            $this->aplicarVista($query, $user, $vista);
            $conteos[$vista] = $query->count();
        }

        return $conteos;
    }

    private function aplicarVista(Builder $query, User $user, string $vista): void
    {
        $hoy = Carbon::today();

        match ($vista) {
            'mias' => $this->deResponsable($query, $user->id),
            'asignadas' => $this->deResponsable($query, $user->id)->where('estado', '!=', 'hecha'),
            'activas' => $query->whereIn('estado', ['en_progreso', 'en_revision', 'bloqueada']),
            'vencidas' => $query->where('estado', '!=', 'hecha')->where('fecha_vencimiento', '<', $hoy->toDateString()),
            'semana' => $query->where('estado', '!=', 'hecha')
                ->whereBetween('fecha_vencimiento', [$hoy->toDateString(), $hoy->copy()->addDays(7)->toDateString()]),
            default => null,
        };
    }

    private function siguienteCodigo(int $empresaId, string $moduloCodigo, string $tabla): string
    {
        $moduloId = DB::table('seg_modulos')->where('codigo', $moduloCodigo)->value('id');
        if (! $moduloId) {
            throw ValidationException::withMessages([
                'codigo' => 'No está el módulo de secuencia numérica del gestor.',
            ]);
        }

        for ($intento = 0; $intento < 20; $intento++) {
            try {
                $codigo = $this->secuencias->generar($empresaId, (int) $moduloId);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages([
                    'codigo' => 'Configura la secuencia numérica de este módulo en Organización.',
                ]);
            }

            if (strlen($codigo) > 20) {
                throw ValidationException::withMessages([
                    'codigo' => 'El código generado supera 20 caracteres. Ajusta el patrón en Secuencia Numérica.',
                ]);
            }

            $existe = DB::table($tabla)
                ->where('id_empresa', $empresaId)
                ->where('codigo', $codigo)
                ->exists();
            if (! $existe) {
                return $codigo;
            }
        }

        throw ValidationException::withMessages([
            'codigo' => 'La secuencia numérica generó un código que ya existe. Revisa el siguiente número en Organización.',
        ]);
    }

    private function mapProyecto(HerrGpProyecto $proyecto, User $user): array
    {
        $total = (int) $proyecto->tareas_count;
        $abiertas = (int) $proyecto->tareas_abiertas;

        return [
            'id' => $proyecto->id,
            'codigo' => $proyecto->codigo,
            'nombre' => $proyecto->nombre,
            'descripcion' => $proyecto->descripcion,
            'estado' => $proyecto->estado,
            'color' => $proyecto->color,
            'fecha_inicio' => $proyecto->fecha_inicio?->toDateString(),
            'fecha_fin' => $proyecto->fecha_fin?->toDateString(),
            'id_responsable' => $proyecto->id_responsable,
            'responsable' => $proyecto->responsable?->name,
            'tareas' => $total,
            'tareas_abiertas' => $abiertas,
            'hechas' => $total - $abiertas,
            'vencidas' => (int) $proyecto->tareas_vencidas,
            'avance' => $total > 0 ? (int) round(($total - $abiertas) / $total * 100) : 0,
            'puede_editar' => $this->puedeGestionarProyecto($user, $proyecto, 'editar'),
            'puede_eliminar' => $this->puedeGestionarProyecto($user, $proyecto, 'eliminar')
                && (int) $proyecto->tareas_totales === 0,
        ];
    }

    private function mapTarea(HerrGpTarea $tarea, User $user, bool $conDetalle = true): array
    {
        return [
            'id' => $tarea->id,
            'codigo' => $tarea->codigo,
            'titulo' => $tarea->titulo,
            'descripcion' => $conDetalle ? $tarea->descripcion : null,
            'estado' => $tarea->estado,
            'prioridad' => $tarea->prioridad,
            'progreso' => (int) $tarea->progreso,
            'estimacion_horas' => $tarea->estimacion_horas,
            'fecha_inicio' => $tarea->fecha_inicio?->toDateString(),
            'fecha_vencimiento' => $tarea->fecha_vencimiento?->toDateString(),
            'vencida' => $tarea->estado !== 'hecha' && $tarea->fecha_vencimiento?->lt(Carbon::today()) === true,
            'id_proyecto' => $tarea->id_proyecto,
            'proyecto' => $tarea->proyecto?->nombre,
            'proyecto_codigo' => $tarea->proyecto?->codigo,
            'proyecto_color' => $tarea->proyecto?->color,
            'id_tarea_padre' => $tarea->id_tarea_padre,
            'padre' => $tarea->padre && $this->puedeVerTarea($user, $tarea->padre) ? $tarea->padre->titulo : null,
            'subtareas' => (int) $tarea->subtareas_count,
            'subtareas_hechas' => (int) $tarea->subtareas_hechas,
            'id_responsables' => $tarea->responsables->pluck('id'),
            'responsables' => $tarea->responsables->pluck('name'),
            'asignado' => $tarea->responsables->pluck('name')->implode(', ') ?: null,
            'asignado_cargo' => $tarea->responsables->count() > 1
                ? $tarea->responsables->count() . ' responsables'
                : $tarea->responsables->first()?->cargo,
            'proximo_seguimiento' => $tarea->estado === 'hecha' ? null : $tarea->ultimoSeguimiento?->proximo_en?->toDateString(),
            'seguimiento_vencido' => $tarea->estado !== 'hecha'
                && $tarea->ultimoSeguimiento?->proximo_en?->lt(Carbon::today()) === true,
            'puede_editar' => $this->puedeGestionarTarea($user, $tarea, 'editar'),
            'puede_eliminar' => $this->puedeGestionarTarea($user, $tarea, 'eliminar'),
            'created_at' => $tarea->created_at?->toDateTimeString(),
            'updated_at' => $tarea->updated_at?->toDateTimeString(),
        ];
    }

    /** Tareas abiertas cuyo último seguimiento dejó una fecha. */
    private function seguimientosPendientes(User $user, int $empresaId): array
    {
        return $this->consultaTareas($empresaId, $user)
            ->where('estado', '!=', 'hecha')
            ->whereHas('ultimoSeguimiento', fn ($q) => $q->whereNotNull('proximo_en'))
            ->get()
            ->map(fn (HerrGpTarea $tarea) => [
                'id_tarea' => $tarea->id,
                'codigo' => $tarea->codigo,
                'titulo' => $tarea->titulo,
                'proyecto_color' => $tarea->proyecto?->color,
                'asignado' => $tarea->responsables->pluck('name')->implode(', ') ?: null,
                'proximo_en' => $tarea->ultimoSeguimiento->proximo_en->toDateString(),
                'vencido' => $tarea->ultimoSeguimiento->proximo_en->lt(Carbon::today()),
            ])
            ->sortBy('proximo_en')
            ->values()
            ->all();
    }

    private function tienePermiso(User $user, string $codigo): bool
    {
        return $this->permisoCache[$user->id . ':' . $codigo]
            ??= $this->permisos->autoriza($user, [$codigo]);
    }

    private function puedeOperarEmpresa(User $user, int $empresaId): bool
    {
        if ($user->veTodasLasEmpresas()) {
            return true;
        }

        return $user->empresas()->where('ent_empresas.id', $empresaId)->exists();
    }

    private function puedeCrearProyecto(User $user): bool
    {
        return $this->tienePermiso($user, 'herr-gp-config-crear')
            || $this->tienePermiso($user, 'herr-gp-tareas-crear');
    }

    private function exigirCrearProyecto(User $user): void
    {
        if ($this->puedeCrearProyecto($user)) {
            return;
        }

        throw ValidationException::withMessages([
            'proyecto' => 'No tienes permiso para crear proyectos.',
        ]);
    }

    private function puedeGestionarProyecto(User $user, HerrGpProyecto $proyecto, string $accion): bool
    {
        if ($this->tienePermiso($user, 'herr-gp-config-' . $accion)) {
            return true;
        }

        return (int) $proyecto->id_creador === (int) $user->id
            && $this->tienePermiso($user, 'herr-gp-tareas-crear');
    }

    private function exigirGestionProyecto(User $user, HerrGpProyecto $proyecto, string $accion): void
    {
        if ($this->puedeGestionarProyecto($user, $proyecto, $accion)) {
            return;
        }

        throw ValidationException::withMessages([
            'proyecto' => $accion === 'eliminar'
                ? 'Solo quien creó el proyecto o quien administra la configuración puede eliminarlo.'
                : 'Solo quien creó el proyecto o quien administra la configuración puede cambiarlo.',
        ]);
    }

    private function puedeGestionarTarea(User $user, HerrGpTarea $tarea, string $accion): bool
    {
        if (! $this->tienePermiso($user, 'herr-gp-tareas-' . $accion)) {
            return false;
        }
        if ($this->tienePermiso($user, 'herr-gp-config-editar')) {
            return true;
        }
        if ((int) $tarea->id_creador === (int) $user->id) {
            return true;
        }

        $tarea->loadMissing('responsables:users.id');

        return $tarea->responsables->contains(fn (User $responsable) => (int) $responsable->id === (int) $user->id);
    }

    private function exigirGestionTarea(User $user, HerrGpTarea $tarea, string $accion): void
    {
        if ($this->puedeGestionarTarea($user, $tarea, $accion)) {
            return;
        }

        throw ValidationException::withMessages([
            'tarea' => $accion === 'eliminar'
                ? 'Solo el creador, un responsable o quien coordina proyectos puede eliminar esta tarea.'
                : 'Solo el creador, un responsable o quien coordina proyectos puede cambiar esta tarea.',
        ]);
    }

    private function seguimientoPropio(User $user, int $empresaId, int $id): HerrGpSeguimiento
    {
        $seguimiento = HerrGpSeguimiento::query()->where('id_empresa', $empresaId)->findOrFail($id);
        $tarea = HerrGpTarea::query()->where('id_empresa', $empresaId)->find($seguimiento->id_tarea);
        if (! $tarea) {
            abort(404);
        }
        $this->exigirTareaVisible($user, $tarea);
        if ((int) $seguimiento->id_usuario !== (int) $user->id) {
            throw ValidationException::withMessages(['seguimiento' => 'Solo el autor puede corregir este seguimiento.']);
        }
        if ($seguimiento->created_at->lt(now()->subHours(self::HORAS_CORRECCION))) {
            throw ValidationException::withMessages(['seguimiento' => 'El seguimiento ya no se puede corregir: pasaron más de 24 horas.']);
        }

        return $seguimiento;
    }

    private function mapSeguimiento(HerrGpSeguimiento $seguimiento, User $user): array
    {
        $propio = (int) $seguimiento->id_usuario === (int) $user->id
            && $seguimiento->created_at->gte(now()->subHours(self::HORAS_CORRECCION))
            && $this->tienePermiso($user, 'herr-gp-tareas-editar');

        return [
            'id' => $seguimiento->id,
            'tipo' => $seguimiento->tipo,
            'detalle' => $seguimiento->detalle,
            'proximo_en' => $seguimiento->proximo_en?->toDateString(),
            'id_usuario' => $seguimiento->id_usuario,
            'usuario' => $seguimiento->usuario?->name,
            'usuario_cargo' => $seguimiento->usuario?->cargo,
            'editable' => $propio,
            'editado' => $seguimiento->updated_at && $seguimiento->created_at
                && $seguimiento->updated_at->format('Y-m-d H:i:s') !== $seguimiento->created_at->format('Y-m-d H:i:s'),
            'created_at' => $seguimiento->created_at?->toDateTimeString(),
        ];
    }

    private function mapActividad(HerrGpActividad $actividad): array
    {
        return [
            'id' => $actividad->id,
            'tipo' => $actividad->tipo,
            'titulo' => $actividad->titulo,
            'detalle' => $actividad->detalle,
            'usuario' => $actividad->usuario?->name,
            'usuario_cargo' => $actividad->usuario?->cargo,
            'id_tarea' => $actividad->tarea?->id,
            'tarea' => $actividad->tarea?->titulo,
            'tarea_codigo' => $actividad->tarea?->codigo,
            'proyecto' => $actividad->proyecto?->nombre,
            'proyecto_color' => $actividad->proyecto?->color,
            'created_at' => $actividad->created_at?->toDateTimeString(),
        ];
    }
}
