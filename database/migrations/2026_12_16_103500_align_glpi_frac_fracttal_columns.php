<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('glpiFrac_formulario_c') && Schema::hasColumn('glpiFrac_formulario_c', 'glpi_user_id')) {
            $tipo = $this->columnType('glpiFrac_formulario_c', 'glpi_user_id');
            if ($tipo !== null && !str_contains(strtolower($tipo), 'char')) {
                DB::statement('ALTER TABLE `glpiFrac_formulario_c` MODIFY `glpi_user_id` VARCHAR(50) NULL');
            }
        }

        if (Schema::hasTable('glpiFrac_formulario_d') && Schema::hasColumn('glpiFrac_formulario_d', 'estado')) {
            $tipo = $this->columnType('glpiFrac_formulario_d', 'estado');
            if ($tipo !== null && !str_contains(strtolower($tipo), 'int')) {
                DB::table('glpiFrac_formulario_d')->where('estado', 'pendiente')->update(['estado' => '0']);
                DB::table('glpiFrac_formulario_d')->where('estado', 'enviado')->update(['estado' => '2']);
                DB::table('glpiFrac_formulario_d')->whereIn('estado', ['error', 'rechazado'])->update(['estado' => '1']);
                DB::table('glpiFrac_formulario_d')
                    ->whereNotNull('estado')
                    ->whereNotIn('estado', ['0', '1', '2', '3', '4'])
                    ->update(['estado' => null]);

                DB::statement('ALTER TABLE `glpiFrac_formulario_d` MODIFY `estado` TINYINT UNSIGNED NULL');
            }
        }

        if (Schema::hasTable('glpiFrac_respuesta_fracttals') && Schema::hasColumn('glpiFrac_respuesta_fracttals', 'tipo_respuesta')) {
            $tipo = $this->columnType('glpiFrac_respuesta_fracttals', 'tipo_respuesta');
            if ($tipo !== null && !str_contains(strtolower($tipo), 'int')) {
                DB::table('glpiFrac_respuesta_fracttals')
                    ->whereNotNull('tipo_respuesta')
                    ->whereNotIn('tipo_respuesta', ['1', '2', '3'])
                    ->update(['tipo_respuesta' => null]);

                DB::statement('ALTER TABLE `glpiFrac_respuesta_fracttals` MODIFY `tipo_respuesta` TINYINT UNSIGNED NULL');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('glpiFrac_formulario_c') && Schema::hasColumn('glpiFrac_formulario_c', 'glpi_user_id')) {
            DB::statement('ALTER TABLE `glpiFrac_formulario_c` MODIFY `glpi_user_id` INT NULL');
        }

        if (Schema::hasTable('glpiFrac_formulario_d') && Schema::hasColumn('glpiFrac_formulario_d', 'estado')) {
            DB::statement('ALTER TABLE `glpiFrac_formulario_d` MODIFY `estado` VARCHAR(50) NULL');
        }

        if (Schema::hasTable('glpiFrac_respuesta_fracttals') && Schema::hasColumn('glpiFrac_respuesta_fracttals', 'tipo_respuesta')) {
            DB::statement('ALTER TABLE `glpiFrac_respuesta_fracttals` MODIFY `tipo_respuesta` VARCHAR(100) NULL');
        }
    }

    private function columnType(string $table, string $column): ?string
    {
        $row = DB::selectOne('SHOW COLUMNS FROM `' . $table . '` WHERE Field = ?', [$column]);

        return $row->Type ?? null;
    }
};
