<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('humtal_ct_cambio_solicitud', function (Blueprint $table): void {
            if (!Schema::hasColumn('humtal_ct_cambio_solicitud', 'error_aplicacion')) {
                $table->string('error_aplicacion', 500)->nullable()->after('id_cambio_turno')
                    ->comment('Motivo por el que no se pudo aplicar al cuadro una solicitud aprobada por ambas partes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('humtal_ct_cambio_solicitud', function (Blueprint $table): void {
            if (Schema::hasColumn('humtal_ct_cambio_solicitud', 'error_aplicacion')) {
                $table->dropColumn('error_aplicacion');
            }
        });
    }
};
