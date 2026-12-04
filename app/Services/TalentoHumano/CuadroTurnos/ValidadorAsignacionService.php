<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtAsignacion;
use App\Models\TalentoHumano\CuadroTurnos\CtPlantilla;
use App\Models\TalentoHumano\CuadroTurnos\ParametroJornada;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Valida un turno ANTES de guardarlo, con los limites de humtal_parametros_jornada
 * vigentes en la fecha del turno (por empresa, o los generales).
 *
 * Errores (bloquean):
 *   - horas del dia por encima de horas_max_dia + horas_extra_max_dia
 *   - horas de la semana por encima de horas_max_semana + horas_extra_max_semana
 *   - descanso entre turnos menor a descanso_min_entre_turnos_horas
 *   - rangos del mismo turno que se solapan
 * Advertencias (no bloquean):
 *   - horas por encima del maximo ordinario del dia o de la semana (se pagan como extras)
 *   - semana sin los dias de descanso minimos
 *
 * La instancia guarda en memoria las asignaciones ya leidas; usar una instancia nueva
 * por operacion, o llamar a recordar() despues de guardar cuando se valida en serie.
 */
class ValidadorAsignacionService
{
    /** @var array<string, array<string, array{rangos:array, descanso:bool}>> [idEmpleado][fecha] */
    private array $asignaciones = [];

    /** @var array<string, bool> semanas ya cargadas: "idEmpleado|lunes" */
    private array $semanasCargadas = [];

    public function __construct(private ?CalculoHorasService $calculo = null)
    {
        $this->calculo ??= app(CalculoHorasService::class);
    }

    /**
     * @param array{hora_inicio_override?:?string, hora_fin_override?:?string, hora_inicio_override_2?:?string, hora_fin_override_2?:?string} $overrides
     * @return array{errores:string[], advertencias:string[]}
     */
    public function validar(
        int $idEmpleado,
        string $fecha,
        ?int $idPlantilla,
        bool $esDescanso = false,
        array $overrides = [],
        ?int $idEmpresa = null
    ): array {
        $resultado = ['errores' => [], 'advertencias' => []];

        if ($esDescanso || !$idPlantilla) {
            return $resultado;
        }

        $fecha = Carbon::parse($fecha)->toDateString();
        $rangos = $this->rangosDe($idPlantilla, $overrides);

        if (!$rangos) {
            $resultado['errores'][] = 'La plantilla no tiene un horario valido.';
            return $resultado;
        }

        $idEmpresa ??= $this->empresaDe($idEmpleado);
        $param = ParametroJornada::vigenteEn($fecha, $idEmpresa);

        // Rangos del mismo turno que se pisan entre si (jornada partida mal definida).
        if ($this->rangosSolapados($rangos)) {
            $resultado['errores'][] = 'Los dos rangos horarios del turno se solapan.';
        }

        $this->cargarSemana($idEmpleado, $fecha);

        // 1) Horas del dia
        $horasDia = $this->calculo->duracionHoras($rangos);
        $maxDia = (float) $param->horas_max_dia;
        $maxDiaConExtras = $maxDia + (float) $param->horas_extra_max_dia;

        if ($horasDia > $maxDiaConExtras) {
            $resultado['errores'][] = sprintf(
                'El turno tiene %s h y el maximo permitido por dia es %s h (%s ordinarias + %s extras).',
                $this->n($horasDia), $this->n($maxDiaConExtras), $this->n($maxDia), $this->n((float) $param->horas_extra_max_dia)
            );
        } elseif ($horasDia > $maxDia) {
            $resultado['advertencias'][] = sprintf(
                'El turno tiene %s h: %s h superan la jornada ordinaria de %s h y se liquidan como extras.',
                $this->n($horasDia), $this->n($horasDia - $maxDia), $this->n($maxDia)
            );
        }

        // 2) Horas de la semana (lunes a domingo) con este turno incluido
        [$horasSemana, $diasConTurno] = $this->resumenSemana($idEmpleado, $fecha, $horasDia);
        $maxSemana = (float) $param->horas_max_semana;
        $maxSemanaConExtras = $maxSemana + (float) $param->horas_extra_max_semana;

        if ($horasSemana > $maxSemanaConExtras) {
            $resultado['errores'][] = sprintf(
                'La semana quedaria con %s h y el maximo permitido es %s h (%s ordinarias + %s extras).',
                $this->n($horasSemana), $this->n($maxSemanaConExtras), $this->n($maxSemana), $this->n((float) $param->horas_extra_max_semana)
            );
        } elseif ($horasSemana > $maxSemana) {
            $resultado['advertencias'][] = sprintf(
                'La semana suma %s h: %s h superan la jornada semanal de %s h y se liquidan como extras.',
                $this->n($horasSemana), $this->n($horasSemana - $maxSemana), $this->n($maxSemana)
            );
        }

        // 3) Descanso entre turnos
        $minDescanso = $param->descanso_min_entre_turnos_horas;
        if ($minDescanso !== null && (float) $minDescanso > 0) {
            $this->validarDescanso($resultado, $idEmpleado, $fecha, $rangos, (float) $minDescanso);
        }

        // 4) Dias de descanso en la semana
        $diasDescanso = (int) $param->dias_descanso_min_semana;
        if ($diasDescanso > 0 && $diasConTurno > 7 - $diasDescanso) {
            $resultado['advertencias'][] = sprintf(
                'La semana no deja %d dia(s) de descanso: el empleado trabajaria %d de 7 dias.',
                $diasDescanso, $diasConTurno
            );
        }

        return $resultado;
    }

