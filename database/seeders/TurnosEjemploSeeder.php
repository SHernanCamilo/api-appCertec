<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\TalentoHumano\CuadroTurnos\CuadroTurnoService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Datos de EJEMPLO para ver como funciona el Cuadro de Turnos. Solo corre en ambiente local.
 *
 *   php artisan db:seed --class=TurnosEjemploSeeder
 *
 * Crea (de forma idempotente) para la empresa 1:
 *   - Una vigencia de jornada con los valores legales de 2026.
 *   - Los recargos de referencia (RNO 35 %, HED 25 %, HEN 75 %, DOM 90 %).
 *   - Cuatro plantillas: Manana, Tarde, Noche y Partido.
 *   - Turnos del mes actual para las personas de la unidad 409 (observacion "EJEMPLO"),
 *     pasando por la validacion normal de jornada.
 */
class TurnosEjemploSeeder extends Seeder
{
    private const EMPRESA = 1;
    private const UNIDAD = 409;

    public function run(): void
    {
        if (!app()->environment('local')) {
            $this->command?->warn('TurnosEjemploSeeder solo se ejecuta en ambiente local.');
            return;
        }

        $now = now();

        // ───── Jornada vigente (Ley 2101 de 2021 y Ley 2466 de 2025)
        DB::table('humtal_parametros_jornada')->updateOrInsert(
            ['id_empresa' => self::EMPRESA, 'vigente_desde' => '2026-07-15'],
            [
                'horas_max_dia' => 8, 'horas_max_semana' => 42, 'horas_max_mes' => 182,
                'horas_extra_max_dia' => 2, 'horas_extra_max_semana' => 12,
                'descanso_min_entre_turnos_horas' => 8, 'dias_descanso_min_semana' => 1,
                'jornada_diurna_inicio' => '06:00', 'jornada_diurna_fin' => '19:00',
                'jornada_nocturna_inicio' => '19:00', 'jornada_nocturna_fin' => '06:00',
                'vigente_hasta' => null, 'activo' => 1,
                'observacion' => 'Ejemplo: valores legales de 2026', 'updated_at' => $now, 'created_at' => $now,
            ]
        );

        // ───── Recargos de referencia
        $recargos = [
            ['RNO', 'Recargo nocturno', 35, 0, 0],
            ['HED', 'Hora extra diurna', 25, 1, 0],
            ['HEN', 'Hora extra nocturna', 75, 1, 0],
            ['DOM', 'Dominical y festivo', 90, 0, 1],
        ];
        foreach ($recargos as [$codigo, $nombre, $pct, $extra, $fest]) {
            DB::table('humtal_tipos_recargo')->updateOrInsert(
                ['codigo' => $codigo],
                ['nombre' => $nombre, 'porcentaje' => $pct, 'es_hora_extra' => $extra, 'aplica_dominical_festivo' => $fest,
                 'activo' => 1, 'updated_at' => $now, 'created_at' => $now]
            );
        }

        // ───── Plantillas
        $plantillas = [
            // codigo, nombre, ini, fin, ini2, fin2, horas, color
            ['M', 'Mañana', '06:00', '14:00', null, null, 8, '#f59e0b'],
            ['T', 'Tarde', '14:00', '22:00', null, null, 8, '#f97316'],
            ['N', 'Noche', '22:00', '06:00', null, null, 8, '#4f46e5'],
            ['P', 'Partido', '08:00', '12:00', '14:00', '18:00', 8, '#0ea5e9'],
        ];
        $ids = [];
        foreach ($plantillas as [$cod, $nom, $i, $f, $i2, $f2, $h, $color]) {
            DB::table('humtal_ct_plantillas')->updateOrInsert(
                ['codigo' => $cod, 'id_empresa' => self::EMPRESA],
                ['nombre' => $nom, 'hora_inicio' => $i, 'hora_fin' => $f, 'hora_inicio_2' => $i2, 'hora_fin_2' => $f2,
                 'duracion_horas' => $h, 'es_nocturno' => $cod === 'N' ? 1 : 0, 'color_hex' => $color, 'estado' => 1,
                 'updated_at' => $now, 'created_at' => $now]
            );
            $ids[$cod] = (int) DB::table('humtal_ct_plantillas')->where('codigo', $cod)->where('id_empresa', self::EMPRESA)->value('id');
        }

        // ───── Turnos del mes actual para las personas de la unidad
        $this->turnosEjemplo($ids);

        $this->command?->info('Datos de ejemplo de Cuadro de Turnos creados (jornada, recargos, plantillas y turnos).');
    }

    private function turnosEjemplo(array $plantillas): void
    {
        $personas = DB::table('config_unidades_fun_usuarios')->where('id_unidad_funcional', self::UNIDAD)->orderBy('id')->pluck('id_person')->all();
        $idGrupo = DB::table('humtal_ct_grupos')->where('id_unidad_funcional', self::UNIDAD)->value('id');
        $user = User::first();

        if (!$personas || !$idGrupo || !$user) {
            $this->command?->warn('No hay personal, grupo o usuario para la unidad de ejemplo: se omiten los turnos.');
            return;
        }
        Auth::guard()->setUser($user);

        $anio = (int) now()->year;
        $mes = (int) now()->month;

        $cuadro = DB::table('humtal_ct_cuadro')->where('id_grupo', $idGrupo)->where('anio', $anio)->where('mes', $mes)->value('id');
        if (!$cuadro) {
            $cuadro = DB::table('humtal_ct_cuadro')->insertGetId([
                'id_grupo' => $idGrupo, 'anio' => $anio, 'mes' => $mes, 'estado' => 'borrador',
                'creado_por' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Ciclo semanal (lunes = 0). null = descanso.
        $ciclos = [
            ['M', 'M', 'M', 'M', 'M', null, null],  // mañanas de lunes a viernes (40 h a la semana)
            ['T', 'T', 'T', 'T', 'T', null, 'T'],   // tardes + domingo trabajado: 48 h, supera la jornada y muestra la alerta
            ['N', 'N', 'N', null, null, 'N', 'N'],  // noches
            ['P', 'P', 'P', 'P', 'P', null, null],  // jornada partida
        ];

        $svc = app(CuadroTurnoService::class);
        $dias = cal_days_in_month(CAL_GREGORIAN, $mes, $anio);

        foreach ($personas as $i => $idPerson) {
            $ciclo = $ciclos[$i % count($ciclos)];
            for ($d = 1; $d <= $dias; $d++) {
                $fecha = sprintf('%04d-%02d-%02d', $anio, $mes, $d);
                $dow = (int) date('N', strtotime($fecha)) - 1;
                $codigo = $ciclo[$dow];

                $datos = ['id_cuadro' => $cuadro, 'id_empleado' => $idPerson, 'fecha' => $fecha, 'observacion' => 'EJEMPLO']
                    + ($codigo ? ['id_plantilla' => $plantillas[$codigo]] : ['es_descanso' => true]);

                try {
                    $svc->asignarTurno($datos);
                } catch (\Throwable $e) {
                    // Un turno que no pasa la validacion de jornada se omite.
                }
            }
        }
    }
}
