<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('glpiFrac_formulario_c')) {
            return;
        }

        Schema::table('glpiFrac_formulario_c', function (Blueprint $table) {
            if (!Schema::hasColumn('glpiFrac_formulario_c', 'integration_code')) {
                $table->string('integration_code', 30)->nullable()->after('glpi_observacion');
                $table->index('integration_code');
            }
            if (!Schema::hasColumn('glpiFrac_formulario_c', 'glpi_origen')) {
                $table->string('glpi_origen', 255)->nullable()->after('integration_code');
                $table->index('glpi_origen');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('glpiFrac_formulario_c')) {
            return;
        }

        Schema::table('glpiFrac_formulario_c', function (Blueprint $table) {
            if (Schema::hasColumn('glpiFrac_formulario_c', 'glpi_origen')) {
                $table->dropIndex(['glpi_origen']);
                $table->dropColumn('glpi_origen');
            }
            if (Schema::hasColumn('glpiFrac_formulario_c', 'integration_code')) {
                $table->dropIndex(['integration_code']);
                $table->dropColumn('integration_code');
            }
        });
    }
};
