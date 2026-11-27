<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('org_proveedores_salud')) {
            Schema::create('org_proveedores_salud', function (Blueprint $table) {
                $table->id();
                $table->string('codigo_reps', 40);
                $table->string('nombre', 255);
                $table->string('departamento', 120);
                $table->string('municipio', 120);
                $table->timestamps();

                $table->unique('codigo_reps');
                $table->index(['departamento', 'municipio']);
            });
        }

        if (! Schema::hasTable('seg_modulos')) {
            return;
        }

        $ahora = now();
        $modulo = DB::table('seg_modulos')->where('codigo', 'ORG_PROV_SALUD')->first();

        if ($modulo === null) {
            $padre = DB::table('seg_modulos')->where('codigo', 'ORG_EMP')->first();
            if ($padre === null) {
                $padre = DB::table('seg_modulos')
                    ->where('nombre', 'Empresas')
                    ->where('ruta', 'like', '%organizacion%')
                    ->first();
            }

            $orden = 10;
            if ($padre) {
                $maximo = DB::table('seg_modulos')->where('id_modulo_padre', $padre->id)->max('orden');
                $orden = ((int) $maximo) + 1;
            }

            DB::table('seg_modulos')->insert([
                'id_modulo_padre' => $padre->id ?? null,
                'nombre' => 'Proveedores de salud',
                'codigo' => 'ORG_PROV_SALUD',
                'descripcion' => 'Instituciones organizadas por código REPS, nombre, departamento y municipio',
                'icono' => 'hospital',
                'ruta' => '/organizacion/empresa/proveedores-salud',
                'orden' => $orden,
                'nivel' => $padre ? ((int) $padre->nivel + 1) : 2,
                'estado' => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            $modulo = DB::table('seg_modulos')->where('codigo', 'ORG_PROV_SALUD')->first();
        }

        if (Schema::hasTable('seg_perfiles')) {
            $perfil = DB::table('seg_perfiles')->where('codigo', 'org-prov-salud')->first();
            if ($perfil === null) {
                $perfilId = DB::table('seg_perfiles')->insertGetId([
                    'nombre' => 'Proveedores de salud',
                    'codigo' => 'org-prov-salud',
                    'id_modulo' => $modulo->id,
                    'descripcion' => 'Consulta y mantenimiento de proveedores de salud',
                    'puede_crear' => 1,
                    'puede_leer' => 1,
                    'puede_editar' => 1,
                    'puede_eliminar' => 1,
                    'estado' => 1,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            } else {
                $perfilId = $perfil->id;
                DB::table('seg_perfiles')->where('id', $perfilId)->update([
                    'id_modulo' => $modulo->id,
                    'puede_leer' => 1,
                    'estado' => 1,
                    'updated_at' => $ahora,
                ]);
            }

            if (Schema::hasTable('seg_rol_perfil') && Schema::hasTable('seg_roles_custom')) {
                $roles = DB::table('seg_roles_custom')
                    ->where('estado', 1)
                    ->where(function ($query) {
                        $query->where('es_admin', 1)
                            ->orWhere('codigo', 'super-admin')
                            ->orWhere('nombre', 'like', '%Super Administrador%')
                            ->orWhere('nombre', 'like', '%Administrador%');
                    })
                    ->pluck('id');

                if ($modulo->id_modulo_padre) {
                    $modulosEmpresa = DB::table('seg_modulos')
                        ->where('id', $modulo->id_modulo_padre)
                        ->orWhere('id_modulo_padre', $modulo->id_modulo_padre)
                        ->pluck('id');
                    $rolesHermanos = DB::table('seg_rol_perfil as rp')
                        ->join('seg_perfiles as p', 'p.id', '=', 'rp.id_perfil')
                        ->whereIn('p.id_modulo', $modulosEmpresa)
                        ->where('p.puede_leer', 1)
                        ->pluck('rp.id_rol');
                    $roles = $roles->merge($rolesHermanos)->unique()->values();
                }

                foreach ($roles as $idRol) {
                    $existe = DB::table('seg_rol_perfil')
                        ->where('id_rol', $idRol)
                        ->where('id_perfil', $perfilId)
                        ->exists();
                    if ($existe) {
                        continue;
                    }
                    DB::table('seg_rol_perfil')->insert([
                        'id_rol' => $idRol,
                        'id_perfil' => $perfilId,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ]);
                }
            }
        }

        Cache::increment('sidebar_cache_version');
    }

    public function down(): void
    {
        Schema::dropIfExists('org_proveedores_salud');

        if (! Schema::hasTable('seg_modulos')) {
            return;
        }

        $modulo = DB::table('seg_modulos')->where('codigo', 'ORG_PROV_SALUD')->first();
        if ($modulo && Schema::hasTable('seg_perfiles')) {
            $perfiles = DB::table('seg_perfiles')->where('id_modulo', $modulo->id)->pluck('id');
            if ($perfiles->isNotEmpty() && Schema::hasTable('seg_rol_perfil')) {
                DB::table('seg_rol_perfil')->whereIn('id_perfil', $perfiles)->delete();
            }
            DB::table('seg_perfiles')->whereIn('id', $perfiles)->delete();
        }

        DB::table('seg_modulos')->where('codigo', 'ORG_PROV_SALUD')->delete();
        Cache::increment('sidebar_cache_version');
    }
};
