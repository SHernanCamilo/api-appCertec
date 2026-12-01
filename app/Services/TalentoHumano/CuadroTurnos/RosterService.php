<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivo;
use App\Models\TalentoHumano\CuadroTurnos\ParametroJornada;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Vista de equipo (roster): toda la unidad funcional en un mes, en una sola consulta.
 *
 * Devuelve personas x dias con el turno de cada celda, los totales de horas por categoria
 * (misma clasificacion que el calendario individual), la cobertura diaria y la jornada vigente.
 */
class RosterService
{
    public function __construct(private CalculoHorasService $calculo)
    {
    }

    public function obtener(int $idCuadro): array
    {
        $cuadro = CtCuadro::with('grupo')->findOrFail($idCuadro);
        $idUnidad = $cuadro->id_unidad_funcional ?? $cuadro->grupo?->id_unidad_funcional;

        $inicio = Carbon::create((int) $cuadro->anio, (int) $cuadro->mes, 1)->startOfDay();
        $fin = $inicio->copy()->endOfMonth();
        $desde = $inicio->toDateString();
        $hasta = $fin->toDateString();

        $idEmpresa = $idUnidad ? DB::table('config_unidades_funcionales')->where('id', $idUnidad)->value('id_empresa') : null;
        $idEmpresa = $idEmpresa ? (int) $idEmpresa : null;

        $personas = $this->personasDeLaUnidad((int) $idUnidad);
        $ids = $personas->pluck('id')->all();

        $festivosFlip = $this->calculo->festivosEnRango($desde, $hasta);
        $festivos = CtFestivo::activos()->whereBetween('fecha', [$desde, $hasta])->pluck('nombre', 'fecha')
            ->mapWithKeys(fn ($nombre, $fecha) => [substr((string) $fecha, 0, 10) => $nombre]);

        $param = ParametroJornada::vigenteEn($hasta, $idEmpresa);

        // Todas las asignaciones del mes de estas personas (igual que el calendario individual).
        $asignaciones = $ids
            ? CtAsignacion::with('plantilla')
                ->whereIn('id_empleado', $ids)
                ->whereBetween('fecha', [$desde, $hasta])
                ->orderBy('fecha')
                ->get()
                ->groupBy('id_empleado')
            : collect();

        $dias = $this->dias($inicio, $fin, $festivos);
        $cobertura = array_fill_keys(array_column($dias, 'fecha'), 0);

        $filas = [];
        foreach ($personas as $p) {
            $turnos = [];
            $tot = ['normales' => 0.0, 'nocturnas' => 0.0, 'festivas' => 0.0, 'festivas_nocturnas' => 0.0];
            $porSemana = [];
            $trabajados = 0;
            $descansos = 0;

            foreach ($asignaciones->get($p->id, collect()) as $a) {
                $fecha = Carbon::parse($a->fecha)->toDateString();
                $rangos = $a->es_descanso ? [] : $a->getRangos();

                $turnos[$fecha] = [
                    'id'             => $a->id,
                    'fecha'          => $fecha,
                    'es_descanso'    => (bool) $a->es_descanso,
                    'hora_inicio'    => $a->getHoraInicio(),
                    'hora_fin'       => $a->getHoraFin(),
                    'hora_inicio_2'  => $a->getHoraInicio2(),
                    'hora_fin_2'     => $a->getHoraFin2(),
                    'rangos'         => $rangos,
                    'plantilla'      => $a->plantilla ? [
                        'id' => $a->plantilla->id, 'codigo' => $a->plantilla->codigo,
                        'nombre' => $a->plantilla->nombre, 'color_hex' => $a->plantilla->color_hex ?? '#6366f1',
                    ] : null,
                    'observacion'    => $a->observacion,
                ];

                if ($a->es_descanso || !$rangos) {
                    $descansos += $a->es_descanso ? 1 : 0;
                    continue;
                }

                $trabajados++;
                $cobertura[$fecha] = ($cobertura[$fecha] ?? 0) + 1;

                $h = $this->calculo->clasificarTurno($rangos, $fecha, $festivosFlip, $idEmpresa);
                foreach ($tot as $k => $_) {
                    $tot[$k] += $h[$k];
                }

                $lunes = Carbon::parse($fecha)->startOfWeek(Carbon::MONDAY)->toDateString();
                $porSemana[$lunes] = ($porSemana[$lunes] ?? 0) + $h['total'];
            }

            $total = array_sum($tot);
            $semanaMax = (float) $param->horas_max_semana;

            $filas[] = [
                'id'              => (int) $p->id,
                'nombre'          => $p->nombre,
                'documento'       => $p->numero_identificacion,
                'cargo'           => $p->cargo,
                'tipo'            => $p->tipo,
                'es_responsable'  => (bool) $p->es_responsable,
                'turnos'          => $turnos,
                'dias_trabajados' => $trabajados,
                'descansos'       => $descansos,
                'totales'         => [
                    'total'              => round($total, 2),
                    'normales'           => round($tot['normales'], 2),
                    'nocturnas'          => round($tot['nocturnas'], 2),
                    'festivas'           => round($tot['festivas'], 2),
                    'festivas_nocturnas' => round($tot['festivas_nocturnas'], 2),
                ],
                // Semanas (lunes a domingo) que superan la jornada semanal ordinaria vigente.
                'semanas_exceso'  => collect($porSemana)
                    ->filter(fn ($h) => $h > $semanaMax)
                    ->map(fn ($h, $lunes) => ['semana' => $lunes, 'horas' => round($h, 2)])
                    ->values()->all(),
            ];
        }

        return [
            'cuadro' => [
                'id' => $cuadro->id, 'estado' => $cuadro->estado, 'anio' => (int) $cuadro->anio, 'mes' => (int) $cuadro->mes,
                'id_unidad_funcional' => $idUnidad ? (int) $idUnidad : null,
            ],
            'dias'      => $dias,
            'personas'  => $filas,
            'cobertura' => $cobertura,
            'jornada'   => [
                'horas_max_dia'           => (float) $param->horas_max_dia,
                'horas_max_semana'        => (float) $param->horas_max_semana,
                'horas_max_mes'           => $param->horas_max_mes !== null ? (float) $param->horas_max_mes : null,
                'jornada_nocturna_inicio' => substr((string) $param->jornada_nocturna_inicio, 0, 5),
                'jornada_nocturna_fin'    => substr((string) $param->jornada_nocturna_fin, 0, 5),
            ],
            'resumen' => [
                'personas'       => count($filas),
                'horas_totales'  => round(array_sum(array_column(array_column($filas, 'totales'), 'total')), 2),
                'con_exceso'     => count(array_filter($filas, fn ($f) => !empty($f['semanas_exceso']))),
                'dias_sin_cobertura' => count(array_filter($cobertura, fn ($n, $f) => $n === 0 && !$this->esNoLaborable($f, $festivos), ARRAY_FILTER_USE_BOTH)),
            ],
        ];
    }

