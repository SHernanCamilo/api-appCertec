<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Amplía el Gestor de Proyectos: subtareas, historial de actividad y los
 * submódulos Mis tareas, Tablero, Calendario y Actividad.
 */
return new class extends Migration
{
    /** Submódulos nuevos y el perfil existente que les da acceso. */
    private const NUEVOS = [
        ['HERR-GP-MIS', 'Mis tareas', 'Cronograma de las tareas asignadas', 'bi bi-bar-chart-steps', 'mis-tareas', 1, 'herr-gp-mis-visible', 'HERR-GP-TAREAS'],
        ['HERR-GP-TABLERO', 'Tablero', 'Tablero de tareas por estado', 'bi bi-kanban', 'tablero', 3, 'herr-gp-tablero-visible', 'HERR-GP-TAREAS'],
        ['HERR-GP-CALENDARIO', 'Calendario', 'Calendario de tareas', 'bi bi-calendar3', 'calendario', 4, 'herr-gp-calendario-visible', 'HERR-GP-TAREAS'],
        ['HERR-GP-ACTIVIDAD', 'Actividad', 'Historial de actividad del equipo', 'bi bi-activity', 'actividad', 5, 'herr-gp-actividad-visible', 'HERR-GP-REPORTES'],
    ];

    /** Submódulos existentes: [código, nombre nuevo, orden nuevo, nombre anterior, orden anterior]. */
    private const RENOMBRADOS = [
        ['HERR-GP-TAREAS', 'Tareas del equipo', 2, 'Tareas', 1],
        ['HERR-GP-REPORTES', 'Analítica', 6, 'Reportes', 2],
        ['HERR-GP-CONFIG', 'Configuración', 7, 'Configuración', 3],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('herr_gp_tareas', 'id_tarea_padre')) {
            Schema::table('herr_gp_tareas', function (Blueprint $table) {
                $table->unsignedBigInteger('id_tarea_padre')->nullable()->after('id_proyecto');
                $table->index('id_tarea_padre');
            });
        }

        if (! Schema::hasTable('herr_gp_actividades')) {
            Schema::create('herr_gp_actividades', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_empresa');
                $table->unsignedBigInteger('id_proyecto')->nullable();
                $table->unsignedBigInteger('id_tarea')->nullable();
                $table->unsignedBigInteger('id_usuario')->nullable();
                $table->string('tipo', 20);
                $table->string('titulo', 200);
                $table->text('detalle')->nullable();
                $table->timestamps();

                $table->index(['id_empresa', 'created_at']);
                $table->index('id_tarea');
            });
        }

        $gestor = DB::table('seg_modulos')->where('codigo', 'HERR-GP')->first();
        if (! $gestor) {
            return;
        }

        $ahora = now();
        $empresas = DB::table('ent_empresas')->pluck('id');

        foreach (self::RENOMBRADOS as [$codigo, $nombre, $orden]) {
            DB::table('seg_modulos')->where('codigo', $codigo)
                ->update(['nombre' => $nombre, 'orden' => $orden, 'updated_at' => $ahora]);
        }

        foreach (self::NUEVOS as [$codigo, $nombre, $descripcion, $icono, $ruta, $orden, $permiso, $perfil]) {
            DB::table('seg_modulos')->updateOrInsert(['codigo' => $codigo], [
                'id_modulo_padre' => $gestor->id,
                'nombre' => $nombre,
                'descripcion' => $descripcion,
                'icono' => $icono,
                'ruta' => '/herramientas/gestorProyectos/' . $ruta,
                'orden' => $orden,
                'nivel' => 2,
                'estado' => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            $idModulo = (int) DB::table('seg_modulos')->where('codigo', $codigo)->value('id');

            DB::table('seg_permisos')->updateOrInsert(['codigo' => $permiso], [
                'id_modulo' => $idModulo,
                'nombre' => 'Visible ' . $nombre,
                'descripcion' => 'Permite ver ' . $nombre . ' en el menú',
                'tipo' => 'menu',
                'orden' => 0,
                'estado' => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
            $idPermiso = (int) DB::table('seg_permisos')->where('codigo', $permiso)->value('id');

            foreach ($empresas as $idEmpresa) {
                DB::table('seg_modulo_empresa')->updateOrInsert(
                    ['id_modulo' => $idModulo, 'id_empresa' => $idEmpresa],
                    ['activo' => 1, 'hereda_hijos' => 0, 'created_at' => $ahora, 'updated_at' => $ahora]
                );
            }

            $idPerfil = DB::table('seg_perfiles')->where('codigo', $perfil)->value('id');
            if ($idPerfil) {
                DB::table('seg_perfil_permiso')->updateOrInsert(
                    ['id_perfil' => $idPerfil, 'id_permiso' => $idPermiso],
                    ['created_at' => $ahora, 'updated_at' => $ahora]
                );
            }
        }

        Cache::increment('sidebar_cache_version');
    }

    public function down(): void
    {
        $permisos = DB::table('seg_permisos')->whereIn('codigo', array_column(self::NUEVOS, 6))->pluck('id');
        DB::table('seg_perfil_permiso')->whereIn('id_permiso', $permisos)->delete();
        DB::table('seg_permisos')->whereIn('id', $permisos)->delete();

        $modulos = DB::table('seg_modulos')->whereIn('codigo', array_column(self::NUEVOS, 0))->pluck('id');
        DB::table('seg_modulo_empresa')->whereIn('id_modulo', $modulos)->delete();
        DB::table('seg_modulos')->whereIn('id', $modulos)->delete();

        foreach (self::RENOMBRADOS as [$codigo, , , $nombre, $orden]) {
            DB::table('seg_modulos')->where('codigo', $codigo)->update(['nombre' => $nombre, 'orden' => $orden]);
        }

        Schema::dropIfExists('herr_gp_actividades');
        if (Schema::hasColumn('herr_gp_tareas', 'id_tarea_padre')) {
            Schema::table('herr_gp_tareas', function (Blueprint $table) {
                $table->dropIndex(['id_tarea_padre']);
                $table->dropColumn('id_tarea_padre');
            });
        }

        Cache::increment('sidebar_cache_version');
    }
};
