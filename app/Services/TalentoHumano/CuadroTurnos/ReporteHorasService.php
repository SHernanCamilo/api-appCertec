<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtCuadro;
use App\Models\TalentoHumano\CuadroTurnos\TipoRecargo;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Resumen de horas de una unidad funcional en un mes, para reportes.
 *
 * Parte del equipo (RosterService) y agrega:
 *  - horas "con recargo" equivalentes, usando los porcentajes de humtal_tipos_recargo
 *    (recargo nocturno y dominical/festivo; si no estan cargados, los legales de la fecha),
 *  - horas por encima de la jornada semanal (posibles horas extra),
 *  - distribucion por categoria y cobertura diaria.
 *
 * Es una estimacion informativa: no reemplaza la liquidacion de nomina.
 */
class ReporteHorasService
{
    public function __construct(private RosterService $roster)
    {
    }

    public function resumen(int $idUnidad, int $anio, int $mes): array
    {
        $idCuadro = $this->cuadroDe($idUnidad, $anio, $mes);

        if (!$idCuadro) {
            return ['cuadro' => null, 'periodo' => ['anio' => $anio, 'mes' => $mes]] + $this->vacio();
        }

        $r = $this->roster->obtener($idCuadro);
        $tarifas = $this->tarifas(Carbon::create($anio, $mes, 1));
        $semanaMax = (float) $r['jornada']['horas_max_semana'];
        $mesMax = $r['jornada']['horas_max_mes'];

        $personas = [];
        $dist = ['normales' => 0.0, 'nocturnas' => 0.0, 'festivas' => 0.0, 'festivas_nocturnas' => 0.0];
        $extrasTotal = 0.0;
        $recargoTotal = 0.0;

        foreach ($r['personas'] as $p) {
            $t = $p['totales'];

            // Horas de recargo: cada hora nocturna suma el % nocturno; cada hora festiva, el % dominical;
            // una hora festiva nocturna suma ambos.
            $recargo = $t['nocturnas'] * $tarifas['nocturno'] / 100
                + $t['festivas'] * $tarifas['dominical'] / 100
                + $t['festivas_nocturnas'] * ($tarifas['dominical'] + $tarifas['nocturno']) / 100;

            $extras = collect($p['semanas_exceso'])->sum(fn ($s) => max(0, $s['horas'] - $semanaMax));

            $personas[] = [
                'id'                 => $p['id'],
                'nombre'             => $p['nombre'],
                'documento'          => $p['documento'],
                'cargo'              => $p['cargo'],
                'dias_trabajados'    => $p['dias_trabajados'],
                'descansos'          => $p['descansos'],
                'normales'           => $t['normales'],
                'nocturnas'          => $t['nocturnas'],
                'festivas'           => $t['festivas'],
                'festivas_nocturnas' => $t['festivas_nocturnas'],
                'total'              => $t['total'],
                'horas_recargo'      => round($recargo, 2),
                'horas_extra'        => round($extras, 2),
                'excede_mes'         => $mesMax !== null && $t['total'] > (float) $mesMax,
                'semanas_exceso'     => $p['semanas_exceso'],
            ];

            foreach ($dist as $k => $_) {
                $dist[$k] += $t[$k];
            }
            $extrasTotal += $extras;
            $recargoTotal += $recargo;
        }

        $laborables = collect($r['dias'])->filter(fn ($d) => !$d['es_domingo'] && !$d['es_festivo'])->count();

        return [
            'cuadro'   => ['id' => $idCuadro, 'estado' => $r['cuadro']['estado']],
            'periodo'  => ['anio' => $anio, 'mes' => $mes],
            'jornada'  => $r['jornada'],
            'tarifas'  => $tarifas,
            'resumen'  => [
                'personas'           => count($personas),
                'horas_totales'      => round(array_sum($dist), 2),
                'horas_recargo'      => round($recargoTotal, 2),
                'horas_extra'        => round($extrasTotal, 2),
                'dias_sin_cobertura' => $r['resumen']['dias_sin_cobertura'],
                'dias_habiles'       => $laborables,
                'con_exceso'         => $r['resumen']['con_exceso'],
            ],
            'distribucion' => array_map(fn ($v) => round($v, 2), $dist),
            'cobertura'    => collect($r['dias'])->map(fn ($d) => [
                'fecha'      => $d['fecha'],
                'dia'        => $d['dia'],
                'letra'      => $d['letra'],
                'personas'   => $r['cobertura'][$d['fecha']] ?? 0,
                'no_habil'   => $d['es_domingo'] || $d['es_festivo'],
            ])->values()->all(),
            'personas' => $personas,
        ];
    }

    private function vacio(): array
    {
        return [
            'jornada'      => null,
            'tarifas'      => $this->tarifas(Carbon::now()),
            'resumen'      => ['personas' => 0, 'horas_totales' => 0, 'horas_recargo' => 0, 'horas_extra' => 0, 'dias_sin_cobertura' => 0, 'dias_habiles' => 0, 'con_exceso' => 0],
            'distribucion' => ['normales' => 0, 'nocturnas' => 0, 'festivas' => 0, 'festivas_nocturnas' => 0],
            'cobertura'    => [],
            'personas'     => [],
        ];
    }

    /**
     * Porcentajes vigentes: los configurados (codigos RNO y DOM) o, si faltan, los legales de la fecha.
     *
     * @return array{nocturno: float, dominical: float, origen: string}
     */
    private function tarifas(Carbon $fecha): array
    {
        $activos = TipoRecargo::query()->where('activo', true)->get();

        $noct = $activos->firstWhere('codigo', 'RNO')
            ?? $activos->first(fn ($t) => !$t->es_hora_extra && !$t->aplica_dominical_festivo);
        $dom = $activos->firstWhere('codigo', 'DOM')
            ?? $activos->first(fn ($t) => !$t->es_hora_extra && $t->aplica_dominical_festivo);

        // Dominical y festivo: 75 % hasta jun-2025, 80 % hasta jun-2026, 90 % hasta jun-2027 y 100 % despues (Ley 2466 de 2025).
        $legalDom = match (true) {
            $fecha->gte('2027-07-01') => 100.0,
            $fecha->gte('2026-07-01') => 90.0,
            $fecha->gte('2025-07-01') => 80.0,
            default                   => 75.0,
        };

        return [
            'nocturno'  => $noct ? (float) $noct->porcentaje : 35.0,
            'dominical' => $dom ? (float) $dom->porcentaje : $legalDom,
            'origen'    => ($noct && $dom) ? 'configurados' : 'legales',
        ];
    }

    /** El cuadro de la unidad puede estar ligado a la unidad o a traves de su grupo. */
    private function cuadroDe(int $idUnidad, int $anio, int $mes): ?int
    {
        $id = CtCuadro::query()
            ->where('anio', $anio)->where('mes', $mes)
            ->where(function ($q) use ($idUnidad) {
                $q->where('id_unidad_funcional', $idUnidad)
                    ->orWhereIn('id_grupo', fn ($s) => $s->select('id')->from('humtal_ct_grupos')->where('id_unidad_funcional', $idUnidad));
            })
            ->orderBy('id')
            ->value('id');

        return $id ? (int) $id : null;
    }
}