    /**
     * Personas de la unidad: usuarios (config_unidades_fun_usuarios) y terceros (config_unidades_fun_terceros).
     */
    private function personasDeLaUnidad(int $idUnidad)
    {
        if (!$idUnidad) {
            return collect();
        }

        $responsables = DB::table('config_unidades_fun_responsable')->where('id_unidad_funcional', $idUnidad)->pluck('id_person')->all();

        $base = fn (string $pivote, string $tipo) => DB::table("{$pivote} as pv")
            ->join('config_person_tercero as t', 't.id', '=', 'pv.id_person')
            ->leftJoin('config_cargo as c', 'c.id_cargo', '=', 't.id_cargo')
            ->where('pv.id_unidad_funcional', $idUnidad)
            ->where('t.estado', 1)
            ->select('t.id', 't.nombre', 't.numero_identificacion', 'c.nombre_cargo as cargo', DB::raw("'{$tipo}' as tipo"));

        return $base('config_unidades_fun_usuarios', 'empleado')
            ->union($base('config_unidades_fun_terceros', 'tercero'))
            ->get()
            ->unique('id')
            ->map(function ($p) use ($responsables) {
                $p->es_responsable = in_array($p->id, $responsables);
                return $p;
            })
            ->sortBy([['es_responsable', 'desc'], ['nombre', 'asc']])
            ->values();
    }

    private function dias(Carbon $inicio, Carbon $fin, $festivos): array
    {
        $letras = ['D', 'L', 'M', 'M', 'J', 'V', 'S'];
        $dias = [];
        for ($d = $inicio->copy(); $d->lte($fin); $d->addDay()) {
            $f = $d->toDateString();
            $dias[] = [
                'fecha'          => $f,
                'dia'            => $d->day,
                'dow'            => $d->dayOfWeek,
                'letra'          => $letras[$d->dayOfWeek],
                'es_domingo'     => $d->isSunday(),
                'es_festivo'     => isset($festivos[$f]),
                'nombre_festivo' => $festivos[$f] ?? null,
            ];
        }

        return $dias;
    }

    private function esNoLaborable(string $fecha, $festivos): bool
    {
        return Carbon::parse($fecha)->isSunday() || isset($festivos[$fecha]);
    }
}
