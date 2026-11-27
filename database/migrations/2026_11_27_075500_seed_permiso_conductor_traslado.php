<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seg_modulos') || ! Schema::hasTable('seg_permisos')) {
            return;
        }

        $modulo = DB::table('seg_modulos')->where('codigo', 'BI-FORM-TRASLADO-ASI')->first();
        if ($modulo === null) {
            return;
        }

        $ahora = now();
        DB::table('seg_permisos')->updateOrInsert(
            ['codigo' => 'bi-form-traslado-conductor'],
            [
                'id_modulo' => $modulo->id,
                'nombre' => 'Conductor',
                'descripcion' => 'La persona aparece como opción de conductor en la hoja de traslado',
                'tipo' => 'boton',
                'orden' => 6,
                'estado' => 1,
                'updated_at' => $ahora,
                'created_at' => $ahora,
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_permisos')) {
            return;
        }

        $ids = DB::table('seg_permisos')
            ->where('codigo', 'bi-form-traslado-conductor')
            ->pluck('id');

        if ($ids->isNotEmpty() && Schema::hasTable('seg_perfil_permiso')) {
            DB::table('seg_perfil_permiso')->whereIn('id_permiso', $ids)->delete();
        }

        DB::table('seg_permisos')->where('codigo', 'bi-form-traslado-conductor')->delete();
    }
};
