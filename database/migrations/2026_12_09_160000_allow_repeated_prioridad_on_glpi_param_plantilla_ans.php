<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario permite hasta 20 ANS y las 4 prioridades ya vienen cargadas.
 * El índice único (plantilla_id, prioridad) hacía fallar el guardado al agregar
 * una fila extra de una prioridad que ya existía.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('glpi_param_plantilla_ans')) {
            return;
        }

        $indexes = Schema::getIndexListing('glpi_param_plantilla_ans');

        // MySQL usa el índice único como soporte de la FK de plantilla_id.
        // Hay que crear el índice nuevo antes de soltar el único.
        if (! in_array('idx_glpi_param_ans_prioridad', $indexes, true)) {
            Schema::table('glpi_param_plantilla_ans', function (Blueprint $table): void {
                $table->index(['plantilla_id', 'prioridad'], 'idx_glpi_param_ans_prioridad');
            });
        }

        if (in_array('uk_glpi_param_ans_prioridad', $indexes, true)) {
            Schema::table('glpi_param_plantilla_ans', function (Blueprint $table): void {
                $table->dropUnique('uk_glpi_param_ans_prioridad');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('glpi_param_plantilla_ans')) {
            return;
        }

        $indexes = Schema::getIndexListing('glpi_param_plantilla_ans');

        if (! in_array('uk_glpi_param_ans_prioridad', $indexes, true)) {
            Schema::table('glpi_param_plantilla_ans', function (Blueprint $table): void {
                $table->unique(['plantilla_id', 'prioridad'], 'uk_glpi_param_ans_prioridad');
            });
        }

        if (in_array('idx_glpi_param_ans_prioridad', $indexes, true)) {
            Schema::table('glpi_param_plantilla_ans', function (Blueprint $table): void {
                $table->dropIndex('idx_glpi_param_ans_prioridad');
            });
        }
    }
};
