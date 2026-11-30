<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('glpi_teams_destinos', function (Blueprint $table) {
            $table->json('dias')->nullable()->after('hora');
        });
    }

    public function down(): void
    {
        Schema::table('glpi_teams_destinos', function (Blueprint $table) {
            $table->dropColumn('dias');
        });
    }
};