    /**
     * Actualiza la memoria despues de guardar un turno (validacion en serie).
     */
    public function recordar(int $idEmpleado, string $fecha, ?int $idPlantilla, bool $esDescanso, array $overrides = []): void
    {
        $fecha = Carbon::parse($fecha)->toDateString();
        $this->asignaciones[$idEmpleado][$fecha] = [
            'rangos'   => ($esDescanso || !$idPlantilla) ? [] : $this->rangosDe($idPlantilla, $overrides),
            'descanso' => $esDescanso || !$idPlantilla,
        ];
    }

    // ------------------------------------------------------------------

    private function validarDescanso(array &$resultado, int $idEmpleado, string $fecha, array $rangos, float $minHoras): void
    {
        $inicioNuevo = Carbon::parse($fecha)->addMinutes($this->aMinutos($rangos[0]['inicio']));
        $finNuevo = $this->finAbsoluto($fecha, end($rangos));

        $ayer = Carbon::parse($fecha)->subDay()->toDateString();
        $manana = Carbon::parse($fecha)->addDay()->toDateString();

        // Turno del dia anterior -> fin absoluto del ultimo rango
        $previo = $this->asignaciones[$idEmpleado][$ayer] ?? null;
        if ($previo && $previo['rangos']) {
            $finPrevio = $this->finAbsoluto($ayer, end($previo['rangos']));
            $gap = $finPrevio->diffInMinutes($inicioNuevo, false) / 60;
            if ($gap < $minHoras) {
                $resultado['errores'][] = sprintf(
                    'Solo hay %s h de descanso despues del turno del %s (minimo %s h).',
                    $this->n(max($gap, 0)), $ayer, $this->n($minHoras)
                );
            }
        }

        // Turno del dia siguiente -> inicio absoluto del primer rango
        $siguiente = $this->asignaciones[$idEmpleado][$manana] ?? null;
        if ($siguiente && $siguiente['rangos']) {
            $inicioSig = Carbon::parse($manana)->addMinutes($this->aMinutos($siguiente['rangos'][0]['inicio']));
            $gap = $finNuevo->diffInMinutes($inicioSig, false) / 60;
            if ($gap < $minHoras) {
                $resultado['errores'][] = sprintf(
                    'Solo hay %s h de descanso antes del turno del %s (minimo %s h).',
                    $this->n(max($gap, 0)), $manana, $this->n($minHoras)
                );
            }
        }
    }

