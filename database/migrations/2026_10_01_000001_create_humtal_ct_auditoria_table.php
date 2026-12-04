<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitacora del Cuadro de Turnos.
 *
 * Guarda quien (id_user) hizo que, sobre que persona (id_person, config_person_tercero),
 * en que cuadro y con que valores antes/despues. No lleva FK a cuadro/asignacion
 * a proposito: el historial debe sobrevivir cuando se elimina el cuadro.
 * `lote` agrupa las filas de una misma operacion (carga masiva, eliminacion del mes)
 * para saber cuantas veces se cargo un cuadro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('humtal_ct_auditoria', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('id_cuadro')->nullable();
            $table->unsignedBigInteger('id_unidad_funcional')->nullable();
            $table->unsignedBigInteger('id_person')->nullable()->comment('config_person_tercero.id afectado');
            $table->string('entidad', 30)->comment('asignacion, cuadro, novedad, ...');
            $table->unsignedBigInteger('id_entidad')->nullable();
            $table->string('accion', 30)->comment('crear, actualizar, eliminar, publicar, cerrar, carga_masiva, ...');
            $table->char('lote', 36)->nullable();
            $table->date('fecha_dato')->nullable()->comment('Fecha del turno afectado');
            $table->json('datos_antes')->nullable();
            $table->json('datos_despues')->nullable();
            $table->unsignedBigInteger('id_user')->nullable()->comment('users.id que ejecuto la accion');
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['id_cuadro', 'created_at'], 'idx_ct_aud_cuadro');
            $table->index(['id_person', 'fecha_dato'], 'idx_ct_aud_person');
            $table->index(['entidad', 'id_entidad'], 'idx_ct_aud_entidad');
            $table->index('lote', 'idx_ct_aud_lote');
            $table->index(['id_user', 'created_at'], 'idx_ct_aud_user');
            $table->index(['id_unidad_funcional', 'created_at'], 'idx_ct_aud_unidad');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('humtal_ct_auditoria');
    }
};
