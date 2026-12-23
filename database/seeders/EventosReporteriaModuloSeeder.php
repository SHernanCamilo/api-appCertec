<?php

namespace Database\Seeders;

use App\Models\Modulo;
use App\Models\ModuloEmpresa;
use App\Models\Perfil;
use App\Models\Permiso;
use App\Models\Rol;
use App\Services\PermissionCacheService;
use App\Services\SidebarService;
use Illuminate\Database\Seeder;

/**
 * Crea el módulo Reportería como hijo de Eventos y los permisos de alcance:
 * eventos creados, total por sede, total por sucursal y global.
 */
class EventosReporteriaModuloSeeder extends Seeder
{
    public function run(): void
    {
        $eventos = Modulo::query()
            ->where('codigo', 'TALHUM-EVEN')
            ->orWhere('ruta', '/talentoHumano/eventos')
            ->first();

        if (!$eventos) {
            $this->command?->error('No se encontró el módulo Eventos (TALHUM-EVEN).');
            return;
        }

        $modulo = Modulo::updateOrCreate(
            ['codigo' => 'TALHUM-EVENT-REPORTE'],
            [
                'id_modulo_padre' => $eventos->id,
                'nombre'          => 'Reportería',
                'descripcion'     => 'Dashboard mes a mes y exportación a Excel de los eventos',
                'icono'           => 'bi bi-bar-chart',
                'ruta'            => '/talentoHumano/eventos/reportes',
                'orden'           => 3,
                'nivel'           => ((int) $eventos->nivel) + 1,
                'estado'          => 1,
            ]
        );

        foreach (ModuloEmpresa::query()->where('id_modulo', $eventos->id)->where('activo', 1)->pluck('id_empresa')->unique()->filter() as $idEmpresa) {
            ModuloEmpresa::updateOrCreate(
                ['id_modulo' => $modulo->id, 'id_empresa' => $idEmpresa],
                ['activo' => 1, 'hereda_hijos' => 0]
            );
        }

        $definiciones = [
            ['codigo' => 'talhum-event-reporte-visible', 'nombre' => 'Visible Reportería', 'descripcion' => 'Permite ver Reportería en el menú de Eventos', 'tipo' => 'menu', 'orden' => 0],
            ['codigo' => 'evento-reporte-creado', 'nombre' => 'Reporte de eventos creados', 'descripcion' => 'El reporte muestra solo los eventos que creó el usuario', 'tipo' => 'accion', 'orden' => 1],
            ['codigo' => 'evento-reporte-sede', 'nombre' => 'Reporte total por sede', 'descripcion' => 'El reporte muestra todos los eventos de la sede del usuario', 'tipo' => 'accion', 'orden' => 2],
            ['codigo' => 'evento-reporte-sucursal', 'nombre' => 'Reporte total por sucursal', 'descripcion' => 'El reporte muestra todos los eventos de la sucursal del usuario', 'tipo' => 'accion', 'orden' => 3],
            ['codigo' => 'evento-reporte-global', 'nombre' => 'Reporte global de eventos', 'descripcion' => 'El reporte muestra todos los eventos, de todas las sedes y sucursales', 'tipo' => 'accion', 'orden' => 4],
        ];

        $ids = [];
        foreach ($definiciones as $def) {
            $permiso = Permiso::updateOrCreate(
                ['codigo' => $def['codigo']],
                [
                    'id_modulo' => $modulo->id,
                    'nombre' => $def['nombre'],
                    'descripcion' => $def['descripcion'],
                    'tipo' => $def['tipo'],
                    'orden' => $def['orden'],
                    'estado' => true,
                ]
            );
            $ids[$def['codigo']] = $permiso->id;
        }

        $perfil = Perfil::updateOrCreate(
            ['codigo' => 'TALHUM-EVENT-REPORTE'],
            [
                'id_modulo' => $modulo->id,
                'nombre' => 'Reportería de Eventos',
                'descripcion' => 'Consulta del reporte de eventos creados por el usuario',
                'puede_leer' => 1,
                'puede_crear' => 0,
                'puede_editar' => 0,
                'puede_eliminar' => 0,
                'estado' => 1,
            ]
        );
        $perfil->permisos()->syncWithoutDetaching([
            $ids['talhum-event-reporte-visible'],
            $ids['evento-reporte-creado'],
        ]);

        $roles = Rol::query()
            ->where('estado', 1)
            ->where(function ($query) use ($eventos) {
                $query->where('es_admin', 1)
                    ->orWhereHas('perfiles', fn ($q) => $q->whereIn(
                        'id_modulo',
                        Modulo::query()->where('id', $eventos->id)->orWhere('id_modulo_padre', $eventos->id)->pluck('id')
                    ));
            })
            ->get();

        foreach ($roles as $rol) {
            $rol->perfiles()->syncWithoutDetaching([$perfil->id]);
            $this->command?->info("  Perfil asignado a rol: {$rol->nombre}");
        }

        app(PermissionCacheService::class)->clearAllPermissions();
        app(SidebarService::class)->invalidateAllSidebarCache();

        $this->command?->info("Módulo Reportería listo (ID: {$modulo->id}).");
    }
}
