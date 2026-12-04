<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 1) Parametros de validacion en humtal_parametros_jornada (descansos y tope de horas extras).
 * 2) Tabla humtal_ct_cambio_turno: trazabilidad de intercambios y coberturas de turno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('humtal_parametros_jornada', function (Blueprint $table) {
            if (!Schema::hasColumn('humtal_parametros_jornada', 'horas_extra_max_dia')) {
                $table->decimal('horas_extra_max_dia', 4, 2)->default(2)->after('horas_max_mes')
                    ->comment('Tope legal de horas extras por dia');
                $table->decimal('horas_extra_max_semana', 5, 2)->default(12)->after('horas_extra_max_dia')
                    ->comment('Tope legal de horas extras por semana');
                $table->decimal('descanso_min_entre_turnos_horas', 4, 2)->nullable()->default(8)->after('horas_extra_max_semana')
                    ->comment('Horas minimas entre el fin de un turno y el inicio del siguiente. NULL = no validar');
                $table->unsignedTinyInteger('dias_descanso_min_semana')->default(1)->after('descanso_min_entre_turnos_horas')
                    ->comment('Dias de descanso minimos por semana. 0 = no validar');
            }
        });

        Schema::create('humtal_ct_cambio_turno', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_cuadro');
            $table->unsignedBigInteger('id_unidad_funcional')->nullable();
            $table->enum('tipo', ['intercambio', 'cobertura']);
            $table->date('fecha');
            $table->unsignedBigInteger('id_person_origen')->comment('config_person_tercero.id que cede o cubre');
            $table->unsignedBigInteger('id_person_destino')->comment('config_person_tercero.id que recibe');
            $table->json('turno_origen_antes')->nullable();
            $table->json('turno_origen_despues')->nullable();
            $table->json('turno_destino_antes')->nullable();
            $table->json('turno_destino_despues')->nullable();
            $table->string('motivo', 255);
            $table->enum('estado', ['aplicado', 'revertido'])->default('aplicado');
            $table->char('lote', 36)->nullable()->comment('Mismo lote que las filas de humtal_ct_auditoria');
            $table->unsignedBigInteger('id_user')->nullable()->comment('users.id que registro el cambio');
            $table->timestamps();

            $table->foreign('id_cuadro', 'fk_ct_cambio_cuadro')->references('id')->on('humtal_ct_cuadro')->cascadeOnDelete();
            $table->foreign('id_person_origen', 'fk_ct_cambio_origen')->references('id')->on('config_person_tercero');
            $table->foreign('id_person_destino', 'fk_ct_cambio_destino')->references('id')->on('config_person_tercero');
            $table->foreign('id_user', 'fk_ct_cambio_user')->references('id')->on('users')->nullOnDelete();

            $table->index(['id_cuadro', 'fecha'], 'idx_ct_cambio_cuadro_fecha');
            $table->index(['id_person_origen', 'fecha'], 'idx_ct_cambio_origen');
            $table->index(['id_person_destino', 'fecha'], 'idx_ct_cambio_destino');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('humtal_ct_cambio_turno');

        Schema::table('humtal_parametros_jornada', function (Blueprint $table) {
            foreach (['dias_descanso_min_semana', 'descanso_min_entre_turnos_horas', 'horas_extra_max_semana', 'horas_extra_max_dia'] as $col) {
                if (Schema::hasColumn('humtal_parametros_jornada', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
