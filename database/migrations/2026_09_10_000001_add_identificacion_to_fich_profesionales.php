<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agrega la cédula real del profesional.
 *
 * `fich_profesionales.documento` guarda la clave del maestro de Fabric
 * (dc.VW_AD_Profesionales.Codigo, p. ej. "QJ6"), que es lo que el generador
 * envía y con lo que se relaciona la ficha. La cédula vive en otra columna de
 * Fabric (`Identificacion`), y el PDF mostraba el código en su lugar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('fich_profesionales', 'identificacion')) {
            Schema::table('fich_profesionales', function (Blueprint $table): void {
                $table->string('identificacion', 30)->nullable()->after('documento');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('fich_profesionales', 'identificacion')) {
            Schema::table('fich_profesionales', function (Blueprint $table): void {
                $table->dropColumn('identificacion');
            });
        }
    }
};
