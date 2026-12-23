<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distingue la toma hecha en JadeOne del histórico de la versión anterior.
 * Inventario general solo lista y consulta origen jadeone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
            $table->string('origen', 20)->default('jadeone')->after('estado')
                ->comment('jadeone toma en la app, historico carga de la version anterior');
            $table->index(['origen', 'estado', 'periodo'], 'inv_ropa_inv_origen_periodo');
        });
    }

    public function down(): void
    {
        Schema::table('inv_ropa_inventarios', function (Blueprint $table) {
            $table->dropIndex('inv_ropa_inv_origen_periodo');
            $table->dropColumn('origen');
        });
    }
};
