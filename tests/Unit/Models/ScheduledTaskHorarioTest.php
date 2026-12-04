<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\ScheduledTask;
use Carbon\Carbon;
use Tests\TestCase;

class ScheduledTaskHorarioTest extends TestCase
{
    public function test_viernes_a_las_16_no_se_cumple_el_martes_a_las_7(): void
    {
        $tarea = $this->viernesALas16();
        $martes = Carbon::parse('2026-12-01 07:00:00', 'America/Bogota');

        $this->assertFalse($tarea->dentroDeHorario($martes));
    }

    public function test_el_viernes_en_la_hora_si_se_cumple(): void
    {
        $tarea = $this->viernesALas16();
        $viernes = Carbon::parse('2026-12-04 16:10:00', 'America/Bogota');

        $this->assertTrue($tarea->dentroDeHorario($viernes));
    }

    public function test_el_viernes_en_la_manana_todavia_no_toca(): void
    {
        $tarea = $this->viernesALas16();
        $manana = Carbon::parse('2026-12-04 07:00:00', 'America/Bogota');

        $this->assertFalse($tarea->dentroDeHorario($manana));
    }

    public function test_pasada_la_gracia_el_viernes_ya_no_se_envia(): void
    {
        $tarea = $this->viernesALas16();
        $noche = Carbon::parse('2026-12-04 20:00:00', 'America/Bogota');

        $this->assertFalse($tarea->dentroDeHorario($noche));
    }

    public function test_la_misma_cita_no_se_reserva_dos_veces(): void
    {
        config(['cache.default' => 'array']);
        cache()->purge();

        $tarea = new ScheduledTask([
            'recurrence_type' => ScheduledTask::RECURRENCE_CUSTOM_DAYS,
            'recurrence_value' => ['time' => '16:00', 'days' => [5]],
        ]);
        $tarea->id = 900001;
        $tarea->next_run_at = Carbon::parse('2026-12-04 16:00:00', 'America/Bogota');

        $servicio = app(\App\Services\TaskSchedulerService::class);

        $this->assertTrue($servicio->reservarHueco($tarea));
        $this->assertFalse($servicio->reservarHueco($tarea));
    }

    public function test_un_intervalo_si_puede_ponerse_al_dia(): void
    {
        $tarea = new ScheduledTask([
            'recurrence_type' => ScheduledTask::RECURRENCE_EVERY_30_MINUTES,
            'recurrence_value' => [],
        ]);

        $martes = Carbon::parse('2026-12-01 07:00:00', 'America/Bogota');

        $this->assertTrue($tarea->dentroDeHorario($martes));
    }

    private function viernesALas16(): ScheduledTask
    {
        return new ScheduledTask([
            'recurrence_type' => ScheduledTask::RECURRENCE_CUSTOM_DAYS,
            'recurrence_value' => [
                'time' => '16:00',
                'days' => [5],
            ],
        ]);
    }
}
