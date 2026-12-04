<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega perfil de jornada obligatorio a config_person_tercero.
 *
 * El perfil indica si la persona es Asistencial, Administrativo, etc.
 * Es obligatorio para que el cuadro de turnos aplique las reglas correctas
 * de jornada (horas máx/día, horas máx/semana, descansos).
 *
 * La relación es:
 *   config_person_tercero.id_perfil_jornada → humtal_perfiles_jornada.id
 *
 * No es NOT NULL para no romper registros existentes; se pide en el formulario
 * de personas como campo requerido para empleados nuevos o editados.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('config_person_tercero', 'id_perfil_jornada')) {
            return;
        }

        Schema::table('config_person_tercero', function (Blueprint $table): void {
            $table->unsignedBigInteger('id_perfil_jornada')
                  ->nullable()
                  ->after('id_cargo')
                  ->comment('Perfil de jornada (Asistencial/Administrativo/…). Obligatorio para empleados en cuadro de turnos.');

            $table->foreign('id_perfil_jornada')
                  ->references('id')
                  ->on('humtal_perfiles_jornada')
                  ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('config_person_tercero', function (Blueprint $table): void {
            $table->dropForeign(['id_perfil_jornada']);
            $table->dropColumn('id_perfil_jornada');
        });
    }
};
