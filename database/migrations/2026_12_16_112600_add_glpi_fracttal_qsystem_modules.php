<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('seg_modulos')) {
            return;
        }

        $padre = DB::table('seg_modulos')->where('codigo', 'INV-FRACTTAL')->first();
        $actual = DB::table('seg_modulos')->where('codigo', 'INV-FRACTTAL-GLPI')->first();
        if ($actual) {
            DB::table('seg_modulos')->where('id', $actual->id)->update([
                'nombre' => 'Integración GLPI - Fracttal OLD',
                'descripcion' => 'Plugin anterior. Envía el ticket de GLPI a Fracttal.',
                'updated_at' => now(),
            ]);
        }

        if (!$padre) {
            return;
        }

        $this->crear('INV-GLPI-FRACT', 'Integración GLPI - Fracttal', 'Plugin nuevo. El ticket elige Fracttal.', 'bi bi-arrow-repeat', '/inventario/interfazFracttal/glpiFracttal', 1, $padre);
        $this->crear('INV-GLPI-QSYS', 'Integración GLPI - QSystem', 'Plugin nuevo. El ticket elige QSystem.', 'bi bi-hdd-network', '/inventario/interfazFracttal/glpiQsystem', 2, $padre);

        Cache::increment('sidebar_cache_version');
    }

    public function down(): void
    {
        if (!Schema::hasTable('seg_modulos')) {
            return;
        }

        DB::table('seg_modulos')->where('codigo', 'INV-FRACTTAL-GLPI')->update([
            'nombre' => 'Dashboard Fracttal-GLPI',
            'updated_at' => now(),
        ]);

        foreach (['INV-GLPI-FRACT', 'INV-GLPI-QSYS'] as $codigo) {
            $modulo = DB::table('seg_modulos')->where('codigo', $codigo)->first();
            if (!$modulo) {
                continue;
            }
            if (Schema::hasTable('seg_permisos')) {
                $permisos = DB::table('seg_permisos')->where('id_modulo', $modulo->id)->pluck('id');
                if ($permisos->isNotEmpty() && Schema::hasTable('seg_perfil_permiso')) {
                    DB::table('seg_perfil_permiso')->whereIn('id_permiso', $permisos)->delete();
                }
                DB::table('seg_permisos')->whereIn('id', $permisos)->delete();
            }
            DB::table('seg_modulos')->where('id', $modulo->id)->delete();
        }

        Cache::increment('sidebar_cache_version');
    }

    private function crear(string $codigo, string $nombre, string $descripcion, string $icono, string $ruta, int $orden, object $padre): void
    {
        $ahora = now();
        $modulo = DB::table('seg_modulos')->where('codigo', $codigo)->first();
        if (!$modulo) {
            $id = DB::table('seg_modulos')->insertGetId([
                'id_modulo_padre' => $padre->id,
                'nombre' => $nombre,
                'codigo' => $codigo,
                'descripcion' => $descripcion,
                'icono' => $icono,
                'ruta' => $ruta,
                'orden' => $orden,
                'nivel' => ((int) $padre->nivel) + 1,
                'estado' => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        } else {
            $id = $modulo->id;
            DB::table('seg_modulos')->where('id', $id)->update([
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'icono' => $icono,
                'ruta' => $ruta,
                'orden' => $orden,
                'estado' => 1,
                'updated_at' => $ahora,
            ]);
        }

        if (!Schema::hasTable('seg_permisos')) {
            return;
        }

        $permisoCodigo = strtolower($codigo) . '-visible';
        $permiso = DB::table('seg_permisos')->where('codigo', $permisoCodigo)->first();
        if (!$permiso) {
            $permisoId = DB::table('seg_permisos')->insertGetId([
                'id_modulo' => $id,
                'nombre' => 'Visible en menú',
                'codigo' => $permisoCodigo,
                'descripcion' => $descripcion,
                'tipo' => 'menu',
                'orden' => 0,
                'estado' => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        } else {
            $permisoId = $permiso->id;
        }

        if (!Schema::hasTable('seg_perfil_permiso')) {
            return;
        }

        $perfiles = DB::table('seg_perfil_permiso as pp')
            ->join('seg_permisos as p', 'p.id', '=', 'pp.id_permiso')
            ->where('p.codigo', 'dashboard-fracttal-glpi-visible')
            ->pluck('pp.id_perfil');

        foreach ($perfiles as $idPerfil) {
            $existe = DB::table('seg_perfil_permiso')
                ->where('id_perfil', $idPerfil)
                ->where('id_permiso', $permisoId)
                ->exists();
            if ($existe) {
                continue;
            }
            DB::table('seg_perfil_permiso')->insert([
                'id_perfil' => $idPerfil,
                'id_permiso' => $permisoId,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }
};
