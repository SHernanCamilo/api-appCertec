<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega referencia de perfil de jornada a config_cargo.
 *
 * Esta FK es INFORMATIVA: indica qué perfil de jornada recomienda
 * la organización para ese cargo (ej. ASISTENCIAL → turno 12h,
 * ADMINISTRATIVO → 8h fijo). No afecta validaciones del cuadro;
 * solo sirve para pre-rellenar el formulario de parámetros.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('config_cargo', 'id_perfil_jornada')) {
            return; // idempotente
        }

        Schema::table('config_cargo', function (Blueprint $table): void {
            $table->unsignedBigInteger('id_perfil_jornada')
                  ->nullable()
                  ->after('descripcion')
                  ->comment('Perfil de jornada informativo. FK a humtal_perfiles_jornada.');

            $table->foreign('id_perfil_jornada')
                  ->references('id')
                  ->on('humtal_perfiles_jornada')
                  ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('config_cargo', function (Blueprint $table): void {
            $table->dropForeign(['id_perfil_jornada']);
            $table->dropColumn('id_perfil_jornada');
        });
    }
};