    /**
     * Horas de la semana y dias con turno, reemplazando lo que ya hubiera en $fecha por el turno nuevo.
     *
     * @return array{0: float, 1: int}
     */
    private function resumenSemana(int $idEmpleado, string $fecha, float $horasNuevo): array
    {
        $lunes = Carbon::parse($fecha)->startOfWeek(Carbon::MONDAY);
        $horas = $horasNuevo;
        $dias = 1;

        for ($i = 0; $i < 7; $i++) {
            $d = $lunes->copy()->addDays($i)->toDateString();
            if ($d === $fecha) {
                continue; // el turno nuevo reemplaza al existente en esta fecha
            }
            $a = $this->asignaciones[$idEmpleado][$d] ?? null;
            if ($a && !$a['descanso'] && $a['rangos']) {
                $horas += $this->calculo->duracionHoras($a['rangos']);
                $dias++;
            }
        }

        return [round($horas, 2), $dias];
    }

    /**
     * Lee de BD la semana del empleado (mas un dia a cada lado para el descanso entre turnos).
     */
    private function cargarSemana(int $idEmpleado, string $fecha): void
    {
        $lunes = Carbon::parse($fecha)->startOfWeek(Carbon::MONDAY);
        $clave = $idEmpleado . '|' . $lunes->toDateString();

        if (isset($this->semanasCargadas[$clave])) {
            return;
        }
        $this->semanasCargadas[$clave] = true;

        $desde = $lunes->copy()->subDay()->toDateString();
        $hasta = $lunes->copy()->addDays(7)->toDateString();

        $filas = CtAsignacion::with('plantilla')
            ->where('id_empleado', $idEmpleado)
            ->whereBetween('fecha', [$desde, $hasta])
            ->get();

        foreach ($filas as $a) {
            $d = Carbon::parse($a->fecha)->toDateString();
            // No pisar lo que ya se registro en memoria durante esta operacion.
            $this->asignaciones[$idEmpleado][$d] ??= [
                'rangos'   => $a->es_descanso ? [] : $a->getRangos(),
                'descanso' => (bool) $a->es_descanso || !$a->id_plantilla,
            ];
        }
    }

    /**
     * @return array<int, array{inicio:string, fin:string}>
     */
    private function rangosDe(int $idPlantilla, array $overrides): array
    {
        $p = CtPlantilla::find($idPlantilla);
        if (!$p) {
            return [];
        }

        $rangos = [];
        $i1 = $overrides['hora_inicio_override'] ?? $p->hora_inicio;
        $f1 = $overrides['hora_fin_override'] ?? $p->hora_fin;
        if ($i1 && $f1) {
            $rangos[] = ['inicio' => $i1, 'fin' => $f1];
        }

        $i2 = $overrides['hora_inicio_override_2'] ?? $p->hora_inicio_2;
        $f2 = $overrides['hora_fin_override_2'] ?? $p->hora_fin_2;
        if ($i2 && $f2) {
            $rangos[] = ['inicio' => $i2, 'fin' => $f2];
        }

        return $rangos;
    }

    private function rangosSolapados(array $rangos): bool
    {
        if (count($rangos) < 2) {
            return false;
        }

        [$a, $b] = $rangos;
        $a1 = $this->aMinutos($a['inicio']);
        $a2 = $this->aMinutos($a['fin']);
        $b1 = $this->aMinutos($b['inicio']);
        $b2 = $this->aMinutos($b['fin']);

        // Si alguno cruza medianoche se desenrolla sumando 24 h al fin.
        if ($a2 <= $a1) {
            $a2 += 1440;
        }
        if ($b2 <= $b1) {
            $b2 += 1440;
        }

        return $a1 < $b2 && $a2 > $b1;
    }

    private function finAbsoluto(string $fecha, array $rango): Carbon
    {
        $ini = $this->aMinutos($rango['inicio']);
        $fin = $this->aMinutos($rango['fin']);
        $fin = $fin <= $ini ? $fin + 1440 : $fin;

        return Carbon::parse($fecha)->addMinutes($fin);
    }

    private function empresaDe(int $idEmpleado): ?int
    {
        $id = DB::table('config_person_tercero')->where('id', $idEmpleado)->value('id_empresa');

        return $id ? (int) $id : null;
    }

    private function aMinutos(string $hora): int
    {
        $p = explode(':', $hora);

        return ((int) $p[0]) * 60 + ((int) ($p[1] ?? 0));
    }

    private function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
