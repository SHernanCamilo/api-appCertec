<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La migración 2026_08_28_000001 quedó registrada, pero en esta base
 * config_person_tercero no tiene contrato ni las fechas del contrato.
 * El alta y la edición del empleado escriben esas columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('config_person_tercero')) {
            return;
        }

        if (!Schema::hasColumn('config_person_tercero', 'contrato')) {
            Schema::table('config_person_tercero', function (Blueprint $table) {
                $table->string('contrato', 150)->nullable()->after('telefono');
            });
        }

        if (!Schema::hasColumn('config_person_tercero', 'fecha_inicio_contrato')) {
            Schema::table('config_person_tercero', function (Blueprint $table) {
                $table->date('fecha_inicio_contrato')->nullable()->after('contrato');
            });
        }

        if (!Schema::hasColumn('config_person_tercero', 'fecha_fin_contrato')) {
            Schema::table('config_person_tercero', function (Blueprint $table) {
                $table->date('fecha_fin_contrato')->nullable()->after('fecha_inicio_contrato');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('config_person_tercero')) {
            return;
        }

        $columnas = [];

        foreach (['fecha_fin_contrato', 'fecha_inicio_contrato', 'contrato'] as $columna) {
            if (Schema::hasColumn('config_person_tercero', $columna)) {
                $columnas[] = $columna;
            }
        }

        if ($columnas === []) {
            return;
        }

        Schema::table('config_person_tercero', function (Blueprint $table) use ($columnas) {
            $table->dropColumn($columnas);
        });
    }
};
