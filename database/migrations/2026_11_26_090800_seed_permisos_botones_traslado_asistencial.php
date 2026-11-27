<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODULO = 'BI-FORM-TRASLADO-ASI';

    private const VISIBLE = 'traslado-asistencial-visible';

    /** @var list<array{codigo: string, nombre: string, orden: int}> */
    private const BOTONES = [
        ['codigo' => 'bi-form-traslado-guardar', 'nombre' => 'Guardar traslado', 'orden' => 1],
        ['codigo' => 'bi-form-traslado-confirmar', 'nombre' => 'Confirmar traslado', 'orden' => 2],
        ['codigo' => 'bi-form-traslado-excel', 'nombre' => 'Exportar traslado a Excel', 'orden' => 3],
        ['codigo' => 'bi-form-traslado-pdf', 'nombre' => 'Exportar traslado a PDF', 'orden' => 4],
        ['codigo' => 'bi-form-traslado-consentimiento', 'nombre' => 'Descargar consentimiento', 'orden' => 5],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('seg_modulos') || ! Schema::hasTable('seg_permisos')) {
            return;
        }

        $modulo = DB::table('seg_modulos')->where('codigo', self::MODULO)->first();
        if ($modulo === null) {
            return;
        }

        $ahora = now();
        foreach (self::BOTONES as $boton) {
            DB::table('seg_permisos')->updateOrInsert(
                ['codigo' => $boton['codigo']],
                [
                    'id_modulo' => $modulo->id,
                    'nombre' => $boton['nombre'],
                    'descripcion' => 'Botón de la hoja de traslado asistencial',
                    'tipo' => 'boton',
                    'orden' => $boton['orden'],
                    'estado' => 1,
                    'updated_at' => $ahora,
                    'created_at' => $ahora,
                ]
            );
        }

        if (! Schema::hasTable('seg_perfiles') || ! Schema::hasTable('seg_perfil_permiso')) {
            return;
        }

        $visible = DB::table('seg_permisos')->where('codigo', self::VISIBLE)->first();
        $perfiles = collect();
        if ($visible) {
            $perfiles = DB::table('seg_perfil_permiso')
                ->where('id_permiso', $visible->id)
                ->pluck('id_perfil');
        }

        $ids = DB::table('seg_permisos')
            ->whereIn('codigo', array_column(self::BOTONES, 'codigo'))
            ->pluck('id');

        foreach ($perfiles as $idPerfil) {
            foreach ($ids as $idPermiso) {
                $existe = DB::table('seg_perfil_permiso')
                    ->where('id_perfil', $idPerfil)
                    ->where('id_permiso', $idPermiso)
                    ->exists();
                if ($existe) {
                    continue;
                }
                DB::table('seg_perfil_permiso')->insert([
                    'id_perfil' => $idPerfil,
                    'id_permiso' => $idPermiso,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_permisos')) {
            return;
        }

        $ids = DB::table('seg_permisos')
            ->whereIn('codigo', array_column(self::BOTONES, 'codigo'))
            ->pluck('id');

        if ($ids->isNotEmpty() && Schema::hasTable('seg_perfil_permiso')) {
            DB::table('seg_perfil_permiso')->whereIn('id_permiso', $ids)->delete();
        }

        DB::table('seg_permisos')
            ->whereIn('codigo', array_column(self::BOTONES, 'codigo'))
            ->delete();
    }
};
