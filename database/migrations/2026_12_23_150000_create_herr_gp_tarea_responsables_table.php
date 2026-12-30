<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permite varios responsables por tarea. Copia el responsable actual de cada
 * tarea; herr_gp_tareas.id_asignado se conserva con el primero de la lista.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('herr_gp_tarea_responsables')) {
            Schema::create('herr_gp_tarea_responsables', function (Blueprint $table) {
                $table->id();
                $table->foreignId('id_tarea')->constrained('herr_gp_tareas')->cascadeOnDelete();
                $table->unsignedBigInteger('id_usuario');

                $table->unique(['id_tarea', 'id_usuario']);
                $table->index('id_usuario');
            });
        }

        DB::table('herr_gp_tarea_responsables')->insertOrIgnoreUsing(
            ['id_tarea', 'id_usuario'],
            DB::table('herr_gp_tareas')->whereNotNull('id_asignado')->select('id', 'id_asignado')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('herr_gp_tarea_responsables');
    }
};
