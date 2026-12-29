<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dominios permitidos centralizados en el control: cada dominio indica si habilita el inicio de sesión
 * con Microsoft y si puede actualizar desde Excel (enlaces OData). Los existentes quedan con ambos,
 * que es como funcionan hoy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('control')->table('empresa_dominios', function (Blueprint $table) {
            if (! Schema::connection('control')->hasColumn('empresa_dominios', 'permite_login')) {
                $table->boolean('permite_login')->default(true)->after('activo');
            }
            if (! Schema::connection('control')->hasColumn('empresa_dominios', 'permite_odata')) {
                $table->boolean('permite_odata')->default(true)->after('permite_login');
            }
        });
    }

    public function down(): void
    {
        Schema::connection('control')->table('empresa_dominios', function (Blueprint $table) {
            $table->dropColumn(['permite_login', 'permite_odata']);
        });
    }
};
