<?php

namespace App\Services\TalentoHumano;

use App\Models\User;
use App\Services\PermissionCacheService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class EventoReporteService
{
    public const PERMISO_CREADO = 'evento-reporte-creado';
    public const PERMISO_SUCURSAL = 'evento-reporte-sucursal';
    public const PERMISO_SEDE = 'evento-reporte-sede';
    public const PERMISO_GLOBAL = 'evento-reporte-global';

    private const ESTADOS = [
        1 => 'Registrado',
        2 => 'Aprobado',
        3 => 'Autorizado',
        4 => 'Rechazado',
        5 => 'Digitalizado',
        6 => 'Anulado',
    ];

    private const MESES = [
        1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
        5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
        9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
    ];

    public function __construct(private readonly PermissionCacheService $permisos)
    {
    }

    public function generar(User $user, array $filters): array
    {
        $desde = Carbon::createFromFormat('Y-m-d', substr((string) $filters['fecha_desde'], 0, 10))->startOfDay();
        $hasta = Carbon::createFromFormat('Y-m-d', substr((string) $filters['fecha_hasta'], 0, 10))->endOfDay();

        if ($desde->gt($hasta)) {
            throw new \RuntimeException('La fecha desde no puede ser posterior a la fecha hasta.');
        }

        $alcance = $this->resolverAlcance($user);
        $query = $this->consultaBase()
            ->whereBetween('e.fecha_nov_ini', [$desde->format('Y-m-d H:i:s'), $hasta->format('Y-m-d H:i:s')]);

        $this->aplicarAlcance($query, $user, $alcance);

        $opciones = $this->opciones((clone $query)->get()->map(fn ($fila) => [
            'empresa_id' => $fila->empresa_id ? (int) $fila->empresa_id : null,
            'empresa' => $fila->empresa ?? '',
            'sucursal_id' => $fila->sucursal_id ? (int) $fila->sucursal_id : null,
            'sucursal' => $fila->sucursal ?? '',
            'sede_id' => $fila->sede_id ? (int) $fila->sede_id : null,
            'sede' => $fila->sede ?? '',
        ]));

        if (!empty($filters['empresa_id'])) {
            $query->where('uf.id_empresa', (int) $filters['empresa_id']);
        }
        if (!empty($filters['sucursal_id'])) {
            $query->where('uf.id_sucursal', (int) $filters['sucursal_id']);
        }
        if (!empty($filters['sede_id'])) {
            $query->where('uf.id_sede', (int) $filters['sede_id']);
        }
        if (!empty($filters['estado'])) {
            $query->where('e.estado', (int) $filters['estado']);
        }

        $filas = $query->orderBy('e.fecha_nov_ini')->orderBy('e.id')->get();
        $historial = $this->historialPorInstancia($filas->pluck('wf_instancia_id')->filter()->unique()->values()->all());

        $detalle = $filas->map(fn ($fila) => $this->mapearFila($fila, $historial))->values();

        return [
            'alcance' => $alcance,
            'fecha_desde' => $desde->format('Y-m-d'),
            'fecha_hasta' => $hasta->format('Y-m-d'),
            'resumen' => $this->resumen($detalle),
            'mensual' => $this->mensual($detalle, $desde, $hasta),
            'por_ubicacion' => $this->porUbicacion($detalle),
            'opciones' => $opciones,
            'detalle' => $detalle,
        ];
    }

    public function resolverAlcance(User $user): array
    {
        if ($this->permisos->hasPermission($user, self::PERMISO_GLOBAL)) {
            return ['tipo' => 'global', 'etiqueta' => 'Todos los eventos'];
        }
        if ($this->permisos->hasPermission($user, self::PERMISO_SUCURSAL)) {
            return ['tipo' => 'sucursal', 'etiqueta' => 'Total por sucursal'];
        }
        if ($this->permisos->hasPermission($user, self::PERMISO_SEDE)) {
            return ['tipo' => 'sede', 'etiqueta' => 'Total por sede'];
        }

        return ['tipo' => 'creado', 'etiqueta' => 'Eventos creados por usted'];
    }

    private function consultaBase()
    {
        return DB::table('event_horas_extra as e')
            ->leftJoin('config_unidades_funcionales as uf', 'uf.id', '=', 'e.id_unidad_funcional')
            ->leftJoin('config_ubi_sucursales as suc', 'suc.id', '=', 'uf.id_sucursal')
            ->leftJoin('config_ubi_sede as sede', 'sede.id', '=', 'uf.id_sede')
            ->leftJoin('ent_empresas as emp', 'emp.id', '=', 'uf.id_empresa')
            ->leftJoin('config_person_tercero as empleado', 'empleado.id', '=', 'e.id_user_nov')
            ->leftJoin('config_cargo as cargo', 'cargo.id_cargo', '=', 'empleado.id_cargo')
            ->leftJoin('config_person_tercero as cubre', 'cubre.id', '=', 'e.id_user_cubre')
            ->leftJoin('event_novedades as nov', 'nov.id', '=', 'e.id_motivo_evento')
            ->leftJoin('envet_mot_rechazo as mot', 'mot.id', '=', 'e.id_motivo_rechazo')
            ->leftJoin('users as creador', 'creador.id', '=', 'e.id_user_reg')
            ->select([
                'e.*',
                'uf.codigo as unidad_codigo',
                'uf.nombre as unidad_nombre',
                'uf.id_empresa as empresa_id',
                'uf.id_sucursal as sucursal_id',
                'uf.id_sede as sede_id',
                'suc.nombre as sucursal',
                'sede.nombre as sede',
                'emp.nombre as empresa',
                'empleado.nombre as empleado',
                'empleado.numero_identificacion as cedula',
                'cargo.nombre_cargo as cargo',
                'cubre.nombre as empleado_cubre',
                'nov.codigo as novedad_codigo',
                'nov.descripcion as novedad',
                'mot.codigo as motivo_codigo',
                'mot.descriocion as motivo_descripcion',
                'creador.name as solicita',
            ]);
    }

    private function aplicarAlcance($query, User $user, array $alcance): void
    {
        if ($alcance['tipo'] === 'global') {
            return;
        }

        if ($alcance['tipo'] === 'creado') {
            $query->where('e.id_user_reg', $user->id);
            return;
        }

        $ubicacion = $this->ubicacionUsuario($user);

        if ($alcance['tipo'] === 'sucursal') {
            if (empty($ubicacion['sucursales'])) {
                $query->whereRaw('1 = 0');
                return;
            }
            $query->whereIn('uf.id_sucursal', $ubicacion['sucursales']);
            return;
        }

        if (empty($ubicacion['sedes'])) {
            $query->whereRaw('1 = 0');
            return;
        }
        $query->whereIn('uf.id_sede', $ubicacion['sedes']);
    }

    /**
     * Sucursales y sedes del usuario: las asignadas en su cuenta y las de las
     * unidades funcionales de las que es responsable.
     */
    private function ubicacionUsuario(User $user): array
    {
        $personas = DB::table('config_person_tercero')->where('id_user', $user->id)->pluck('id')->all();

        $unidades = DB::table('config_unidades_fun_responsable as r')
            ->join('config_unidades_funcionales as uf', 'uf.id', '=', 'r.id_unidad_funcional')
            ->where(function ($q) use ($user, $personas) {
                $q->where('r.id_user', $user->id);
                if ($personas) {
                    $q->orWhereIn('r.id_person', $personas);
                }
            })
            ->get(['uf.id_sucursal', 'uf.id_sede']);

        $sucursales = $unidades->pluck('id_sucursal')->filter()->map(fn ($id) => (int) $id)->all();
        $sedes = $unidades->pluck('id_sede')->filter()->map(fn ($id) => (int) $id)->all();

        if ($user->id_sucursal) {
            $sucursales[] = (int) $user->id_sucursal;
        }
        if ($user->id_sede) {
            $sedes[] = (int) $user->id_sede;
        }

        // La sede pertenece a una sucursal: completar la sucursal de cada sede.
        if ($sedes) {
            $sucursales = array_merge(
                $sucursales,
                DB::table('config_ubi_sede')->whereIn('id', $sedes)->pluck('id_Sucursal')->filter()->map(fn ($id) => (int) $id)->all()
            );
        }

        return [
            'sucursales' => array_values(array_unique($sucursales)),
            'sedes' => array_values(array_unique($sedes)),
        ];
    }

    private function historialPorInstancia(array $instancias): array
    {
        if (!$instancias) {
            return [];
        }

        $acciones = DB::table('wf_aprobaciones as a')
            ->leftJoin('wf_pasos as p', 'p.id', '=', 'a.id_paso')
            ->leftJoin('users as u', 'u.id', '=', 'a.id_user')
            ->whereIn('a.id_instancia', $instancias)
            ->where('a.accion', 'aprobado')
            ->orderBy('a.fecha_accion')
            ->orderBy('a.id')
            ->get(['a.id_instancia', 'a.fecha_accion', 'p.nombre_paso', 'p.rol_aprobador', 'u.name']);

        $mapa = [];
        foreach ($acciones as $accion) {
            $texto = strtolower(($accion->rol_aprobador ?? '') . ' ' . ($accion->nombre_paso ?? ''));
            $tipo = null;
            if (str_contains($texto, 'autoriz')) {
                $tipo = 'autorizador';
            } elseif (str_contains($texto, 'digital')) {
                $tipo = 'digitalizador';
            } elseif (str_contains($texto, 'aprob')) {
                $tipo = 'aprobador';
            }
            if ($tipo) {
                $mapa[$accion->id_instancia][$tipo] = [
                    'nombre' => $accion->name,
                    'fecha' => $accion->fecha_accion,
                ];
            }
        }

        return $mapa;
    }

    private function mapearFila(object $fila, array $historial): array
    {
        $flujo = $historial[$fila->wf_instancia_id] ?? [];
        $unidad = trim(($fila->unidad_codigo ? $fila->unidad_codigo . ' - ' : '') . ($fila->unidad_nombre ?? ''));
        $novedad = trim(($fila->novedad_codigo ? $fila->novedad_codigo . ' - ' : '') . ($fila->novedad ?? ''));
        $motivo = '';
        if ($fila->id_motivo_rechazo) {
            $motivo = trim(($fila->motivo_codigo ? $fila->motivo_codigo . ' - ' : '') . ($fila->motivo_descripcion ?? ''));
        }

        $observaciones = array_filter([
            trim((string) $fila->coment_aprobador),
            trim((string) $fila->coment_autorizador),
            trim((string) $fila->coment_digitalizador),
        ], fn ($v) => $v !== '');

        $estado = (int) $fila->estado;
        $inicio = $fila->fecha_nov_ini ? Carbon::parse($fila->fecha_nov_ini) : null;

        return [
            'id' => (int) $fila->id,
            'sucursal' => $fila->sucursal ?? '',
            'sede' => $fila->sede ?? '',
            'empresa' => $fila->empresa ?? '',
            'empresa_id' => $fila->empresa_id ? (int) $fila->empresa_id : null,
            'sucursal_id' => $fila->sucursal_id ? (int) $fila->sucursal_id : null,
            'sede_id' => $fila->sede_id ? (int) $fila->sede_id : null,
            'fecha_solicitud' => $this->fecha($fila->fecha_solicitud),
            'consecutivo' => (string) $fila->consecutivo,
            'solicita' => $fila->solicita ?? '',
            'estado_codigo' => $estado,
            'estado' => self::ESTADOS[$estado] ?? (string) $estado,
            'unidad_funcional' => $unidad,
            'empleado' => $fila->empleado ?? '',
            'cedula' => (string) ($fila->cedula ?? ''),
            'cargo' => $fila->cargo ?? '',
            'inicio' => $this->fecha($fila->fecha_nov_ini),
            'fin' => $this->fecha($fila->fecha_nov_fin),
            'mes' => $inicio ? $inicio->format('Y-m') : null,
            'total_horas' => $this->horas($fila->fecha_nov_ini, $fila->fecha_nov_fin),
            'tipo_novedad' => $novedad,
            'empleado_cubre' => $fila->empleado_cubre ?? '',
            'justificacion' => (string) ($fila->coment_solicitante ?? ''),
            'aprobador' => $flujo['aprobador']['nombre'] ?? '',
            'fecha_aprobacion' => $this->fecha($flujo['aprobador']['fecha'] ?? $fila->fecha_aprobacion),
            'autorizador' => $flujo['autorizador']['nombre'] ?? '',
            'fecha_autorizacion' => $this->fecha($flujo['autorizador']['fecha'] ?? $fila->fecha_autorizacion),
            'observacion' => implode(' | ', array_unique($observaciones)),
            'fecha_digitacion' => $this->fecha($fila->fecha_digitalizacion),
            'digitalizo' => $flujo['digitalizador']['nombre'] ?? '',
            'motivo_rechazo' => $estado === 4 || $motivo !== '' ? $motivo : '',
        ];
    }

    private function fecha(?string $valor): string
    {
        if (!$valor) {
            return '';
        }
        try {
            return Carbon::parse($valor)->format('d/m/Y H:i');
        } catch (\Throwable) {
            return (string) $valor;
        }
    }

    /** Desde 0.55 h se redondea a la hora siguiente, igual que en las bandejas de eventos. */
    private function horas(?string $inicio, ?string $fin): float
    {
        if (!$inicio || !$fin) {
            return 0;
        }
        $minutos = (int) round((Carbon::parse($fin)->getTimestamp() - Carbon::parse($inicio)->getTimestamp()) / 60);
        if ($minutos <= 0) {
            return 0;
        }
        $horas = intdiv($minutos, 60);
        $resto = $minutos % 60;
        $umbral = app(EventoParametroReglaService::class)->obtener()['redondeo_desde'];
        if ($resto / 60 >= (float) $umbral - 1e-9) {
            return $horas + 1;
        }
        return round($horas + $resto / 60, 2);
    }

    private function contarEstados(iterable $filas): array
    {
        $conteo = [
            'total' => 0,
            'horas' => 0,
            'registrados' => 0,
            'aprobados' => 0,
            'autorizados' => 0,
            'rechazados' => 0,
            'digitalizados' => 0,
            'anulados' => 0,
        ];
        $claves = [1 => 'registrados', 2 => 'aprobados', 3 => 'autorizados', 4 => 'rechazados', 5 => 'digitalizados', 6 => 'anulados'];
        foreach ($filas as $fila) {
            $conteo['total']++;
            $conteo['horas'] += $fila['total_horas'];
            if (isset($claves[$fila['estado_codigo']])) {
                $conteo[$claves[$fila['estado_codigo']]]++;
            }
        }
        $conteo['horas'] = round($conteo['horas'], 2);
        return $conteo;
    }

    private function resumen($detalle): array
    {
        return $this->contarEstados($detalle);
    }

    private function mensual($detalle, Carbon $desde, Carbon $hasta): array
    {
        $grupos = $detalle->groupBy('mes');
        $resultado = [];
        $cursor = $desde->copy()->startOfMonth();
        $fin = $hasta->copy()->startOfMonth();
        $meses = 0;
        while ($cursor->lte($fin) && $meses < 120) {
            $clave = $cursor->format('Y-m');
            $resultado[] = array_merge(
                ['mes' => $clave, 'etiqueta' => self::MESES[(int) $cursor->month] . ' ' . $cursor->year],
                $this->contarEstados($grupos->get($clave, collect()))
            );
            $cursor->addMonth();
            $meses++;
        }
        return $resultado;
    }

    private function porUbicacion($detalle): array
    {
        return $detalle
            ->groupBy(fn ($fila) => ($fila['sucursal'] ?: 'Sin sucursal') . '||' . ($fila['sede'] ?: 'Sin sede'))
            ->map(function ($filas, $clave) {
                [$sucursal, $sede] = explode('||', $clave);
                return array_merge(['sucursal' => $sucursal, 'sede' => $sede], $this->contarEstados($filas));
            })
            ->sortBy([['sucursal', 'asc'], ['sede', 'asc']])
            ->values()
            ->all();
    }

    private function opciones($detalle): array
    {
        $unicos = function (string $id, string $nombre) use ($detalle) {
            return $detalle->filter(fn ($f) => $f[$id] !== null)
                ->mapWithKeys(fn ($f) => [$f[$id] => ['id' => $f[$id], 'nombre' => $f[$nombre] ?: 'Sin nombre']])
                ->sortBy('nombre')
                ->values()
                ->all();
        };

        return [
            'empresas' => $unicos('empresa_id', 'empresa'),
            'sucursales' => $unicos('sucursal_id', 'sucursal'),
            'sedes' => $unicos('sede_id', 'sede'),
        ];
    }
}
