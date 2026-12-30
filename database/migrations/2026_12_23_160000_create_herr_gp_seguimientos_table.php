<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimientos de una tarea, separados del historial automático.
 * Copia los comentarios ya escritos como seguimientos de tipo avance.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('herr_gp_seguimientos')) {
            Schema::create('herr_gp_seguimientos', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_empresa');
                $table->foreignId('id_tarea')->constrained('herr_gp_tareas')->cascadeOnDelete();
                $table->unsignedBigInteger('id_usuario')->nullable();
                $table->string('tipo', 20);
                $table->text('detalle');
                $table->date('proximo_en')->nullable();
                $table->unsignedBigInteger('id_actividad')->nullable();
                $table->timestamps();

                $table->index(['id_tarea', 'id']);
                $table->index(['id_empresa', 'proximo_en']);
            });
        }

        $comentarios = DB::table('herr_gp_actividades')
            ->where('tipo', 'comentario')
            ->whereNotNull('id_tarea')
            ->whereNotIn('id', DB::table('herr_gp_seguimientos')->whereNotNull('id_actividad')->pluck('id_actividad'))
            ->get();

        foreach ($comentarios as $comentario) {
            DB::table('herr_gp_seguimientos')->insert([
                'id_empresa' => $comentario->id_empresa,
                'id_tarea' => $comentario->id_tarea,
                'id_usuario' => $comentario->id_usuario,
                'tipo' => 'avance',
                'detalle' => $comentario->detalle ?? '',
                'proximo_en' => null,
                'id_actividad' => $comentario->id,
                'created_at' => $comentario->created_at,
                'updated_at' => $comentario->updated_at,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('herr_gp_seguimientos');
    }
};
