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
            ['codigo' => 'bi-form-traslado-parametros'],
            [
                'id_modulo' => $modulo->id,
                'nombre' => 'Parámetros del formulario',
                'descripcion' => 'Permite modificar los campos, CUPS e IPS de la hoja de traslado',
                'tipo' => 'boton',
                'orden' => 7,
                'estado' => 1,
                'updated_at' => $ahora,
                'created_at' => $ahora,
            ]
        );

        if (! Schema::hasTable('seg_perfiles') || ! Schema::hasTable('seg_perfil_permiso')) {
            return;
        }

        $visible = DB::table('seg_permisos')->where('codigo', 'traslado-asistencial-visible')->first();
        $permiso = DB::table('seg_permisos')->where('codigo', 'bi-form-traslado-parametros')->first();
        if ($visible === null || $permiso === null) {
            return;
        }

        $perfiles = DB::table('seg_perfil_permiso')
            ->where('id_permiso', $visible->id)
            ->pluck('id_perfil');

        foreach ($perfiles as $idPerfil) {
            $existe = DB::table('seg_perfil_permiso')
                ->where('id_perfil', $idPerfil)
                ->where('id_permiso', $permiso->id)
                ->exists();
            if ($existe) {
                continue;
            }
            DB::table('seg_perfil_permiso')->insert([
                'id_perfil' => $idPerfil,
                'id_permiso' => $permiso->id,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_permisos')) {
            return;
        }

        $ids = DB::table('seg_permisos')
            ->where('codigo', 'bi-form-traslado-parametros')
            ->pluck('id');

        if ($ids->isNotEmpty() && Schema::hasTable('seg_perfil_permiso')) {
            DB::table('seg_perfil_permiso')->whereIn('id_permiso', $ids)->delete();
        }

        DB::table('seg_permisos')->where('codigo', 'bi-form-traslado-parametros')->delete();
    }
};
