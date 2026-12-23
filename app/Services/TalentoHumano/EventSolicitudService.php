<?php

namespace App\Services\TalentoHumano;

use App\Models\TalentoHumano\EventMotRechazo;
use App\Models\Empleado;
use App\Models\Modulo;
use App\Models\User;
use App\Models\Config\ConfigUnidadFuncional;
use App\Models\TalentoHumano\EventHoraExtra;
use App\Models\TalentoHumano\EventNovedad;
use App\Models\Workflow\WfAprobacion;
use App\Models\Workflow\WfAprobador;
use App\Models\Workflow\WfPaso;
use App\Models\Workflow\WfDefinicion;
use App\Models\Workflow\WfInstancia;
use App\Models\Workflow\WfModulo;
use App\Models\Workflow\WfGrupo;
use App\Models\Workflow\WfRegla;
use App\Services\SecuenciaNumericaService;
use App\Services\Workflow\WorkflowResolver;
use App\Services\Workflow\WorkflowExecutor;
use App\Services\Workflow\WorkflowNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EventSolicitudService
{
    private const MSG_UF_NO_PARAMETRIZADA = 'Unidad Funcional No parametrizada para eventos';

    public function __construct(
        private readonly SecuenciaNumericaService $secuenciaNumericaService,
        private readonly WorkflowResolver $workflowResolver,
        private readonly WorkflowExecutor $workflowExecutor,
        private readonly WorkflowNotifier $workflowNotifier,
        private readonly EventoParametroReglaService $reglas,
    ) {}

    public function listar(array $filters = [], ?int $userId = null)
    {
        $query = $this->querySolicitudesBase();

        if ($userId) {
            $query->where('event_horas_extra.id_user_reg', $userId);
        }

        $this->aplicarFiltrosListado($query, $filters);

        $perPage = min(max((int) ($filters['per_page'] ?? 10), 5), 100);
        $page = max((int) ($filters['page'] ?? 1), 1);

        return $query->orderBy('event_horas_extra.fecha_solicitud', 'desc')
            ->paginate($perPage, ['*'], 'page', $page)
            ->through(fn (EventHoraExtra $evento) => $this->enriquecerEventoConIntervinientes($evento));
    }

    public function obtener(int $id, int $userId): ?EventHoraExtra
    {
        $evento = $this->querySolicitudesBase()
            ->where('event_horas_extra.id', $id)
            ->where('event_horas_extra.id_user_reg', $userId)
            ->first();

        return $evento ? $this->enriquecerEventoConIntervinientes($evento) : null;
    }

    public function crear(array $data, int $userId): EventHoraExtra
    {
        $this->validarDuracionMinima($data['fecha_inicial'] ?? null, $data['fecha_final'] ?? null);
        $this->validarFechasPermitidas($data['fecha_inicial'] ?? null, $data['fecha_final'] ?? null);
        $this->validarComentario($data['descripcion'] ?? null, 'crear');
        $this->validarSolapamientoEmpleado(
            (int) $data['empleado_id'],
            $data['fecha_inicial'] ?? null,
            $data['fecha_final'] ?? null
        );
        $this->validarSumaHoras(
            (int) $data['empleado_id'],
            $data['fecha_inicial'] ?? null,
            $data['fecha_final'] ?? null
        );

        $empresaId = $this->resolverEmpresaId((int)$data['empleado_id']);

        if (!$this->empleadoEnUnidadesResponsable($userId, (int)$data['empleado_id'], $empresaId)) {
            throw new \RuntimeException('El empleado seleccionado no pertenece a sus unidades funcionales a cargo.');
        }

        $contexto = $this->construirContextoEvento($data);
        $validacion = $this->validarParametrizacionEventos($contexto);
        if (!$validacion['ok']) {
            throw new \RuntimeException($validacion['mensaje']);
        }

        $moduloId = $this->resolverModuloEventosId();

        // Generar consecutivo desde la parametrización de secuencias.
        // Si no existe configuración válida, este método lanza RuntimeException.
        $consecutivo = $this->secuenciaNumericaService->generar($empresaId, $moduloId);

        return DB::transaction(function () use ($data, $userId, $empresaId, $consecutivo) {
            $unidadFuncionalId = $this->resolveUnidadFuncionalId($data);

            $solicitud = EventHoraExtra::create([
                'consecutivo'           => $consecutivo,
                'id_user_nov'           => $data['empleado_id'],
                'id_user_aprobador'     => $data['aprobador_id'] ?? null,
                'id_unidad_funcional'   => $unidadFuncionalId,
                'id_motivo_evento'      => $data['novedad_id'] ?? null,
                'id_user_cubre'         => $data['empleado_cubre_id'] ?? null,
                'fecha_nov_ini'         => $data['fecha_inicial'],
                'fecha_nov_fin'         => $data['fecha_final'],
                'fecha_solicitud'       => now(),
                'coment_solicitante'    => $data['descripcion'] ?? '',
                'coment_aprobador'      => '',
                'coment_autorizador'    => '',
                'coment_digitalizador'  => '',
                'fecha_aprobacion'      => null,
                'fecha_autorizacion'    => null,
                'fecha_digitalizacion'  => null,
                'user_digitalizador'    => null,
                'id_motivo_rechazo'     => null,
                'estado'                => isset($data['estado']) ? (int)$data['estado'] : 1,
                'id_user_reg'           => $userId,
            ]);

            $this->iniciarFlujoAprobacion($solicitud, $empresaId, $userId);

            return $solicitud->fresh();
        });
    }

    /**
     * Resuelve e inicia el flujo de aprobación del evento.
     *
     * Si no hay flujo configurado para el contexto, el evento queda registrado
     * sin instancia (estado 1) y se deja traza en el log.
     */
    private function iniciarFlujoAprobacion(EventHoraExtra $solicitud, int $empresaId, int $userId): void
    {
        try {
            $contexto = $this->construirContextoEvento([
                'empleado_id'          => $solicitud->id_user_nov,
                'unidad_funcional_id'  => $solicitud->id_unidad_funcional,
                'novedad_id'           => $solicitud->id_motivo_evento,
                'empresa_id'           => $empresaId,
            ], $solicitud->id);

            $flujo = $this->resolverFlujoParametrizadoEventos($contexto);
            if (!$flujo) {
                throw new \RuntimeException(self::MSG_UF_NO_PARAMETRIZADA);
            }

            $instancia = $this->workflowExecutor->iniciarFlujo(
                $flujo,
                $userId,
                $contexto,
                $solicitud->consecutivo
            );

            $instancia->load('pasoActual');
            $intervinientes = $this->workflowNotifier->resolverAprobadores($instancia);

            $solicitud->update([
                'wf_instancia_id'   => $instancia->id,
                'estado'            => EventoEstadoMapper::desdeInstancia($instancia),
                'id_user_aprobador' => $this->workflowNotifier->primerEmpleadoIdIntervinientes($intervinientes),
            ]);

            Log::info('Flujo de evento iniciado', [
                'evento_id'    => $solicitud->id,
                'instancia_id' => $instancia->id,
                'flujo'        => $flujo->codigo,
            ]);
        } catch (\Throwable $e) {
            // Sin flujo configurado para el contexto: el evento queda registrado.
            Log::warning('Sin flujo de aprobación para el evento', [
                'evento_id'           => $solicitud->id,
                'id_unidad_funcional' => $solicitud->id_unidad_funcional,
                'id_empresa'          => $empresaId,
                'error'               => $e->getMessage(),
            ]);
        }
    }

    public function perteneceAlUsuario(int $id, int $userId): bool
    {
        return EventHoraExtra::where('id', $id)
            ->where('id_user_reg', $userId)
            ->exists();
    }

    /**
     * Unidades funcionales de las que el usuario es responsable (cargador).
     * Son las UF a las que puede cargar eventos.
     */
    public function unidadesFuncionalesPorResponsable(int $userId, ?int $empresaId = null): \Illuminate\Support\Collection
    {
        $empleadoId = $this->workflowNotifier->resolveEmpleadoIdFromUser($userId);

        if (!$empleadoId) {
            return collect();
        }

        return \App\Models\Config\ConfigUnidadFuncional::query()
            ->activas()
            ->whereHas('responsables', fn($q) => $q->where('config_unidades_fun_responsable.id_person', $empleadoId))
            ->when($empresaId, fn($q, $id) => $q->where('id_empresa', $id))
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'id_empresa', 'id_sucursal', 'id_sede']);
    }

    /**
     * Empleados asignados a las unidades funcionales de las que el usuario es responsable.
     */
    public function empleadosPorUnidadesResponsable(
        int $userId,
        ?int $empresaId = null,
        ?string $search = null,
        int $limit = 100,
        int $page = 1
    ): \Illuminate\Support\Collection {
        $unidadIds = $this->unidadesFuncionalesPorResponsable($userId, $empresaId)->pluck('id');

        if ($unidadIds->isEmpty()) {
            return collect();
        }

        $query = Empleado::query()
            ->select('id', 'nombre', 'email', 'numero_identificacion')
            ->where('estado', true)
            ->whereIn('id', function ($sub) use ($unidadIds) {
                $sub->select('id_person')
                    ->from('config_unidades_fun_usuarios')
                    ->whereIn('id_unidad_funcional', $unidadIds);
            })
            ->when($empresaId, fn($q, $id) => $q->where('id_empresa', $id))
            ->orderBy('nombre');

        if ($search && strlen($search) >= 2) {
            $query->where(function ($q) use ($search) {
                $q->where('nombre', 'like', '%' . $search . '%')
                    ->orWhere('numero_identificacion', 'like', $search . '%');
            });
        }

        $limit = min(max($limit, 10), 500);
        $page = max($page, 1);
        $offset = ($page - 1) * $limit;

        return $query->limit($limit)->offset($offset)->get();
    }

    public function empleadoEnUnidadesResponsable(int $userId, int $empleadoId, ?int $empresaId = null): bool
    {
        $unidadIds = $this->unidadesFuncionalesPorResponsable($userId, $empresaId)->pluck('id');

        if ($unidadIds->isEmpty()) {
            return false;
        }

        return Empleado::query()
            ->where('id', $empleadoId)
            ->where('estado', true)
            ->when($empresaId, fn($q, $id) => $q->where('id_empresa', $id))
            ->whereIn('id', function ($sub) use ($unidadIds) {
                $sub->select('id_person')
                    ->from('config_unidades_fun_usuarios')
                    ->whereIn('id_unidad_funcional', $unidadIds);
            })
            ->exists();
    }

    /**
     * Indica si el usuario es responsable de la unidad funcional indicada.
     */
    public function esResponsableDeUnidad(int $userId, int $unidadFuncionalId): bool
    {
        return $this->workflowNotifier->esResponsableDeUnidad($userId, $unidadFuncionalId);
    }

    /**
     * Previsualiza el flujo parametrizado para la UF donde se realizará el evento.
     */
    public function previewFlujo(array $data): ?array
    {
        $contexto = $this->construirContextoEvento($data);
        $ufFlujo = $this->resolverUnidadFuncionalFlujo($data, $contexto['id_empresa'] ?? null);
        $uf = $ufFlujo ? ConfigUnidadFuncional::find($ufFlujo) : null;

        $ufPayload = $uf ? [
            'id'     => $uf->id,
            'codigo' => $uf->codigo,
            'nombre' => $uf->nombre,
        ] : null;

        $validacion = $this->validarParametrizacionEventos($contexto);
        if (!$validacion['ok']) {
            return [
                'parametrizada'          => false,
                'mensaje'                => $validacion['mensaje'],
                'unidad_funcional_flujo' => $ufPayload,
                'pasos'                  => [],
            ];
        }

        $flujo = $validacion['flujo'];

        return [
            'parametrizada'          => true,
            'codigo'                 => $flujo->codigo,
            'nombre'                 => $flujo->nombre,
            'unidad_funcional_flujo' => $ufPayload,
            'modo_parametrizacion'   => $contexto['modo_parametrizacion_eventos'] ?? null,
            'pasos'                  => $flujo->pasos()->activos()->ordenados()->get()
                ->map(function ($p) use ($contexto) {
                    $intervinientes = $this->workflowNotifier->resolverAprobadoresParaPaso($p, $contexto);

                    return [
                        'orden'                => $p->orden,
                        'nombre_paso'          => $p->nombre_paso,
                        'rol_aprobador'        => $p->rol_aprobador,
                        'intervinientes'       => $intervinientes->map(fn ($u) => [
                            'id'     => $u->id,
                            'nombre' => $u->name,
                        ])->values()->all(),
                        'intervinientes_texto' => $this->workflowNotifier->nombresIntervinientes($intervinientes),
                    ];
                })->values()->all(),
        ];
    }

    /**
     * Valida que la UF del evento tenga flujo y responsables parametrizados (UF o grupo WF).
     */
    public function validarParametrizacionEventos(array $contexto): array
    {
        $ufId = $contexto['id_unidad_funcional'] ?? null;
        if (!$ufId) {
            return ['ok' => false, 'mensaje' => self::MSG_UF_NO_PARAMETRIZADA];
        }

        $flujo = $this->resolverFlujoParametrizadoEventos($contexto);
        if (!$flujo) {
            return ['ok' => false, 'mensaje' => self::MSG_UF_NO_PARAMETRIZADA];
        }

        $pasos = $flujo->relationLoaded('pasos')
            ? $flujo->pasos
            : $flujo->pasos()->activos()->ordenados()->get();

        if ($pasos->isEmpty()) {
            return ['ok' => false, 'mensaje' => self::MSG_UF_NO_PARAMETRIZADA];
        }

        foreach ($pasos as $paso) {
            $intervinientes = $this->workflowNotifier->resolverAprobadoresParaPaso($paso, $contexto);
            if ($intervinientes->isEmpty()) {
                return ['ok' => false, 'mensaje' => self::MSG_UF_NO_PARAMETRIZADA];
            }
        }

        return ['ok' => true, 'mensaje' => null, 'flujo' => $flujo];
    }

    /**
     * Flujo de eventos asignado explícitamente por UF o por grupo WF.
     */
    private function resolverFlujoParametrizadoEventos(array $contexto): ?WfDefinicion
    {
        $ufId = (int)($contexto['id_unidad_funcional'] ?? 0);
        if ($ufId <= 0) {
            return null;
        }

        $withPasos = fn ($q) => $q->with(['pasos' => fn ($p) => $p->where('estado', true)->orderBy('orden')]);

        $reglaUf = WfRegla::query()
            ->activos()
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_unidad_funcional') = ?", [$ufId])
            ->whereHas('definicion', fn ($q) => $this->scopeFlujoEventosActivo($q))
            ->with(['definicion' => $withPasos])
            ->orderBy('prioridad')
            ->first();

        if ($reglaUf?->definicion) {
            return $reglaUf->definicion;
        }

        $grupoId = (int)($contexto['id_grupo'] ?? 0);
        if ($grupoId <= 0) {
            return null;
        }

        $reglaGrupo = WfRegla::query()
            ->activos()
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_grupo') = ?", [$grupoId])
            ->whereHas('definicion', fn ($q) => $this->scopeFlujoEventosActivo($q))
            ->with(['definicion' => $withPasos])
            ->orderBy('prioridad')
            ->first();

        return $reglaGrupo?->definicion;
    }

    private function scopeFlujoEventosActivo($query): void
    {
        $query->where('estado', true)
            ->whereHas('modulo', fn ($m) => $m->where('codigo', 'eventos'));
    }

    private function resolverModoParametrizacionEventos(int $ufId, ?int $empresaId): ?string
    {
        $tieneReglaUf = WfRegla::query()
            ->activos()
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_unidad_funcional') = ?", [$ufId])
            ->whereHas('definicion', fn ($q) => $this->scopeFlujoEventosActivo($q))
            ->exists();

        if ($tieneReglaUf) {
            return 'uf';
        }

        $grupo = WfGrupo::obtenerGrupoPorUnidadFuncional($ufId, $empresaId);
        if (!$grupo) {
            return null;
        }

        $tieneReglaGrupo = WfRegla::query()
            ->activos()
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_grupo') = ?", [$grupo->id])
            ->whereHas('definicion', fn ($q) => $this->scopeFlujoEventosActivo($q))
            ->exists();

        return $tieneReglaGrupo ? 'grupo' : null;
    }

    /**
     * Lista los eventos pendientes de acción para el usuario autenticado,
     * es decir, instancias en progreso cuyo paso actual puede aprobar.
     */
    public function listarPendientes(int $userId, array $filters = [])
    {
        $instancias = WfInstancia::with(['pasoActual', 'definicion'])
            ->enProgreso()
            ->whereHas('modulo', fn($q) => $q->where('codigo', 'eventos'))
            ->get();

        $paso = !empty($filters['paso']) ? strtolower(trim((string) $filters['paso'])) : null;
        $candidatas = $paso
            ? $instancias->filter(fn (WfInstancia $i) => $this->coincidePaso($i, $paso))
            : $instancias;

        $autorizadas = $candidatas->filter(
            fn (WfInstancia $i) => $this->usuarioPuedeGestionarPendiente($userId, $i, $paso)
        );

        $perPage = min(max((int) ($filters['per_page'] ?? 50), 5), 500);
        $eventosIds = $this->resolverIdsEventosDeInstancias($autorizadas);

        if (empty($eventosIds)) {
            return EventHoraExtra::whereRaw('1 = 0')->paginate($perPage);
        }

        $pasoPorEvento = $this->mapearPasoActualPorEvento($autorizadas, $eventosIds);

        $query = EventHoraExtra::with([
            'empleado:id,nombre,numero_identificacion,id_empresa',
            'novedad:id,codigo,descripcion',
            'empleadoCubre:id,nombre,numero_identificacion',
            'motivoRechazo:id,codigo,descriocion',
        ])->leftJoin('config_unidades_funcionales as uf', 'uf.id', '=', 'event_horas_extra.id_unidad_funcional')
          ->select(
              'event_horas_extra.*',
              'uf.nombre as unidad_funcional',
              'uf.codigo as unidad_funcional_codigo',
              'uf.id_empresa as empresa_id',
              'uf.id_sucursal as sucursal_id'
          )
          ->whereIn('event_horas_extra.id', $eventosIds)
          ->where('event_horas_extra.estado', '!=', EventoEstadoMapper::ANULADO);

        if ($paso && $this->esFiltroDigitalizar($paso)) {
            $query->where('event_horas_extra.estado', EventoEstadoMapper::AUTORIZADO);
        }

        if (!empty($filters['empresa_id'])) {
            $empresaId = (int) $filters['empresa_id'];
            $query->where(function ($q) use ($empresaId) {
                $q->where('uf.id_empresa', $empresaId)
                  ->orWhere(function ($inner) use ($empresaId) {
                      $inner->whereNull('event_horas_extra.id_unidad_funcional')
                            ->whereHas('empleado', fn ($e) => $e->where('id_empresa', $empresaId));
                  });
            });
        }

        if (!empty($filters['sucursal_id'])) {
            $query->where('uf.id_sucursal', (int) $filters['sucursal_id']);
        }

        if (!empty($filters['search'])) {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->whereHas('empleado', fn($sub) => $sub->where('nombre', 'like', "%{$term}%"))
                  ->orWhere('event_horas_extra.consecutivo', 'like', "%{$term}%");
            });
        }

        $paginado = $query->orderBy('event_horas_extra.fecha_solicitud', 'desc')
            ->paginate($perPage);

        $paginado->getCollection()->transform(function ($evento) use ($pasoPorEvento) {
            $evento->paso_actual = $pasoPorEvento[$evento->id] ?? null;
            return $evento;
        });

        return $paginado;
    }

    /**
     * Eventos ya digitalizados. Exige rango de fechas (digitalización o inicio de novedad).
     */
    public function listarDigitalizados(int $userId, array $filters = [])
    {
        if (!$this->usuarioPuedeDigitalizarPorPermiso($userId)) {
            throw new \RuntimeException('No tiene permiso para consultar eventos digitalizados.');
        }

        $desde = $this->normalizarFechaInicio($filters['fecha_desde'] ?? null);
        $hasta = $this->normalizarFechaFin($filters['fecha_hasta'] ?? null);

        if (!$desde || !$hasta) {
            throw new \RuntimeException('Debe indicar un rango de fechas (desde y hasta).');
        }

        if ($desde > $hasta) {
            throw new \RuntimeException('La fecha desde no puede ser posterior a la fecha hasta.');
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 50), 5), 500);

        $query = EventHoraExtra::with([
            'empleado:id,nombre,numero_identificacion,id_empresa',
            'novedad:id,codigo,descripcion',
            'empleadoCubre:id,nombre,numero_identificacion',
            'motivoRechazo:id,codigo,descriocion',
        ])->leftJoin('config_unidades_funcionales as uf', 'uf.id', '=', 'event_horas_extra.id_unidad_funcional')
          ->select(
              'event_horas_extra.*',
              'uf.nombre as unidad_funcional',
              'uf.codigo as unidad_funcional_codigo',
              'uf.id_empresa as empresa_id',
              'uf.id_sucursal as sucursal_id'
          )
          ->where('event_horas_extra.estado', EventoEstadoMapper::DIGITALIZADO)
          ->whereRaw(
              'COALESCE(event_horas_extra.fecha_digitalizacion, event_horas_extra.fecha_nov_ini) BETWEEN ? AND ?',
              [$desde, $hasta]
          );

        if (!empty($filters['empresa_id'])) {
            $empresaId = (int) $filters['empresa_id'];
            $query->where(function ($q) use ($empresaId) {
                $q->where('uf.id_empresa', $empresaId)
                  ->orWhere(function ($inner) use ($empresaId) {
                      $inner->whereNull('event_horas_extra.id_unidad_funcional')
                            ->whereHas('empleado', fn ($e) => $e->where('id_empresa', $empresaId));
                  });
            });
        }

        if (!empty($filters['sucursal_id'])) {
            $query->where('uf.id_sucursal', (int) $filters['sucursal_id']);
        }

        if (!empty($filters['search'])) {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->whereHas('empleado', fn ($sub) => $sub->where('nombre', 'like', "%{$term}%"))
                  ->orWhere('event_horas_extra.consecutivo', 'like', "%{$term}%");
            });
        }

        return $query->orderBy('event_horas_extra.fecha_digitalizacion', 'desc')
            ->orderBy('event_horas_extra.fecha_solicitud', 'desc')
            ->paginate($perPage);
    }

    private function normalizarFechaInicio(mixed $valor): ?string
    {
        $fecha = $this->soloFecha($valor);
        return $fecha ? "{$fecha} 00:00:00" : null;
    }

    private function normalizarFechaFin(mixed $valor): ?string
    {
        $fecha = $this->soloFecha($valor);
        return $fecha ? "{$fecha} 23:59:59" : null;
    }

    private function soloFecha(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $texto = trim((string) $valor);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $texto, $m)) {
            return $m[1];
        }

        try {
            return (new \DateTimeImmutable($texto))->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Lista los eventos que el usuario autenticado ya gestionó
     * (aprobó o rechazó en cualquier paso), combinados en un solo listado.
     */
    public function listarGestionados(int $userId, array $filters = [])
    {
        $aprobaciones = \App\Models\Workflow\WfAprobacion::query()
            ->with(['paso:id,nombre_paso'])
            ->where('id_user', $userId)
            ->whereIn('accion', [
                \App\Models\Workflow\WfAprobacion::ACCION_APROBADO,
                \App\Models\Workflow\WfAprobacion::ACCION_RECHAZADO,
            ])
            ->whereHas('instancia', fn ($q) => $q->whereHas('modulo', fn ($m) => $m->where('codigo', 'eventos')))
            ->orderBy('fecha_accion', 'desc')
            ->get();

        if ($aprobaciones->isEmpty()) {
            return EventHoraExtra::whereRaw('1 = 0')->paginate($filters['per_page'] ?? 50);
        }

        $instanciaIds = $aprobaciones->pluck('id_instancia')->unique()->all();
        $recordPorInstancia = WfInstancia::whereIn('id', $instanciaIds)
            ->pluck('modulo_record_id', 'id');

        // Acción más reciente del usuario por cada evento.
        $accionPorRecord = [];
        foreach ($aprobaciones as $ap) {
            $recordId = $recordPorInstancia[$ap->id_instancia] ?? null;
            if (!$recordId || isset($accionPorRecord[$recordId])) {
                continue;
            }
            $accionPorRecord[$recordId] = [
                'accion'     => $ap->accion,
                'paso'       => optional($ap->paso)->nombre_paso,
                'fecha'      => $ap->fecha_accion,
                'comentario' => $ap->comentario,
            ];
        }

        $recordIds = array_keys($accionPorRecord);

        // Mientras un rechazo de aprobación o autorización está devuelto al creador,
        // solo quien creó el evento lo ve en sus solicitudes.
        $devueltosAlCreador = EventHoraExtra::query()
            ->whereIn('id', $recordIds)
            ->where('estado', EventoEstadoMapper::RECHAZADO)
            ->whereNotNull('wf_instancia_id')
            ->get(['id', 'estado', 'wf_instancia_id', 'id_user_reg'])
            ->filter(fn (EventHoraExtra $evento) => $this->rechazoDevueltoAlCreador($evento))
            ->reject(fn (EventHoraExtra $evento) => (int) $evento->id_user_reg === $userId)
            ->pluck('id')
            ->all();

        if ($devueltosAlCreador) {
            $recordIds = array_values(array_diff($recordIds, $devueltosAlCreador));
        }

        if (empty($recordIds)) {
            return EventHoraExtra::whereRaw('1 = 0')->paginate($filters['per_page'] ?? 50);
        }

        $query = EventHoraExtra::with([
            'empleado:id,nombre,numero_identificacion,id_empresa',
            'novedad:id,codigo,descripcion',
            'empleadoCubre:id,nombre,numero_identificacion',
            'motivoRechazo:id,codigo,descriocion',
        ])->leftJoin('config_unidades_funcionales as uf', 'uf.id', '=', 'event_horas_extra.id_unidad_funcional')
          ->select(
              'event_horas_extra.*',
              'uf.nombre as unidad_funcional',
              'uf.codigo as unidad_funcional_codigo',
              'uf.id_empresa as empresa_id'
          )
          ->whereIn('event_horas_extra.id', $recordIds);

        if (!empty($filters['search'])) {
            $term = $filters['search'];
            $query->where(function ($q) use ($term) {
                $q->whereHas('empleado', fn ($sub) => $sub->where('nombre', 'like', "%{$term}%"))
                  ->orWhere('event_horas_extra.consecutivo', 'like', "%{$term}%");
            });
        }

        $paginado = $query->orderBy('event_horas_extra.fecha_solicitud', 'desc')
            ->paginate($filters['per_page'] ?? 50);

        $paginado->getCollection()->transform(function ($evento) use ($accionPorRecord) {
            $info = $accionPorRecord[$evento->id] ?? null;
            $evento->mi_accion        = $info['accion'] ?? null;
            $evento->mi_paso          = $info['paso'] ?? null;
            $evento->mi_fecha_accion  = $info['fecha'] ?? null;
            $evento->mi_comentario    = $info['comentario'] ?? null;
            return $evento;
        });

        return $paginado;
    }

    /**
     * Aprueba el paso actual del evento y avanza el flujo.
     */
    public function aprobar(int $id, int $userId, ?string $comentario = null, bool $omitirValidacionAutorizacion = false): EventHoraExtra
    {
        return DB::transaction(function () use ($id, $userId, $comentario, $omitirValidacionAutorizacion) {
            $solicitud = EventHoraExtra::findOrFail($id);

            if ((int) $solicitud->estado === EventoEstadoMapper::ANULADO) {
                throw new \RuntimeException('El evento fue anulado y no puede aprobarse.');
            }

            if (!$solicitud->wf_instancia_id) {
                throw new \RuntimeException('El evento no tiene un flujo de aprobación asociado.');
            }

            $instanciaActual = WfInstancia::with('pasoActual')->find($solicitud->wf_instancia_id);
            $rolPaso = strtolower((string) optional($instanciaActual?->pasoActual)->rol_aprobador);

            if ($rolPaso !== 'digitalizador') {
                $this->validarComentario($comentario, 'aprobar');
            }

            $instancia = $this->workflowExecutor->aprobar(
                $solicitud->wf_instancia_id,
                $userId,
                $comentario,
                null,
                $omitirValidacionAutorizacion
            );
            $instancia->load('pasoActual');
            $intervinientes = $this->workflowNotifier->resolverAprobadores($instancia);

            $datos = [
                'estado'            => EventoEstadoMapper::desdeInstancia($instancia),
                'fecha_aprobacion'  => $solicitud->fecha_aprobacion ?? now(),
                'id_user_aprobador' => $instancia->estaEnProgreso()
                    ? $this->workflowNotifier->primerEmpleadoIdIntervinientes($intervinientes)
                    : $solicitud->id_user_aprobador,
            ];

            if ($rolPaso === 'autorizador') {
                $datos['fecha_autorizacion'] = $solicitud->fecha_autorizacion ?? now();
                if ($comentario) {
                    $datos['coment_autorizador'] = $comentario;
                }
            }

            if ($rolPaso === 'digitalizador') {
                $user = \App\Models\User::find($userId);
                $datos['fecha_digitalizacion'] = now();
                $datos['user_digitalizador'] = $user?->name ?? (string) $userId;
                $datos['coment_digitalizador'] = $comentario ?? '';
            }

            $solicitud->update($datos);

            return $solicitud->fresh();
        });
    }

    /**
     * Cierra el evento en nómina: solo si el paso actual es Digitalizar.
     * Autorizado → Digitalizado, con usuario y fecha.
     */
    public function digitalizar(int $id, int $userId, ?string $comentario = null): EventHoraExtra
    {
        $solicitud = EventHoraExtra::findOrFail($id);

        if ((int) $solicitud->estado === EventoEstadoMapper::DIGITALIZADO) {
            throw new \RuntimeException('El evento ya está digitalizado.');
        }

        if ((int) $solicitud->estado === EventoEstadoMapper::ANULADO) {
            throw new \RuntimeException('El evento fue anulado y no puede digitalizarse.');
        }

        $instancia = $this->resolverInstanciaDeEvento($solicitud);
        if (!$instancia || !$this->esPasoDigitalizar($instancia)) {
            throw new \RuntimeException('El evento no está pendiente de digitalización. Solo se digitalizan eventos autorizados.');
        }

        if (!$this->usuarioPuedeGestionarPendiente($userId, $instancia, 'digitalizar')) {
            throw new \RuntimeException('No tiene permiso para digitalizar este evento.');
        }

        if ((int) $solicitud->wf_instancia_id !== (int) $instancia->id) {
            $solicitud->wf_instancia_id = $instancia->id;
            $solicitud->save();
        }

        return $this->aprobar($id, $userId, $comentario, true);
    }

    /**
     * Digitaliza varios eventos por id y/o consecutivo.
     * Cada ítem se procesa aparte: un fallo no revierte los demás.
     *
     * @return array{exitosos: int, fallidos: array<int, array{id?: int, consecutivo?: string, message: string}>}
     */
    public function digitalizarMasivo(array $ids, array $consecutivos, int $userId, ?string $comentario = null): array
    {
        $idsResolvidos = collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        foreach ($consecutivos as $consecutivo) {
            $clave = trim((string) $consecutivo);
            if ($clave === '') {
                continue;
            }

            $evento = EventHoraExtra::query()
                ->where('consecutivo', $clave)
                ->first();

            if ($evento) {
                $idsResolvidos->push($evento->id);
            }
        }

        $idsUnicos = $idsResolvidos->unique()->values();
        $exitosos = 0;
        $fallidos = [];
        $consecutivosPendientes = collect($consecutivos)
            ->map(fn ($c) => trim((string) $c))
            ->filter()
            ->unique();

        foreach ($consecutivosPendientes as $consecutivo) {
            $existe = EventHoraExtra::query()->where('consecutivo', $consecutivo)->exists();
            if (!$existe) {
                $fallidos[] = [
                    'consecutivo' => $consecutivo,
                    'message'     => 'No se encontró un evento con ese consecutivo',
                ];
            }
        }

        foreach ($idsUnicos as $id) {
            $evento = EventHoraExtra::find($id);
            try {
                $this->digitalizar($id, $userId, $comentario);
                $exitosos++;
            } catch (\Throwable $e) {
                $fallidos[] = [
                    'id'          => $id,
                    'consecutivo' => $evento?->consecutivo,
                    'message'     => $e->getMessage(),
                ];
            }
        }

        return [
            'exitosos' => $exitosos,
            'fallidos' => $fallidos,
        ];
    }

    private function esPasoDigitalizar(WfInstancia $instancia): bool
    {
        return $this->coincidePaso($instancia, 'digitalizar');
    }

    private function esFiltroDigitalizar(string $paso): bool
    {
        return in_array($paso, ['digitalizar', 'digitalizador'], true);
    }

    private function coincidePaso(WfInstancia $instancia, string $paso): bool
    {
        $rol = strtolower((string) optional($instancia->pasoActual)->rol_aprobador);
        $nombre = strtolower((string) optional($instancia->pasoActual)->nombre_paso);

        if (in_array($paso, ['digitalizar', 'digitalizador'], true)) {
            return $rol === 'digitalizador' || str_starts_with($nombre, 'digitalizar');
        }

        return str_starts_with($nombre, $paso) || $rol === $paso;
    }

    /**
     * Inbox: solo intervinientes del paso. Cola de digitalización: también
     * administradores y usuarios con permiso digi-evento (alcance empresa).
     */
    private function usuarioPuedeGestionarPendiente(int $userId, WfInstancia $instancia, ?string $paso): bool
    {
        if ($this->workflowNotifier->esUsuarioAutorizado($userId, $instancia)) {
            return true;
        }

        return $paso
            && $this->esPasoDigitalizar($instancia)
            && $this->usuarioPuedeDigitalizarPorPermiso($userId);
    }

    private function usuarioPuedeDigitalizarPorPermiso(int $userId): bool
    {
        $user = User::find($userId);
        if (!$user || !$user->estaActivo()) {
            return false;
        }

        if ($user->esAdministrador()) {
            return true;
        }

        return User::conPermiso('digi-evento')
            ->where('users.id', $userId)
            ->exists();
    }

    private function resolverInstanciaDeEvento(EventHoraExtra $solicitud): ?WfInstancia
    {
        if ($solicitud->wf_instancia_id) {
            $instancia = WfInstancia::with('pasoActual')->find($solicitud->wf_instancia_id);
            if ($instancia) {
                return $instancia;
            }
        }

        if ($solicitud->consecutivo) {
            $porConsecutivo = WfInstancia::with('pasoActual')
                ->where('consecutivo', $solicitud->consecutivo)
                ->whereHas('modulo', fn ($q) => $q->where('codigo', 'eventos'))
                ->first();
            if ($porConsecutivo) {
                return $porConsecutivo;
            }
        }

        return WfInstancia::with('pasoActual')
            ->where('modulo_record_id', $solicitud->id)
            ->whereHas('modulo', fn ($q) => $q->where('codigo', 'eventos'))
            ->first();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WfInstancia>  $instancias
     * @return list<int>
     */
    private function resolverIdsEventosDeInstancias($instancias): array
    {
        if ($instancias->isEmpty()) {
            return [];
        }

        $recordIds = $instancias->pluck('modulo_record_id')->filter()->unique()->values()->all();
        $instanciaIds = $instancias->pluck('id')->filter()->unique()->values()->all();
        $consecutivos = $instancias->pluck('consecutivo')->filter()->unique()->values()->all();

        return EventHoraExtra::query()
            ->where(function ($q) use ($recordIds, $instanciaIds, $consecutivos) {
                if (!empty($recordIds)) {
                    $q->orWhereIn('id', $recordIds);
                }
                if (!empty($instanciaIds)) {
                    $q->orWhereIn('wf_instancia_id', $instanciaIds);
                }
                if (!empty($consecutivos)) {
                    $q->orWhereIn('consecutivo', $consecutivos);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, WfInstancia>  $instancias
     * @param  list<int>  $eventosIds
     * @return array<int, string|null>
     */
    private function mapearPasoActualPorEvento($instancias, array $eventosIds): array
    {
        if ($instancias->isEmpty() || empty($eventosIds)) {
            return [];
        }

        $eventos = EventHoraExtra::query()
            ->whereIn('id', $eventosIds)
            ->get(['id', 'consecutivo', 'wf_instancia_id']);

        $porId = $eventos->keyBy('id');
        $porInstancia = $eventos->keyBy('wf_instancia_id');
        $porConsecutivo = $eventos->keyBy('consecutivo');
        $mapa = [];

        foreach ($instancias as $instancia) {
            $evento = $porId->get($instancia->modulo_record_id)
                ?? $porInstancia->get($instancia->id)
                ?? $porConsecutivo->get($instancia->consecutivo);

            if ($evento) {
                $mapa[(int) $evento->id] = optional($instancia->pasoActual)->nombre_paso;
            }
        }

        return $mapa;
    }

    /**
     * Motivos de rechazo parametrizados para el módulo de eventos.
     */
    public function listarMotivosRechazo(): \Illuminate\Support\Collection
    {
        return EventMotRechazo::query()
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'descriocion']);
    }

    /**
     * Rechaza el evento y finaliza el flujo.
     */
    public function rechazar(int $id, int $userId, int $idMotivoRechazo, ?string $comentario = null): EventHoraExtra
    {
        $motivoCatalogo = EventMotRechazo::query()
            ->where('id', $idMotivoRechazo)
            ->first();

        if (!$motivoCatalogo) {
            throw new \RuntimeException('El motivo de rechazo seleccionado no es válido para este módulo.');
        }

        $this->validarComentario($comentario, 'rechazar');

        $motivoFlujo = trim($motivoCatalogo->codigo . ' - ' . $motivoCatalogo->descriocion);
        $comentarioAdicional = trim((string)($comentario ?? ''));
        if ($comentarioAdicional !== '') {
            $motivoFlujo .= '. ' . $comentarioAdicional;
        }

        return DB::transaction(function () use ($id, $userId, $idMotivoRechazo, $motivoFlujo, $comentarioAdicional) {
            $solicitud = EventHoraExtra::findOrFail($id);

            if ((int) $solicitud->estado === EventoEstadoMapper::ANULADO) {
                throw new \RuntimeException('El evento fue anulado y no puede rechazarse.');
            }

            $instancia = $this->resolverInstanciaDeEvento($solicitud);
            if (!$instancia) {
                throw new \RuntimeException('El evento no tiene un flujo de aprobación asociado.');
            }

            $omitirValidacion = false;
            if ($this->esPasoDigitalizar($instancia)) {
                if (!$this->usuarioPuedeGestionarPendiente($userId, $instancia, 'digitalizar')) {
                    throw new \RuntimeException('No tiene permiso para rechazar este evento.');
                }
                $omitirValidacion = true;
            }

            if ((int) $solicitud->wf_instancia_id !== (int) $instancia->id) {
                $solicitud->wf_instancia_id = $instancia->id;
                $solicitud->save();
            }

            $instancia = $this->workflowExecutor->rechazar(
                $solicitud->wf_instancia_id,
                $userId,
                $motivoFlujo,
                $omitirValidacion
            );

            // El rechazo en Aprobar o Autorizar devuelve el evento a quien lo creó,
            // en estado Rechazado, para que pueda corregirlo.
            // El rechazo en Digitalizar finaliza el flujo.
            $solicitud->update([
                'estado'             => EventoEstadoMapper::RECHAZADO,
                'id_motivo_rechazo'  => $idMotivoRechazo,
                'coment_aprobador'   => $comentarioAdicional !== '' ? $comentarioAdicional : null,
            ]);

            return $solicitud->fresh(['motivoRechazo']);
        });
    }

    /**
     * Historial de aprobaciones del evento.
     */
    public function historial(int $id): array
    {
        $solicitud = EventHoraExtra::findOrFail($id);

        $creador = null;
        if ($solicitud->id_user_reg) {
            $usuario = \App\Models\User::query()->find($solicitud->id_user_reg);
            $creador = [
                'id' => (int) $solicitud->id_user_reg,
                'nombre' => $usuario?->name ?: ('Usuario ' . $solicitud->id_user_reg),
                'fecha' => optional($solicitud->fecha_solicitud)->format('Y-m-d H:i:s')
                    ?? ($solicitud->fecha_solicitud ? (string) $solicitud->fecha_solicitud : null),
            ];
        }

        if (!$solicitud->wf_instancia_id) {
            return ['instancia' => null, 'aprobaciones' => [], 'creador' => $creador];
        }

        $historial = $this->workflowExecutor->obtenerHistorial($solicitud->wf_instancia_id);
        $historial['creador'] = $creador;

        return $historial;
    }

    /**
     * Indica si el usuario puede aprobar el evento en su paso actual.
     */
    public function puedeAprobar(int $id, int $userId): bool
    {
        $solicitud = EventHoraExtra::find($id);

        if (!$solicitud || (int) $solicitud->estado === EventoEstadoMapper::ANULADO || !$solicitud->wf_instancia_id) {
            return false;
        }

        $instancia = WfInstancia::with('pasoActual')->find($solicitud->wf_instancia_id);

        if (!$instancia || !$instancia->estaEnProgreso()) {
            return false;
        }

        return $this->workflowNotifier->esUsuarioAutorizado($userId, $instancia);
    }

    /**
     * Indica si el usuario puede rechazar el evento en su paso actual.
     * En Digitalizar también aplica el permiso digi-evento (misma cola).
     */
    public function puedeRechazar(int $id, int $userId): bool
    {
        $solicitud = EventHoraExtra::find($id);

        if (!$solicitud || (int) $solicitud->estado === EventoEstadoMapper::ANULADO) {
            return false;
        }

        $instancia = $this->resolverInstanciaDeEvento($solicitud);

        if (!$instancia || !$instancia->estaEnProgreso()) {
            return false;
        }

        if ($this->esPasoDigitalizar($instancia)) {
            return $this->usuarioPuedeGestionarPendiente($userId, $instancia, 'digitalizar');
        }

        return $this->workflowNotifier->esUsuarioAutorizado($userId, $instancia);
    }

    public function actualizar(int $id, array $data, ?int $userId = null): EventHoraExtra
    {
        return DB::transaction(function () use ($id, $data, $userId) {
            $solicitud = EventHoraExtra::findOrFail($id);
            $anular = array_key_exists('estado', $data)
                && (int) $data['estado'] === EventoEstadoMapper::ANULADO;
            $reglas = $this->reglas->obtener();
            $corregirRechazo = !$anular && $this->rechazoDevueltoAlCreador($solicitud);

            if ($anular && !in_array((int) $solicitud->estado, $reglas['estados_anular'], true)) {
                throw new \RuntimeException('El estado actual de la solicitud no permite anularla.');
            }

            if (!$anular && !$corregirRechazo && !in_array((int) $solicitud->estado, $reglas['estados_editar'], true)) {
                throw new \RuntimeException('El estado actual de la solicitud no permite editarla.');
            }

            if (!$anular) {
                $this->validarComentario($data['descripcion'] ?? $solicitud->coment_solicitante, 'crear');
            }

            // Al corregir un rechazo, los campos configurados se conservan.
            if ($corregirRechazo) {
                $bloqueados = $reglas['campos_bloqueados_correccion'];
                if (in_array('empleado', $bloqueados, true)) {
                    unset($data['empleado_id']);
                }
                if (in_array('unidad_funcional', $bloqueados, true)) {
                    unset($data['unidad_funcional_id'], $data['unidad_funcional'], $data['id_unidad_funcional']);
                }
                if (in_array('empleado_cubre', $bloqueados, true)) {
                    unset($data['empleado_cubre_id']);
                }
            }

            if ($corregirRechazo && $userId) {
                $empresaId = $this->resolverEmpresaId((int) ($data['empleado_id'] ?? $solicitud->id_user_nov));
                if (!$this->empleadoEnUnidadesResponsable($userId, (int) ($data['empleado_id'] ?? $solicitud->id_user_nov), $empresaId)) {
                    throw new \RuntimeException('El empleado seleccionado no pertenece a sus unidades funcionales a cargo.');
                }
            }

            if (!$anular && (array_key_exists('fecha_inicial', $data) || array_key_exists('fecha_final', $data))) {
                $this->validarDuracionMinima(
                    $data['fecha_inicial'] ?? $solicitud->fecha_nov_ini,
                    $data['fecha_final'] ?? $solicitud->fecha_nov_fin
                );
                $this->validarFechasPermitidas(
                    $data['fecha_inicial'] ?? $solicitud->fecha_nov_ini,
                    $data['fecha_final'] ?? $solicitud->fecha_nov_fin
                );
            }

            if (!$anular) {
                $this->validarSolapamientoEmpleado(
                    (int) ($data['empleado_id'] ?? $solicitud->id_user_nov),
                    $data['fecha_inicial'] ?? $solicitud->fecha_nov_ini,
                    $data['fecha_final'] ?? $solicitud->fecha_nov_fin,
                    $solicitud->id
                );
                $this->validarSumaHoras(
                    (int) ($data['empleado_id'] ?? $solicitud->id_user_nov),
                    $data['fecha_inicial'] ?? $solicitud->fecha_nov_ini,
                    $data['fecha_final'] ?? $solicitud->fecha_nov_fin,
                    $solicitud->id
                );
            }

            $solicitud->update([
                'id_user_nov'         => $data['empleado_id']       ?? $solicitud->id_user_nov,
                'id_user_aprobador'   => $data['aprobador_id']      ?? $solicitud->id_user_aprobador,
                'id_unidad_funcional' => $this->resolveUnidadFuncionalId($data, $solicitud->id_unidad_funcional),
                'id_motivo_evento'    => $data['novedad_id']        ?? $solicitud->id_motivo_evento,
                'id_user_cubre'       => $data['empleado_cubre_id'] ?? $solicitud->id_user_cubre,
                'fecha_nov_ini'       => $data['fecha_inicial']     ?? $solicitud->fecha_nov_ini,
                'fecha_nov_fin'       => $data['fecha_final']       ?? $solicitud->fecha_nov_fin,
                'coment_solicitante'  => $data['descripcion']       ?? $solicitud->coment_solicitante,
                'estado'              => $anular
                    ? EventoEstadoMapper::ANULADO
                    : ($corregirRechazo ? $solicitud->estado : (array_key_exists('estado', $data) ? (int) $data['estado'] : $solicitud->estado)),
            ]);

            if ($corregirRechazo) {
                $this->reenviarEventoCorregido($solicitud->fresh(), $userId);
            }

            if ($anular && $solicitud->wf_instancia_id && $userId) {
                $instancia = WfInstancia::find($solicitud->wf_instancia_id);
                if ($instancia && $instancia->estaEnProgreso()) {
                    $this->workflowExecutor->cancelar(
                        $solicitud->wf_instancia_id,
                        $userId,
                        'Solicitud anulada por el solicitante'
                    );
                }
            }

            return $solicitud->fresh();
        });
    }

    public function eliminar(int $id): void
    {
        EventHoraExtra::findOrFail($id)->delete();
    }

    public function listarFlujosEventos(): \Illuminate\Support\Collection
    {
        $modulo = WfModulo::where('codigo', 'eventos')->first();
        if (!$modulo) {
            return collect();
        }

        return WfDefinicion::query()
            ->where('id_modulo', $modulo->id)
            ->where('estado', true)
            ->with(['pasos' => fn ($q) => $q->where('estado', true)->orderBy('orden')])
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'descripcion']);
    }

    public function obtenerConfiguracionFlujoUnidad(int $unidadFuncionalId): array
    {
        $uf = ConfigUnidadFuncional::findOrFail($unidadFuncionalId);

        $flujo = $this->resolverFlujoPorUnidad($unidadFuncionalId);
        $responsables = [];

        if ($flujo) {
            $pasoIds = $flujo->pasos->pluck('id');
            $responsables = WfAprobador::query()
                ->whereIn('id_paso', $pasoIds)
                ->where('id_unidad_funcional', $unidadFuncionalId)
                ->whereNotNull('id_user')
                ->where('estado', true)
                ->get(['id_paso', 'id_user'])
                ->groupBy('id_paso')
                ->map(fn ($items) => $items->pluck('id_user')->map(fn ($id) => (int) $id)->values()->all())
                ->all();
        }

        return [
            'unidad_funcional_id' => $unidadFuncionalId,
            'empresa_id'          => (int) $uf->id_empresa,
            'flujo_id'            => $flujo?->id,
            'responsables'        => $responsables,
        ];
    }

    public function guardarConfiguracionFlujoUnidad(
        int $unidadFuncionalId,
        int $flujoId,
        array $responsables
    ): array {
        $uf = ConfigUnidadFuncional::findOrFail($unidadFuncionalId);
        $flujo = WfDefinicion::with(['pasos' => fn ($q) => $q->where('estado', true)->orderBy('orden')])->findOrFail($flujoId);

        if ($flujo->modulo?->codigo !== 'eventos') {
            throw new \RuntimeException('El flujo seleccionado no pertenece al módulo eventos.');
        }

        return DB::transaction(function () use ($uf, $flujo, $unidadFuncionalId, $responsables) {
            $this->desactivarReglasUnidad($unidadFuncionalId);
            $this->activarReglaUnidadEnFlujo($flujo->id, $unidadFuncionalId);

            $responsablesGrouped = collect($responsables)
                ->filter(fn ($r) => !empty($r['id_paso']) && !empty($r['id_user']))
                ->groupBy(fn ($r) => (int) $r['id_paso']);

            foreach ($flujo->pasos as $paso) {
                WfAprobador::query()
                    ->where('id_paso', $paso->id)
                    ->where('id_unidad_funcional', $unidadFuncionalId)
                    ->where('estado', true)
                    ->update(['estado' => false]);

                $usersPaso = $responsablesGrouped->get((int) $paso->id, collect());
                foreach ($usersPaso as $cfg) {
                    WfAprobador::create([
                        'id_paso'              => $paso->id,
                        'tipo_aprobador'       => 'USER',
                        'id_user'              => (int) $cfg['id_user'],
                        'id_unidad_funcional'  => $unidadFuncionalId,
                        'es_suplente'          => false,
                        'estado'               => true,
                    ]);
                }
            }

            return [
                'unidad_funcional_id' => $unidadFuncionalId,
                'empresa_id'          => (int) $uf->id_empresa,
                'flujo_id'            => $flujo->id,
            ];
        });
    }

    private function resolverFlujoPorUnidad(int $unidadFuncionalId): ?WfDefinicion
    {
        $regla = WfRegla::query()
            ->where('estado', true)
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_unidad_funcional') = ?", [$unidadFuncionalId])
            ->with(['definicion' => fn ($q) => $q->with(['modulo', 'pasos' => fn ($p) => $p->where('estado', true)->orderBy('orden')])])
            ->orderBy('prioridad')
            ->first();

        if ($regla && $regla->definicion && optional($regla->definicion->modulo)->codigo === 'eventos') {
            return $regla->definicion;
        }

        $modulo = WfModulo::where('codigo', 'eventos')->first();
        if (!$modulo) {
            return null;
        }

        return WfDefinicion::query()
            ->where('id_modulo', $modulo->id)
            ->where('estado', true)
            ->whereHas('reglas', fn ($q) => $q->where('estado', true)->whereRaw("JSON_LENGTH(condiciones) = 0"))
            ->with(['pasos' => fn ($q) => $q->where('estado', true)->orderBy('orden')])
            ->orderBy('id')
            ->first();
    }

    private function desactivarReglasUnidad(int $unidadFuncionalId): void
    {
        $modulo = WfModulo::where('codigo', 'eventos')->first();
        if (!$modulo) {
            return;
        }

        $idsEventos = WfDefinicion::where('id_modulo', $modulo->id)->pluck('id');
        if ($idsEventos->isEmpty()) {
            return;
        }

        WfRegla::query()
            ->whereIn('id_definicion', $idsEventos)
            ->where('estado', true)
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_unidad_funcional') = ?", [$unidadFuncionalId])
            ->update(['estado' => false]);
    }

    private function activarReglaUnidadEnFlujo(int $flujoId, int $unidadFuncionalId): void
    {
        $existente = WfRegla::query()
            ->where('id_definicion', $flujoId)
            ->whereRaw("JSON_EXTRACT(condiciones, '$.id_unidad_funcional') = ?", [$unidadFuncionalId])
            ->first();

        if ($existente) {
            $existente->update([
                'estado' => true,
                'prioridad' => 10,
                'condiciones' => ['id_unidad_funcional' => $unidadFuncionalId],
            ]);
            return;
        }

        WfRegla::create([
            'id_definicion' => $flujoId,
            'prioridad'     => 10,
            'condiciones'   => ['id_unidad_funcional' => $unidadFuncionalId],
            'estado'        => true,
        ]);
    }

    private function resolverEmpresaId(int $empleadoId): int
    {
        $empleado = Empleado::find($empleadoId);

        if (!$empleado || !$empleado->id_empresa) {
            throw new \RuntimeException('No se pudo determinar la empresa del empleado seleccionado.');
        }

        return (int)$empleado->id_empresa;
    }

    private function resolverModuloEventosId(): int
    {
        $modulo = Modulo::query()
            ->where('estado', 1)
            ->where(function ($q) {
                $q->where('ruta', 'like', '%eventos/dashboard%')
                    ->orWhere('nombre', 'Dashboard Evento')
                    ->orWhere('codigo', 'like', '%EVENT%');
            })
            ->orderByRaw("CASE WHEN ruta LIKE '%eventos/dashboard%' THEN 0 ELSE 1 END")
            ->first();

        if (!$modulo) {
            throw new \RuntimeException('No se encontró el módulo de Dashboard Evento para generar consecutivo.');
        }

        return (int)$modulo->id;
    }

    private function resolveUnidadFuncionalId(array $data, ?int $fallback = null): ?int
    {
        $raw = $data['unidad_funcional_id'] ?? $data['unidad_funcional'] ?? null;

        if ($raw === null || $raw === '') {
            return $fallback;
        }

        return is_numeric($raw) ? (int)$raw : $fallback;
    }

    /**
     * Contexto para resolver flujo e intervinientes.
     * El flujo aplica según la UF seleccionada en el formulario, que es donde se realizará el evento.
     */
    private function construirContextoEvento(array $data, ?int $recordId = null): array
    {
        $empresaId = isset($data['empresa_id']) ? (int)$data['empresa_id'] : null;

        if (!$empresaId && !empty($data['empleado_id'])) {
            $empresaId = $this->resolverEmpresaId((int)$data['empleado_id']);
        }

        $ufEventoId = $this->resolveUnidadFuncionalId($data);
        $ufFlujoId = $this->resolverUnidadFuncionalFlujo($data, $empresaId);

        $tipoNovedad = !empty($data['novedad_id'])
            ? optional(EventNovedad::find((int)$data['novedad_id']))->codigo
            : null;

        $contexto = [
            'record_id'                  => $recordId,
            'id_empresa'                 => $empresaId,
            'id_unidad_funcional'        => $ufFlujoId,
            'id_unidad_funcional_evento' => $ufEventoId,
            'tipo_novedad'               => $tipoNovedad,
        ];

        if ($ufFlujoId) {
            $uf = ConfigUnidadFuncional::find($ufFlujoId);
            if ($uf) {
                $contexto['id_sucursal'] = $uf->id_sucursal;
                $contexto['id_sede'] = $uf->id_sede;
            }

            $grupo = WfGrupo::obtenerGrupoPorUnidadFuncional($ufFlujoId, $empresaId);
            if ($grupo) {
                $contexto['id_grupo'] = $grupo->id;
            }

            $contexto['solo_aprobadores_parametrizados'] = true;
            $contexto['modo_parametrizacion_eventos'] = $this->resolverModoParametrizacionEventos($ufFlujoId, $empresaId);
        }

        return $contexto;
    }

    /**
     * UF usada para el flujo de aprobación.
     *
     * La UF seleccionada en el formulario representa el lugar donde se realizará el evento;
     * solo se usa la UF del empleado como respaldo para contextos legacy sin ese dato.
     */
    private function resolverUnidadFuncionalFlujo(array $data, ?int $empresaId = null): ?int
    {
        $ufEvento = $this->resolveUnidadFuncionalId($data);
        if ($ufEvento) {
            return $ufEvento;
        }

        if (!empty($data['empleado_id'])) {
            $ufEmpleado = $this->resolverUnidadFuncionalEmpleado((int)$data['empleado_id'], $empresaId);
            if ($ufEmpleado) {
                return $ufEmpleado;
            }
        }

        return null;
    }

    private function resolverUnidadFuncionalEmpleado(int $empleadoId, ?int $empresaId = null): ?int
    {
        $query = ConfigUnidadFuncional::query()
            ->activas()
            ->whereHas('usuarios', fn ($q) => $q->where('config_person_tercero.id', $empleadoId));

        if ($empresaId) {
            $query->where('id_empresa', $empresaId);
        }

        return $query->orderBy('nombre')->value('id');
    }

    /** La duración debe respetar el mínimo y el máximo configurados en parámetros. */
    private function validarDuracionMinima(mixed $fechaInicial, mixed $fechaFinal): void
    {
        $ini = $this->aTimestamp($fechaInicial);
        $fin = $this->aTimestamp($fechaFinal);

        if ($ini === null || $fin === null) {
            throw new \RuntimeException('Las fechas de inicio y fin no son válidas.');
        }

        $reglas = $this->reglas->obtener();
        $minutos = (int) round(($fin - $ini) / 60);

        if ($minutos < (int) $reglas['duracion_minima_minutos']) {
            throw new \RuntimeException(
                'La fecha de fin debe ser al menos ' . $reglas['duracion_minima_minutos'] . ' minutos posterior a la de inicio.'
            );
        }

        if ($reglas['duracion_maxima_horas'] !== null && ($minutos / 60) > (float) $reglas['duracion_maxima_horas'] + 1e-9) {
            throw new \RuntimeException(
                'La duración del evento no puede superar ' . $reglas['duracion_maxima_horas'] . ' horas.'
            );
        }
    }

    private function validarFechasPermitidas(mixed $fechaInicial, mixed $fechaFinal): void
    {
        $reglas = $this->reglas->obtener();
        $hoy = now()->startOfDay();

        foreach ([$fechaInicial, $fechaFinal] as $fecha) {
            $ts = $this->aTimestamp($fecha);
            if ($ts === null) {
                continue;
            }
            $dia = \Carbon\Carbon::createFromTimestamp($ts)->startOfDay();

            if (!$reglas['permitir_fechas_pasadas'] && $dia->lt($hoy)) {
                throw new \RuntimeException('No se permiten fechas anteriores a hoy.');
            }
            if (!$reglas['permitir_fechas_futuras'] && $dia->gt($hoy)) {
                throw new \RuntimeException('No se permiten fechas posteriores a hoy.');
            }
            if ($reglas['dias_atras'] !== null && $dia->lt($hoy->copy()->subDays((int) $reglas['dias_atras']))) {
                throw new \RuntimeException('La fecha no puede ser anterior a ' . $reglas['dias_atras'] . ' días.');
            }
            if ($reglas['dias_adelante'] !== null && $dia->gt($hoy->copy()->addDays((int) $reglas['dias_adelante']))) {
                throw new \RuntimeException('La fecha no puede ser posterior a ' . $reglas['dias_adelante'] . ' días.');
            }
        }
    }

    private function validarComentario(mixed $comentario, string $accion): void
    {
        $reglas = $this->reglas->obtener();
        $clave = match ($accion) {
            'crear' => 'comentario_obligatorio_crear',
            'aprobar' => 'comentario_obligatorio_aprobar',
            default => 'comentario_obligatorio_rechazar',
        };

        if ($reglas[$clave] && trim((string) $comentario) === '') {
            $texto = match ($accion) {
                'crear' => 'La descripción o comentario es obligatorio.',
                'aprobar' => 'El comentario es obligatorio al aprobar o autorizar.',
                default => 'El comentario es obligatorio al rechazar.',
            };
            throw new \RuntimeException($texto);
        }
    }

    private function validarSumaHoras(int $empleadoId, mixed $fechaInicial, mixed $fechaFinal, ?int $excluirId = null): void
    {
        $tope = $this->reglas->obtener()['suma_horas_maxima'];
        if ($tope === null) {
            return;
        }

        $ini = $this->aTimestamp($fechaInicial);
        $fin = $this->aTimestamp($fechaFinal);
        if ($ini === null || $fin === null) {
            return;
        }

        $diaIni = date('Y-m-d 00:00:00', $ini);
        $diaFin = date('Y-m-d 23:59:59', $ini);
        $query = EventHoraExtra::query()
            ->where('id_user_nov', $empleadoId)
            ->whereNotIn('estado', [EventoEstadoMapper::RECHAZADO, EventoEstadoMapper::ANULADO])
            ->where('fecha_nov_ini', '<=', $diaFin)
            ->where('fecha_nov_fin', '>=', $diaIni);

        if ($excluirId) {
            $query->where('id', '!=', $excluirId);
        }

        $horas = ($fin - $ini) / 3600;
        foreach ($query->get(['fecha_nov_ini', 'fecha_nov_fin']) as $evento) {
            $horas += max(0, ($this->aTimestamp($evento->fecha_nov_fin) - $this->aTimestamp($evento->fecha_nov_ini)) / 3600);
        }

        if ($horas > (float) $tope + 1e-9) {
            throw new \RuntimeException(
                'La suma de horas del empleado en el día supera el máximo de ' . $tope . ' horas.'
            );
        }
    }

    private function estadosCruce(): array
    {
        $reglas = $this->reglas->obtener();
        return $reglas['cruce_activo'] ? $reglas['cruce_estados'] : [];
    }

    public function buscarConflictoSolapamiento(
        int $empleadoId,
        mixed $fechaInicial,
        mixed $fechaFinal,
        ?int $excluirId = null
    ): ?EventHoraExtra {
        $ini = $this->aTimestamp($fechaInicial);
        $fin = $this->aTimestamp($fechaFinal);
        if ($ini === null || $fin === null) {
            return null;
        }

        $estados = $this->estadosCruce();
        if (!$estados) {
            return null;
        }

        $query = EventHoraExtra::query()
            ->with(['empleado:id,nombre,numero_identificacion'])
            ->where('id_user_nov', $empleadoId)
            ->whereIn('estado', $estados)
            ->where('fecha_nov_ini', '<', date('Y-m-d H:i:s', $fin))
            ->where('fecha_nov_fin', '>', date('Y-m-d H:i:s', $ini));

        if ($excluirId) {
            $query->where('id', '!=', $excluirId);
        }

        return $query->orderBy('fecha_nov_ini')->first();
    }

    private function validarSolapamientoEmpleado(
        int $empleadoId,
        mixed $fechaInicial,
        mixed $fechaFinal,
        ?int $excluirId = null
    ): void {
        $conflicto = $this->buscarConflictoSolapamiento($empleadoId, $fechaInicial, $fechaFinal, $excluirId);
        if (!$conflicto) {
            return;
        }

        $nombre = $conflicto->empleado->nombre ?? "Empleado #{$empleadoId}";
        $doc = $conflicto->empleado->numero_identificacion ?? null;
        $quien = $doc ? "{$doc} - {$nombre}" : $nombre;
        $iniFmt = $conflicto->fecha_nov_ini instanceof \DateTimeInterface
            ? $conflicto->fecha_nov_ini->format('d/m/Y H:i')
            : (string) $conflicto->fecha_nov_ini;
        $finFmt = $conflicto->fecha_nov_fin instanceof \DateTimeInterface
            ? $conflicto->fecha_nov_fin->format('d/m/Y H:i')
            : (string) $conflicto->fecha_nov_fin;

        throw new \RuntimeException(
            "{$quien} ya tiene el evento {$conflicto->consecutivo} ({$iniFmt} – {$finFmt}) que se cruza con el rango seleccionado."
        );
    }

    private function querySolicitudesBase()
    {
        return EventHoraExtra::with([
            'empleado:id,nombre,numero_identificacion,id_empresa',
            'aprobador:id,nombre',
            'empleadoCubre:id,nombre,numero_identificacion',
            'novedad:id,codigo,descripcion',
            'motivoRechazo:id,codigo,descriocion',
        ])->leftJoin('config_unidades_funcionales as uf', 'uf.id', '=', 'event_horas_extra.id_unidad_funcional')
          ->select(
              'event_horas_extra.*',
              'uf.nombre as unidad_funcional',
              'uf.codigo as unidad_funcional_codigo',
              'uf.id_empresa as empresa_id'
          );
    }

    private function aplicarFiltrosListado($query, array $filters): void
    {
        if (!empty($filters['estado'])) {
            $query->where('event_horas_extra.estado', $filters['estado']);
        }

        if (!empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            if ($term !== '') {
                $query->where(function ($q) use ($term) {
                    $q->where('event_horas_extra.consecutivo', 'like', "%{$term}%")
                      ->orWhere('uf.nombre', 'like', "%{$term}%")
                      ->orWhere('uf.codigo', 'like', "%{$term}%")
                      ->orWhereHas('empleado', function ($sub) use ($term) {
                          $sub->where('nombre', 'like', "%{$term}%")
                              ->orWhere('numero_identificacion', 'like', "%{$term}%");
                      });
                });
            }
        }
    }

    private function aTimestamp(mixed $valor): ?int
    {
        if ($valor instanceof \DateTimeInterface) {
            return $valor->getTimestamp();
        }

        if (is_string($valor) && trim($valor) !== '') {
            $ts = strtotime($valor);
            return $ts === false ? null : $ts;
        }

        return null;
    }

    /**
     * El rechazo hecho en Aprobar o Autorizar queda devuelto a quien creó el evento.
     * El rechazo hecho en Digitalizar cierra el flujo y no se puede corregir.
     */
    private function rechazoDevueltoAlCreador(EventHoraExtra $evento): bool
    {
        if ((int) $evento->estado !== EventoEstadoMapper::RECHAZADO) {
            return false;
        }

        $reglas = $this->reglas->obtener();
        if (!$reglas['permitir_corregir_rechazo']) {
            return false;
        }

        $instancia = $this->resolverInstanciaDeEvento($evento);
        if (!$instancia || !$instancia->estaRechazado() || !$instancia->pasoActual) {
            return false;
        }

        $rol = strtolower((string) $instancia->pasoActual->rol_aprobador);
        $nombre = strtolower((string) $instancia->pasoActual->nombre_paso);

        if ($rol === 'digitalizador' || str_starts_with($nombre, 'digitalizar')) {
            return (bool) $reglas['rechazo_devuelve_digitalizar'];
        }
        if ($rol === 'autorizador' || str_starts_with($nombre, 'autorizar')) {
            return (bool) $reglas['rechazo_devuelve_autorizar'];
        }
        if ($rol === 'aprobador' || str_starts_with($nombre, 'aprobar')) {
            return (bool) $reglas['rechazo_devuelve_aprobar'];
        }

        return false;
    }

    /**
     * Al corregir un evento rechazado, el flujo vuelve a empezar en el primer paso
     * y recorre de nuevo aprobación, autorización y digitalización.
     */
    private function reenviarEventoCorregido(EventHoraExtra $solicitud, ?int $userId): void
    {
        $empresaId = $this->resolverEmpresaId((int) $solicitud->id_user_nov);
        $contexto = $this->construirContextoEvento([
            'empleado_id'         => $solicitud->id_user_nov,
            'unidad_funcional_id' => $solicitud->id_unidad_funcional,
            'novedad_id'          => $solicitud->id_motivo_evento,
            'empresa_id'          => $empresaId,
        ], $solicitud->id);

        $validacion = $this->validarParametrizacionEventos($contexto);

        // Si la UF tiene una regla propia sin responsables activos, pero pertenece
        // a un grupo WF con responsables, el reenvío usa los responsables del grupo.
        if (!$validacion['ok'] && !empty($contexto['id_grupo'])) {
            $contextoGrupo = $contexto;
            $contextoGrupo['modo_parametrizacion_eventos'] = 'grupo';
            $validacionGrupo = $this->validarParametrizacionEventos($contextoGrupo);
            if ($validacionGrupo['ok']) {
                $contexto = $contextoGrupo;
                $validacion = $validacionGrupo;
            }
        }

        $instancia = $this->resolverInstanciaDeEvento($solicitud);

        if ($validacion['ok']) {
            /** @var WfDefinicion $flujo */
            $flujo = $validacion['flujo'];
        } elseif ($instancia?->id_definicion) {
            $flujo = WfDefinicion::find($instancia->id_definicion);
        } else {
            throw new \RuntimeException($validacion['mensaje']);
        }

        if (!$flujo) {
            throw new \RuntimeException(self::MSG_UF_NO_PARAMETRIZADA);
        }

        $primerPaso = WfPaso::query()
            ->where('id_definicion', $flujo->id)
            ->where('estado', true)
            ->orderBy('orden')
            ->first();

        if (!$primerPaso) {
            throw new \RuntimeException(self::MSG_UF_NO_PARAMETRIZADA);
        }

        $solicitanteId = $userId ?: (int) $solicitud->id_user_reg;

        if ($instancia) {
            $instancia->update([
                'id_definicion'   => $flujo->id,
                'id_modulo'       => $flujo->id_modulo,
                'contexto'        => $contexto,
                'id_paso_actual'  => $primerPaso->id,
                'estado'          => WfInstancia::ESTADO_EN_PROGRESO,
                'fecha_rechazado' => null,
                'fecha_completado'=> null,
                'solicitante_id'  => $instancia->solicitante_id ?: $solicitanteId,
            ]);
        } else {
            $instancia = $this->workflowExecutor->iniciarFlujo(
                $flujo,
                $solicitanteId,
                $contexto,
                $solicitud->consecutivo
            );
        }

        WfAprobacion::create([
            'id_instancia' => $instancia->id,
            'id_paso'      => $primerPaso->id,
            'id_user'      => $solicitanteId,
            'accion'       => WfAprobacion::ACCION_OBSERVACION,
            'comentario'   => 'Evento corregido por quien lo creó y enviado nuevamente al flujo.',
            'fecha_accion' => now(),
        ]);

        $instancia = $instancia->fresh(['pasoActual']);
        $intervinientes = $this->workflowNotifier->resolverAprobadores($instancia);

        $solicitud->update([
            'wf_instancia_id'   => $instancia->id,
            'estado'            => EventoEstadoMapper::desdeInstancia($instancia),
            'id_user_aprobador' => $this->workflowNotifier->primerEmpleadoIdIntervinientes($intervinientes),
            'id_motivo_rechazo' => null,
            'coment_aprobador'  => '',
            'fecha_aprobacion'  => null,
            'fecha_autorizacion'=> null,
        ]);

        $this->workflowNotifier->notificarAprobador($instancia);
    }

    private function enriquecerEventoConIntervinientes(EventHoraExtra $evento): EventHoraExtra
    {
        $evento->paso_actual = null;
        $evento->aprobador_pendiente = null;
        $evento->puede_corregir = $this->rechazoDevueltoAlCreador($evento);

        if (!$evento->wf_instancia_id) {
            return $evento;
        }

        $instancia = WfInstancia::with('pasoActual')->find($evento->wf_instancia_id);

        if (!$instancia || !$instancia->pasoActual) {
            return $evento;
        }

        $intervinientes = $this->workflowNotifier->resolverAprobadores($instancia);
        $nombres = $this->workflowNotifier->nombresIntervinientes($intervinientes);

        $evento->paso_actual = $instancia->pasoActual->nombre_paso;
        $evento->aprobador_pendiente = $nombres ?: null;

        if ($nombres) {
            $evento->setRelation('aprobador', (object)['id' => null, 'nombre' => $nombres]);
        }

        return $evento;
    }
}
