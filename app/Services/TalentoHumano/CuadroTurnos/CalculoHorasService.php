<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivo;
use App\Models\TalentoHumano\CuadroTurnos\ParametroJornada;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Unico lugar donde se clasifican las horas de un turno.
 *
 * 4 categorias:
 *   - normales:           diurnas en dia laboral (lunes-sabado no festivo)
 *   - nocturnas:          nocturnas en dia laboral
 *   - festivas:           diurnas en domingo o festivo
 *   - festivas_nocturnas: nocturnas en domingo o festivo
 *
 * Reglas (todas parametrizables):
 *   - Franja nocturna: la define humtal_parametros_jornada vigente EN LA FECHA del turno
 *     (jornada_nocturna_inicio / jornada_nocturna_fin). Sin parametro, se usan los valores
 *     legales de Colombia para esa fecha (19:00-06:00 desde el 25-dic-2025).
 *   - Festivo: domingo o fecha activa en humtal_ct_festivos.
 *   - Si un turno cruza la medianoche, la parte posterior se clasifica con el dia siguiente.
 *
 * No calcula porcentajes de recargo; solo cantidad de horas por categoria.
 */
class CalculoHorasService
{
    /** @var array<string, ParametroJornada> cache por empresa y fecha dentro del request */
    private array $parametros = [];

    /**
     * Totales de un mes para un empleado.
     */
    public function calcularMesEmpleado(int $idEmpleado, int $anio, int $mes): array
    {
        $inicio = Carbon::createFromDate($anio, $mes, 1)->startOfMonth();
        $fin    = Carbon::createFromDate($anio, $mes, 1)->endOfMonth();

        return $this->calcularRango($idEmpleado, $inicio->toDateString(), $fin->toDateString())
            + ['anio' => $anio, 'mes' => $mes];
    }

    /**
     * Totales de un rango de fechas para un empleado.
     */
    public function calcularRango(int $idEmpleado, string $desde, string $hasta): array
    {
        $asignaciones = CtAsignacion::with('plantilla')
            ->where('id_empleado', $idEmpleado)
            ->whereBetween('fecha', [$desde, $hasta])
            ->where('es_descanso', false)
            ->orderBy('fecha')
            ->get();

        $festivos  = $this->festivosEnRango($desde, $hasta);
        $idEmpresa = $this->empresaDe($idEmpleado);

        $totales = ['normales' => 0.0, 'nocturnas' => 0.0, 'festivas' => 0.0, 'festivas_nocturnas' => 0.0];
        $porDia  = [];

        foreach ($asignaciones as $asig) {
            $fecha = Carbon::parse($asig->fecha)->format('Y-m-d');
            $dia   = $this->clasificarTurno($asig->getRangos(), $fecha, $festivos, $idEmpresa);

            $porDia[$fecha] = $dia;
            foreach ($totales as $k => $_) {
                $totales[$k] += $dia[$k];
            }
        }

        return [
            'desde'              => $desde,
            'hasta'              => $hasta,
            'total'              => round(array_sum($totales), 2),
            'normales'           => round($totales['normales'], 2),
            'nocturnas'          => round($totales['nocturnas'], 2),
            'festivas'           => round($totales['festivas'], 2),
            'festivas_nocturnas' => round($totales['festivas_nocturnas'], 2),
            'por_dia'            => $porDia,
        ];
    }

    /**
     * Clasifica los rangos horarios de UN turno que inicia en $fecha.
     *
     * @param array<int, array{inicio:string, fin:string}> $rangos
     * @param array<string, int>                           $festivosFlip fechas Y-m-d como llaves (array_flip)
     * @return array{normales:float, nocturnas:float, festivas:float, festivas_nocturnas:float, total:float, rangos:array}
     */
    public function clasificarTurno(array $rangos, string $fecha, array $festivosFlip, ?int $idEmpresa = null): array
    {
        $totales = ['normales' => 0.0, 'nocturnas' => 0.0, 'festivas' => 0.0, 'festivas_nocturnas' => 0.0, 'rangos' => []];

        foreach ($rangos as $rango) {
            if (empty($rango['inicio']) || empty($rango['fin'])) {
                continue;
            }

            $inicioMin = $this->aMinutos($rango['inicio']);
            $finMin    = $this->aMinutos($rango['fin']);

            if ($finMin <= $inicioMin) {
                // Cruza la medianoche: hasta 24:00 con la fecha del turno, el resto con el dia siguiente.
                $this->acumular($totales, $fecha, $inicioMin, 24 * 60, $festivosFlip, $idEmpresa);
                $diaSig = Carbon::parse($fecha)->addDay()->format('Y-m-d');
                $this->acumular($totales, $diaSig, 0, $finMin, $festivosFlip, $idEmpresa);
            } else {
                $this->acumular($totales, $fecha, $inicioMin, $finMin, $festivosFlip, $idEmpresa);
            }

            $totales['rangos'][] = $rango;
        }

        $totales['total'] = $totales['normales'] + $totales['nocturnas'] + $totales['festivas'] + $totales['festivas_nocturnas'];

        return $totales;
    }

