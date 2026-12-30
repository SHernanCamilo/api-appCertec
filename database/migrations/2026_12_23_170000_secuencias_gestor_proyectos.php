<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deja el código de proyecto y de tarea del Gestor de Proyectos
 * en Secuencia Numérica, con ámbito de empresa.
 *
 * Configuración (HERR-GP-CONFIG) numera proyectos: PRJ-001.
 * Tareas del equipo (HERR-GP-TAREAS) numera tareas y subtareas: TASK-001.
 * El siguiente número arranca después del código más alto que ya exista.
 */
return new class extends Migration
{
    private const PATRON_PROYECTO = 'Proyecto gestor';
    private const PATRON_TAREA = 'Tarea gestor';

    public function up(): void
    {
        if (! Schema::hasTable('config_sec_secuencias')
            || ! Schema::hasTable('config_sec_patrones')
            || ! Schema::hasTable('config_sec_detalles')
            || ! Schema::hasTable('seg_modulos')
            || ! Schema::hasTable('ent_empresas')) {
            return;
        }

        $moduloProyecto = DB::table('seg_modulos')->where('codigo', 'HERR-GP-CONFIG')->value('id');
        $moduloTarea = DB::table('seg_modulos')->where('codigo', 'HERR-GP-TAREAS')->value('id');
        if (! $moduloProyecto || ! $moduloTarea) {
            return;
        }

        $userId = DB::table('users')->min('id');
        $ahora = now();

        foreach (DB::table('ent_empresas')->pluck('id') as $empresaId) {
            $empresaId = (int) $empresaId;
            $this->asegurarSecuencia(
                $empresaId,
                (int) $moduloProyecto,
                self::PATRON_PROYECTO,
                'PRJ-###',
                'Código de proyecto del Gestor de Proyectos',
                $this->siguienteDesde('herr_gp_proyectos', $empresaId, 'PRJ'),
                $userId,
                $ahora
            );
            $this->asegurarSecuencia(
                $empresaId,
                (int) $moduloTarea,
                self::PATRON_TAREA,
                'TASK-###',
                'Código de tarea y subtarea del Gestor de Proyectos',
                $this->siguienteDesde('herr_gp_tareas', $empresaId, 'TASK'),
                $userId,
                $ahora
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('config_sec_secuencias')) {
            return;
        }

        $modulos = DB::table('seg_modulos')
            ->whereIn('codigo', ['HERR-GP-CONFIG', 'HERR-GP-TAREAS'])
            ->pluck('id');

        $secuencias = DB::table('config_sec_secuencias')
            ->whereIn('modulo_id', $modulos)
            ->whereNull('proceso_id')
            ->pluck('id');

        DB::table('config_sec_detalles')->whereIn('secuencia_id', $secuencias)->delete();
        DB::table('config_sec_secuencias')->whereIn('id', $secuencias)->delete();
        DB::table('config_sec_patrones')->whereIn('nombre', [self::PATRON_PROYECTO, self::PATRON_TAREA])->delete();
    }

    private function asegurarSecuencia(
        int $empresaId,
        int $moduloId,
        string $nombrePatron,
        string $patron,
        string $descripcion,
        int $siguiente,
        mixed $userId,
        mixed $ahora
    ): void {
        $patronId = DB::table('config_sec_patrones')
            ->where('empresa_id', $empresaId)
            ->where('nombre', $nombrePatron)
            ->whereNull('deleted_at')
            ->value('id');

        if ($patronId === null) {
            $patronId = DB::table('config_sec_patrones')->insertGetId([
                'empresa_id' => $empresaId,
                'nombre' => $nombrePatron,
                'patron' => $patron,
                'descripcion' => $descripcion,
                'estado' => 1,
                'created_by' => $userId,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        $secuenciaId = DB::table('config_sec_secuencias')
            ->where('empresa_id', $empresaId)
            ->where('modulo_id', $moduloId)
            ->whereNull('proceso_id')
            ->whereNull('deleted_at')
            ->value('id');

        if ($secuenciaId === null) {
            $secuenciaId = DB::table('config_sec_secuencias')->insertGetId([
                'empresa_id' => $empresaId,
                'modulo_id' => $moduloId,
                'proceso_id' => null,
                'es_manual' => 0,
                'ambito' => 'empresa',
                'es_secuencial' => 1,
                'rango' => 3,
                'estado' => 1,
                'created_by' => $userId,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        $detalle = DB::table('config_sec_detalles')
            ->where('secuencia_id', $secuenciaId)
            ->whereNull('deleted_at')
            ->first();

        if ($detalle === null) {
            DB::table('config_sec_detalles')->insert([
                'secuencia_id' => $secuenciaId,
                'patron_id' => $patronId,
                'sucursal_id' => null,
                'sede_id' => null,
                'siguiente_numero' => $siguiente,
                'estado' => 1,
                'created_by' => $userId,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            return;
        }

        if ((int) $detalle->siguiente_numero < $siguiente) {
            DB::table('config_sec_detalles')->where('id', $detalle->id)->update([
                'siguiente_numero' => $siguiente,
                'updated_at' => $ahora,
            ]);
        }
    }

    private function siguienteDesde(string $tabla, int $empresaId, string $prefijo): int
    {
        if (! Schema::hasTable($tabla)) {
            return 1;
        }

        $ultimo = DB::table($tabla)
            ->where('id_empresa', $empresaId)
            ->where('codigo', 'like', $prefijo . '-%')
            ->max(DB::raw("CAST(SUBSTRING_INDEX(codigo, '-', -1) AS UNSIGNED)"));

        return ((int) $ultimo) + 1;
    }
};
