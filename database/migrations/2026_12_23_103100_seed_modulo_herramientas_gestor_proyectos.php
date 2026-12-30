<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Crea el menú Herramientas / Gestor de Proyectos con los submódulos
 * Inicio, Tareas, Reportes y Configuración.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('seg_modulos') || ! Schema::hasTable('seg_permisos')) {
            return;
        }

        $ahora = now();

        $herramientas = $this->asegurarModulo([
            'codigo' => 'HERR',
            'id_modulo_padre' => null,
            'nombre' => 'Herramientas',
            'descripcion' => 'Herramientas internas de JadeOne',
            'icono' => 'bi bi-tools',
            'ruta' => '/herramientas',
            'orden' => 7,
            'nivel' => 0,
        ], $ahora);

        $gestor = $this->asegurarModulo([
            'codigo' => 'HERR-GP',
            'id_modulo_padre' => $herramientas->id,
            'nombre' => 'Gestor de Proyectos',
            'descripcion' => 'Gestión de proyectos y tareas',
            'icono' => 'bi bi-kanban',
            'ruta' => '/herramientas/gestorProyectos',
            'orden' => 0,
            'nivel' => 1,
        ], $ahora);

        $inicio = $this->asegurarModulo([
            'codigo' => 'HERR-GP-INICIO',
            'id_modulo_padre' => $gestor->id,
            'nombre' => 'Inicio',
            'descripcion' => 'Resumen de proyectos, carga y cola de tareas',
            'icono' => 'bi bi-house',
            'ruta' => '/herramientas/gestorProyectos/inicio',
            'orden' => 0,
            'nivel' => 2,
        ], $ahora);

        $tareas = $this->asegurarModulo([
            'codigo' => 'HERR-GP-TAREAS',
            'id_modulo_padre' => $gestor->id,
            'nombre' => 'Tareas',
            'descripcion' => 'Cola de tareas, asignación y seguimiento',
            'icono' => 'bi bi-check2-square',
            'ruta' => '/herramientas/gestorProyectos/tareas',
            'orden' => 1,
            'nivel' => 2,
        ], $ahora);

        $reportes = $this->asegurarModulo([
            'codigo' => 'HERR-GP-REPORTES',
            'id_modulo_padre' => $gestor->id,
            'nombre' => 'Reportes',
            'descripcion' => 'Indicadores de avance por proyecto y responsable',
            'icono' => 'bi bi-bar-chart',
            'ruta' => '/herramientas/gestorProyectos/reportes',
            'orden' => 2,
            'nivel' => 2,
        ], $ahora);

        $config = $this->asegurarModulo([
            'codigo' => 'HERR-GP-CONFIG',
            'id_modulo_padre' => $gestor->id,
            'nombre' => 'Configuración',
            'descripcion' => 'Proyectos, responsables y estados',
            'icono' => 'bi bi-gear',
            'ruta' => '/herramientas/gestorProyectos/configuracion',
            'orden' => 3,
            'nivel' => 2,
        ], $ahora);

        $modulos = [$herramientas, $gestor, $inicio, $tareas, $reportes, $config];

        $permisos = [
            [$herramientas->id, 'herr-visible', 'Visible Herramientas', 'Permite ver Herramientas en el menú', 'menu', 0],
            [$gestor->id, 'herr-gp-visible', 'Visible Gestor de Proyectos', 'Permite ver Gestor de Proyectos en el menú', 'menu', 0],
            [$inicio->id, 'herr-gp-inicio-visible', 'Visible Inicio', 'Permite ver Inicio del Gestor de Proyectos', 'menu', 0],
            [$inicio->id, 'herr-gp-inicio-ver', 'Ver Inicio', 'Permite consultar el resumen del Gestor de Proyectos', 'accion', 1],
            [$tareas->id, 'herr-gp-tareas-visible', 'Visible Tareas', 'Permite ver Tareas en el menú', 'menu', 0],
            [$tareas->id, 'herr-gp-tareas-ver', 'Ver Tareas', 'Permite consultar tareas', 'accion', 1],
            [$tareas->id, 'herr-gp-tareas-crear', 'Crear Tarea', 'Permite crear tareas', 'boton', 2],
            [$tareas->id, 'herr-gp-tareas-editar', 'Editar Tarea', 'Permite editar tareas', 'boton', 3],
            [$tareas->id, 'herr-gp-tareas-eliminar', 'Eliminar Tarea', 'Permite eliminar tareas', 'boton', 4],
            [$reportes->id, 'herr-gp-reportes-visible', 'Visible Reportes', 'Permite ver Reportes en el menú', 'menu', 0],
            [$reportes->id, 'herr-gp-reportes-ver', 'Ver Reportes', 'Permite consultar reportes del gestor', 'accion', 1],
            [$config->id, 'herr-gp-config-visible', 'Visible Configuración', 'Permite ver Configuración en el menú', 'menu', 0],
            [$config->id, 'herr-gp-config-ver', 'Ver Configuración', 'Permite consultar proyectos', 'accion', 1],
            [$config->id, 'herr-gp-config-crear', 'Crear Proyecto', 'Permite crear proyectos', 'boton', 2],
            [$config->id, 'herr-gp-config-editar', 'Editar Proyecto', 'Permite editar proyectos', 'boton', 3],
            [$config->id, 'herr-gp-config-eliminar', 'Eliminar Proyecto', 'Permite eliminar proyectos', 'boton', 4],
        ];

        $permisoIds = [];
        foreach ($permisos as [$idModulo, $codigo, $nombre, $descripcion, $tipo, $orden]) {
            DB::table('seg_permisos')->updateOrInsert(
                ['codigo' => $codigo],
                [
                    'id_modulo' => $idModulo,
                    'nombre' => $nombre,
                    'descripcion' => $descripcion,
                    'tipo' => $tipo,
                    'orden' => $orden,
                    'estado' => 1,
                    'updated_at' => $ahora,
                    'created_at' => $ahora,
                ]
            );
            $permisoIds[$codigo] = (int) DB::table('seg_permisos')->where('codigo', $codigo)->value('id');
        }

        if (Schema::hasTable('seg_modulo_empresa') && Schema::hasTable('ent_empresas')) {
            $empresas = DB::table('ent_empresas')->pluck('id');
            foreach ($empresas as $idEmpresa) {
                foreach ($modulos as $modulo) {
                    $hereda = in_array($modulo->codigo, ['HERR', 'HERR-GP'], true) ? 1 : 0;
                    DB::table('seg_modulo_empresa')->updateOrInsert(
                        ['id_modulo' => $modulo->id, 'id_empresa' => $idEmpresa],
                        [
                            'activo' => 1,
                            'hereda_hijos' => $hereda,
                            'updated_at' => $ahora,
                            'created_at' => $ahora,
                        ]
                    );
                }
            }
        }

        if (Schema::hasTable('seg_perfiles') && Schema::hasTable('seg_perfil_permiso')) {
            $perfilIds = [];
            $perfilIds[] = $this->asegurarPerfil($inicio->id, 'HERR-GP-INICIO', 'Inicio Gestor de Proyectos', 'Consulta el resumen del gestor', 1, 0, 0, 0, [
                $permisoIds['herr-visible'],
                $permisoIds['herr-gp-visible'],
                $permisoIds['herr-gp-inicio-visible'],
                $permisoIds['herr-gp-inicio-ver'],
            ], $ahora);
            $perfilIds[] = $this->asegurarPerfil($tareas->id, 'HERR-GP-TAREAS', 'Tareas Gestor de Proyectos', 'Gestiona la cola de tareas', 1, 1, 1, 1, [
                $permisoIds['herr-visible'],
                $permisoIds['herr-gp-visible'],
                $permisoIds['herr-gp-tareas-visible'],
                $permisoIds['herr-gp-tareas-ver'],
                $permisoIds['herr-gp-tareas-crear'],
                $permisoIds['herr-gp-tareas-editar'],
                $permisoIds['herr-gp-tareas-eliminar'],
            ], $ahora);
            $perfilIds[] = $this->asegurarPerfil($reportes->id, 'HERR-GP-REPORTES', 'Reportes Gestor de Proyectos', 'Consulta indicadores del gestor', 1, 0, 0, 0, [
                $permisoIds['herr-visible'],
                $permisoIds['herr-gp-visible'],
                $permisoIds['herr-gp-reportes-visible'],
                $permisoIds['herr-gp-reportes-ver'],
            ], $ahora);
            $perfilIds[] = $this->asegurarPerfil($config->id, 'HERR-GP-CONFIG', 'Configuración Gestor de Proyectos', 'Administra proyectos del gestor', 1, 1, 1, 1, [
                $permisoIds['herr-visible'],
                $permisoIds['herr-gp-visible'],
                $permisoIds['herr-gp-config-visible'],
                $permisoIds['herr-gp-config-ver'],
                $permisoIds['herr-gp-config-crear'],
                $permisoIds['herr-gp-config-editar'],
                $permisoIds['herr-gp-config-eliminar'],
            ], $ahora);

            if (Schema::hasTable('seg_roles_custom') && Schema::hasTable('seg_rol_perfil')) {
                $roles = DB::table('seg_roles_custom')
                    ->where('estado', 1)
                    ->where(function ($query) {
                        $query->where('es_admin', 1)
                            ->orWhereIn('codigo', ['super-admin', 'admin-sedes', 'administrador']);
                    })
                    ->pluck('id');

                foreach ($roles as $idRol) {
                    foreach ($perfilIds as $idPerfil) {
                        $existe = DB::table('seg_rol_perfil')
                            ->where('id_rol', $idRol)
                            ->where('id_perfil', $idPerfil)
                            ->exists();
                        if ($existe) {
                            continue;
                        }
                        DB::table('seg_rol_perfil')->insert([
                            'id_rol' => $idRol,
                            'id_perfil' => $idPerfil,
                            'created_at' => $ahora,
                            'updated_at' => $ahora,
                        ]);
                    }
                }
            }
        }

        Cache::increment('sidebar_cache_version');
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_modulos')) {
            return;
        }

        $codigosPermiso = [
            'herr-visible',
            'herr-gp-visible',
            'herr-gp-inicio-visible',
            'herr-gp-inicio-ver',
            'herr-gp-tareas-visible',
            'herr-gp-tareas-ver',
            'herr-gp-tareas-crear',
            'herr-gp-tareas-editar',
            'herr-gp-tareas-eliminar',
            'herr-gp-reportes-visible',
            'herr-gp-reportes-ver',
            'herr-gp-config-visible',
            'herr-gp-config-ver',
            'herr-gp-config-crear',
            'herr-gp-config-editar',
            'herr-gp-config-eliminar',
        ];

        $idsPermiso = Schema::hasTable('seg_permisos')
            ? DB::table('seg_permisos')->whereIn('codigo', $codigosPermiso)->pluck('id')
            : collect();

        if ($idsPermiso->isNotEmpty() && Schema::hasTable('seg_perfil_permiso')) {
            DB::table('seg_perfil_permiso')->whereIn('id_permiso', $idsPermiso)->delete();
        }

        if (Schema::hasTable('seg_permisos')) {
            DB::table('seg_permisos')->whereIn('codigo', $codigosPermiso)->delete();
        }

        $codigosPerfil = ['HERR-GP-INICIO', 'HERR-GP-TAREAS', 'HERR-GP-REPORTES', 'HERR-GP-CONFIG'];
        if (Schema::hasTable('seg_perfiles')) {
            $idsPerfil = DB::table('seg_perfiles')->whereIn('codigo', $codigosPerfil)->pluck('id');
            if ($idsPerfil->isNotEmpty() && Schema::hasTable('seg_rol_perfil')) {
                DB::table('seg_rol_perfil')->whereIn('id_perfil', $idsPerfil)->delete();
            }
            DB::table('seg_perfiles')->whereIn('codigo', $codigosPerfil)->delete();
        }

        $codigosModulo = ['HERR-GP-INICIO', 'HERR-GP-TAREAS', 'HERR-GP-REPORTES', 'HERR-GP-CONFIG', 'HERR-GP', 'HERR'];
        $idsModulo = DB::table('seg_modulos')->whereIn('codigo', $codigosModulo)->pluck('id');
        if ($idsModulo->isNotEmpty() && Schema::hasTable('seg_modulo_empresa')) {
            DB::table('seg_modulo_empresa')->whereIn('id_modulo', $idsModulo)->delete();
        }
        DB::table('seg_modulos')->whereIn('codigo', $codigosModulo)->delete();
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function asegurarModulo(array $datos, $ahora): object
    {
        $existente = DB::table('seg_modulos')->where('codigo', $datos['codigo'])->first();
        if ($existente) {
            DB::table('seg_modulos')->where('id', $existente->id)->update([
                'id_modulo_padre' => $datos['id_modulo_padre'],
                'nombre' => $datos['nombre'],
                'descripcion' => $datos['descripcion'],
                'icono' => $datos['icono'],
                'ruta' => $datos['ruta'],
                'orden' => $datos['orden'],
                'nivel' => $datos['nivel'],
                'estado' => 1,
                'updated_at' => $ahora,
            ]);

            return DB::table('seg_modulos')->where('id', $existente->id)->first();
        }

        $id = DB::table('seg_modulos')->insertGetId([
            'id_modulo_padre' => $datos['id_modulo_padre'],
            'nombre' => $datos['nombre'],
            'codigo' => $datos['codigo'],
            'descripcion' => $datos['descripcion'],
            'icono' => $datos['icono'],
            'ruta' => $datos['ruta'],
            'orden' => $datos['orden'],
            'nivel' => $datos['nivel'],
            'estado' => 1,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        return DB::table('seg_modulos')->where('id', $id)->first();
    }

    /**
     * @param  list<int>  $permisoIds
     */
    private function asegurarPerfil(
        int $idModulo,
        string $codigo,
        string $nombre,
        string $descripcion,
        int $leer,
        int $crear,
        int $editar,
        int $eliminar,
        array $permisoIds,
        $ahora
    ): int {
        $perfil = DB::table('seg_perfiles')->where('codigo', $codigo)->first();
        $datos = [
            'id_modulo' => $idModulo,
            'nombre' => $nombre,
            'descripcion' => $descripcion,
            'puede_leer' => $leer,
            'puede_crear' => $crear,
            'puede_editar' => $editar,
            'puede_eliminar' => $eliminar,
            'estado' => 1,
            'updated_at' => $ahora,
        ];

        if ($perfil) {
            DB::table('seg_perfiles')->where('id', $perfil->id)->update($datos);
            $idPerfil = (int) $perfil->id;
        } else {
            $idPerfil = (int) DB::table('seg_perfiles')->insertGetId(array_merge($datos, [
                'codigo' => $codigo,
                'created_at' => $ahora,
            ]));
        }

        foreach ($permisoIds as $idPermiso) {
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

        return $idPerfil;
    }
};