    /**
     * Duracion en horas de una lista de rangos (sin clasificar). Util para validaciones.
     *
     * @param array<int, array{inicio:string, fin:string}> $rangos
     */
    public function duracionHoras(array $rangos): float
    {
        $minutos = 0;
        foreach ($rangos as $rango) {
            if (empty($rango['inicio']) || empty($rango['fin'])) {
                continue;
            }
            $i = $this->aMinutos($rango['inicio']);
            $f = $this->aMinutos($rango['fin']);
            $minutos += $f > $i ? $f - $i : ($f + 24 * 60 - $i);
        }

        return round($minutos / 60, 2);
    }

    /**
     * Fechas festivas (activas) del rango como mapa [Y-m-d => idx], generando los anios sin datos.
     *
     * @return array<string, int>
     */
    public function festivosEnRango(string $desde, string $hasta): array
    {
        try {
            $service = app(FestivoColombiaService::class);
            foreach (range((int) substr($desde, 0, 4), (int) substr($hasta, 0, 4)) as $anio) {
                $service->asegurarAnio($anio);
            }
        } catch (\Throwable $e) {
            \Log::warning('No se pudieron generar festivos', ['error' => $e->getMessage()]);
        }

        // Un dia mas al final: los turnos que cruzan medianoche tocan el dia siguiente.
        $hastaExt = Carbon::parse($hasta)->addDay()->toDateString();

        return array_flip(CtFestivo::fechasEnRango($desde, $hastaExt));
    }

    // ------------------------------------------------------------------

    private function acumular(array &$totales, string $fecha, int $desdeMin, int $hastaMin, array $festivosFlip, ?int $idEmpresa): void
    {
        if ($hastaMin <= $desdeMin) {
            return;
        }

        $param    = $this->parametroDe($fecha, $idEmpresa);
        $nocIni   = $param->getNocturnoInicioMinutos();
        $nocFin   = $param->getNocturnoFinMinutos();
        $esFestivo = $this->esFestivo($fecha, $festivosFlip);

        $nocturnos = 0;
        for ($m = $desdeMin; $m < $hastaMin; $m++) {
            if ($this->esMinutoNocturno($m, $nocIni, $nocFin)) {
                $nocturnos++;
            }
        }

        $diurnas   = ($hastaMin - $desdeMin - $nocturnos) / 60;
        $nocturnas = $nocturnos / 60;

        if ($esFestivo) {
            $totales['festivas']           += $diurnas;
            $totales['festivas_nocturnas'] += $nocturnas;
        } else {
            $totales['normales']  += $diurnas;
            $totales['nocturnas'] += $nocturnas;
        }
    }

    /**
     * Franja nocturna [inicio, fin). Si inicio > fin cruza la medianoche (19:00-06:00).
     */
    private function esMinutoNocturno(int $minuto, int $inicio, int $fin): bool
    {
        if ($inicio > $fin) {
            return $minuto >= $inicio || $minuto < $fin;
        }

        return $minuto >= $inicio && $minuto < $fin;
    }

    private function esFestivo(string $fecha, array $festivosFlip): bool
    {
        return isset($festivosFlip[$fecha]) || Carbon::parse($fecha)->dayOfWeek === Carbon::SUNDAY;
    }

    private function parametroDe(string $fecha, ?int $idEmpresa): ParametroJornada
    {
        $key = ($idEmpresa ?? 0) . '|' . $fecha;

        return $this->parametros[$key] ??= ParametroJornada::vigenteEn($fecha, $idEmpresa);
    }

    private function empresaDe(int $idEmpleado): ?int
    {
        $id = DB::table('config_person_tercero')->where('id', $idEmpleado)->value('id_empresa');

        return $id ? (int) $id : null;
    }

    private function aMinutos(string $hora): int
    {
        $parts = explode(':', $hora);

        return ((int) $parts[0]) * 60 + ((int) ($parts[1] ?? 0));
    }
}
