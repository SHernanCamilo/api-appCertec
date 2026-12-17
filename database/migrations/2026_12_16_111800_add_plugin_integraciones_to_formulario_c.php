<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $tabla = $this->tablaReal('glpiFrac_formulario_c');
        if ($tabla === null) {
            return;
        }

        if (!$this->tieneColumna($tabla, 'integration_code')) {
            DB::statement("ALTER TABLE `{$tabla}` ADD `integration_code` VARCHAR(30) NULL AFTER `glpi_observacion`");
            DB::statement("ALTER TABLE `{$tabla}` ADD INDEX `{$tabla}_integration_code_index` (`integration_code`)");
        }

        if (!$this->tieneColumna($tabla, 'glpi_origen')) {
            DB::statement("ALTER TABLE `{$tabla}` ADD `glpi_origen` VARCHAR(255) NULL AFTER `integration_code`");
            DB::statement("ALTER TABLE `{$tabla}` ADD INDEX `{$tabla}_glpi_origen_index` (`glpi_origen`)");
        }
    }

    public function down(): void
    {
        $tabla = $this->tablaReal('glpiFrac_formulario_c');
        if ($tabla === null) {
            return;
        }

        if ($this->tieneColumna($tabla, 'glpi_origen')) {
            DB::statement("ALTER TABLE `{$tabla}` DROP INDEX `{$tabla}_glpi_origen_index`");
            DB::statement("ALTER TABLE `{$tabla}` DROP COLUMN `glpi_origen`");
        }

        if ($this->tieneColumna($tabla, 'integration_code')) {
            DB::statement("ALTER TABLE `{$tabla}` DROP INDEX `{$tabla}_integration_code_index`");
            DB::statement("ALTER TABLE `{$tabla}` DROP COLUMN `integration_code`");
        }
    }

    private function tablaReal(string $nombre): ?string
    {
        $fila = DB::selectOne(
            'SELECT TABLE_NAME AS nombre
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?',
            [$nombre]
        );

        return $fila->nombre ?? null;
    }

    private function tieneColumna(string $tabla, string $columna): bool
    {
        $fila = DB::selectOne(
            'SELECT COLUMN_NAME AS nombre
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?',
            [$tabla, $columna]
        );

        return $fila !== null;
    }
};
