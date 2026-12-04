<?php

namespace App\Services\TalentoHumano\CuadroTurnos;

use App\Models\TalentoHumano\CuadroTurnos\CtFestivo;
use App\Models\TalentoHumano\CuadroTurnos\CtFestivoRegla;
use Carbon\Carbon;

/**
 * Genera los festivos de un anio a partir de las reglas parametrizadas
 * (humtal_ct_festivo_regla). No depende de servicios externos.
 *
 * Reglas soportadas:
 *  - fecha fija (mes/dia)
 *  - relativa al domingo de Pascua (dias_desde_pascua)
 *  - traslado al lunes siguiente (Ley 51 de 1983)
 *
 * Los festivos creados o editados manualmente (origen distinto de 'regla') no se tocan,
 * y un festivo desactivado a mano no se reactiva al regenerar.
 */
class FestivoColombiaService
{
    /**
     * @return array{anio:int, creados:int, actualizados:int, omitidos:int, festivos:array<int,array{fecha:string,nombre:string}>}
     */
    public function generarAnio(int $anio, string $pais = 'CO'): array
    {
        $creados = $actualizados = $omitidos = 0;
        $vistos = [];

        $reglas = CtFestivoRegla::query()
            ->activas()
            ->where('pais', $pais)
            ->vigentesEnAnio($anio)
            ->get();

        foreach ($reglas as $regla) {
            $fecha = $this->calcularFecha($regla, $anio);
            if (!$fecha) {
                $omitidos++;
                continue;
            }

            $key = $fecha->toDateString();

            // Dos reglas en la misma fecha: se conserva la primera.
            if (isset($vistos[$key])) {
                $omitidos++;
                continue;
            }
            $vistos[$key] = $regla->nombre;

            $existente = CtFestivo::where('fecha', $key)->first();

            if (!$existente) {
                CtFestivo::create([
                    'fecha'  => $key,
                    'nombre' => $regla->nombre,
                    'tipo'   => $regla->traslada_lunes ? 'trasladable' : 'fijo',
                    'origen' => 'regla',
                    'estado' => true,
                ]);
                $creados++;
            } elseif ($existente->origen === 'regla') {
                $existente->update([
                    'nombre' => $regla->nombre,
                    'tipo'   => $regla->traslada_lunes ? 'trasladable' : 'fijo',
                ]);
                $actualizados++;
            } else {
                $omitidos++;
            }
        }

        ksort($vistos);

        return [
            'anio'         => $anio,
            'creados'      => $creados,
            'actualizados' => $actualizados,
            'omitidos'     => $omitidos,
            'festivos'     => collect($vistos)
                ->map(fn ($nombre, $fecha) => ['fecha' => $fecha, 'nombre' => $nombre])
                ->values()
                ->all(),
        ];
    }

    /**
     * Si el anio no tiene ningun festivo cargado, lo genera con las reglas activas.
     * Devuelve true si genero algo.
     */
    public function asegurarAnio(int $anio, string $pais = 'CO'): bool
    {
        $existe = CtFestivo::query()
            ->whereBetween('fecha', ["{$anio}-01-01", "{$anio}-12-31"])
            ->exists();

        if ($existe) {
            return false;
        }

        return $this->generarAnio($anio, $pais)['creados'] > 0;
    }

    public function calcularFecha(CtFestivoRegla $regla, int $anio): ?Carbon
    {
        if ($regla->base === 'pascua') {
            if ($regla->dias_desde_pascua === null) {
                return null;
            }
            $fecha = $this->domingoDePascua($anio)->addDays($regla->dias_desde_pascua);
        } else {
            if (!$regla->mes || !$regla->dia || !checkdate($regla->mes, $regla->dia, $anio)) {
                return null;
            }
            $fecha = Carbon::create($anio, $regla->mes, $regla->dia)->startOfDay();
        }

        if ($regla->traslada_lunes && $fecha->dayOfWeek !== Carbon::MONDAY) {
            // dayOfWeek: domingo = 0. Dias hasta el siguiente lunes.
            $fecha->addDays((8 - $fecha->dayOfWeek) % 7);
        }

        return $fecha;
    }

    /**
     * Domingo de Pascua (calendario gregoriano, algoritmo anonimo de Meeus/Jones/Butcher).
     */
    public function domingoDePascua(int $anio): Carbon
    {
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mes = intdiv($h + $l - 7 * $m + 114, 31);
        $dia = (($h + $l - 7 * $m + 114) % 31) + 1;

        return Carbon::create($anio, $mes, $dia)->startOfDay();
    }
}
