<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('herr_gp_proyectos')) {
            Schema::create('herr_gp_proyectos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_empresa');
                $table->string('codigo', 20);
                $table->string('nombre', 160);
                $table->text('descripcion')->nullable();
                $table->string('estado', 20)->default('activo');
                $table->unsignedBigInteger('id_responsable')->nullable();
                $table->date('fecha_inicio')->nullable();
                $table->date('fecha_fin')->nullable();
                $table->string('color', 16)->default('#3b82f6');
                $table->unsignedBigInteger('id_creador')->nullable();
                $table->timestamps();

                $table->unique(['id_empresa', 'codigo']);
                $table->index(['id_empresa', 'estado']);
            });
        }

        if (! Schema::hasTable('herr_gp_tareas')) {
            Schema::create('herr_gp_tareas', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_empresa');
                $table->unsignedBigInteger('id_proyecto');
                $table->string('codigo', 20);
                $table->string('titulo', 200);
                $table->text('descripcion')->nullable();
                $table->string('estado', 20)->default('pendiente');
                $table->string('prioridad', 20)->default('media');
                $table->unsignedBigInteger('id_asignado')->nullable();
                $table->unsignedBigInteger('id_creador')->nullable();
                $table->date('fecha_inicio')->nullable();
                $table->date('fecha_vencimiento')->nullable();
                $table->decimal('estimacion_horas', 8, 2)->nullable();
                $table->unsignedTinyInteger('progreso')->default(0);
                $table->timestamp('completada_en')->nullable();
                $table->timestamps();

                $table->unique(['id_empresa', 'codigo']);
                $table->index(['id_empresa', 'estado']);
                $table->index(['id_proyecto', 'estado']);
                $table->index(['id_asignado', 'estado']);
                $table->index('fecha_vencimiento');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('herr_gp_tareas');
        Schema::dropIfExists('herr_gp_proyectos');
    }
};
