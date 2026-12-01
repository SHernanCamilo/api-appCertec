<?php

namespace Database\Seeders;

use App\Services\SidebarService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deja el acceso al modulo Cuadro de Turnos alineado con el frontend. Es idempotente.
 *
 *  - Modulos (menu):  TUR > TUR_CDT, TUR_CUA, TUR_CFG, TUR_HORAS  (mismos codigos que las rutas de Angular).
 *    Los modulos legados TH_TUR* se renombran conservando su id (asi lo hizo produccion).
 *  - Permisos:        talhum-turnos-*  (los codigos que consulta el frontend con hasPermission).
 *  - Perfil:          "Administrador de Turnos" (tur-admin) con todos los permisos, asignado a los
 *                     roles administradores (admin-sedes y administrador).
 *
 * Ejecutar: php artisan db:seed --class=TurnosAccesoSeeder
 */
class TurnosAccesoSeeder extends Seeder
{
    /** Roles que reciben el perfil de administrador de turnos. */
    private const ROLES_ADMIN = ['admin-sedes', 'administrador'];

    private const MODULOS = [
        'TUR' => [
            'padre' => 'TALHUM', 'legado' => 'TH_TUR', 'nombre' => 'Cuadro de Turnos',
            'ruta' => '/talentoHumano/cuadro-turnos', 'icono' => 'bi bi-calendar-week', 'orden' => 1, 'nivel' => 1,
        ],
        'TUR_CDT' => [
            'padre' => 'TUR', 'legado' => 'TH_TUR_CUA', 'nombre' => 'Cuadro de Turno Calendario',
            'ruta' => '/talentoHumano/turnos/cuadro-empleado', 'icono' => 'bi bi-calendar3', 'orden' => 0, 'nivel' => 2,
        ],
        'TUR_CUA' => [
            'padre' => 'TUR', 'legado' => 'TH_TUR_GRU', 'nombre' => 'Reporte Turno',
            'ruta' => '/talentoHumano/turnos/dashboard', 'icono' => 'bi bi-bar-chart-line', 'orden' => 1, 'nivel' => 2,
        ],
        'TUR_CFG' => [
            'padre' => 'TUR', 'legado' => 'TH_TUR_PLA', 'nombre' => 'Configuración Plantillas',
            'ruta' => '/talentoHumano/turnos/plantillas', 'icono' => 'bi bi-clock-history', 'orden' => 2, 'nivel' => 2,
        ],
        'TUR_HORAS' => [
            'padre' => 'TUR', 'legado' => 'TH_TUR_NOV', 'nombre' => 'Parametrización Horas',
            'ruta' => '/talentoHumano/turnos/parametrizacion', 'icono' => 'bi bi-sliders', 'orden' => 3, 'nivel' => 2,
        ],
    ];

    /** modulo => [orden, codigo, nombre, tipo]. El orden 0 es el permiso "visible en el menu". */
    private const PERMISOS = [
        'TUR_CDT' => [
            [0, 'talhum-turnos-visible',      'Visible en el menú',         'menu'],
            [1, 'talhum-turnos-ver',          'Ver cuadro de turnos',       'accion'],
            [2, 'talhum-turnos-crear',        'Crear asignación de turno',  'boton'],
            [3, 'talhum-turnos-editar',       'Editar asignación de turno', 'boton'],
            [4, 'talhum-turnos-eliminar',     'Eliminar turnos',            'boton'],
            [5, 'talhum-turnos-publicar',     'Publicar cuadro',            'boton'],
            [6, 'talhum-turnos-cerrar',       'Cerrar cuadro',              'boton'],
            [7, 'talhum-turnos-exportar',     'Exportar formato a Excel',   'boton'],
            [8, 'talhum-turnos-carga-masiva', 'Carga masiva de turnos',     'boton'],
            [9, 'talhum-turnos-cambio',       'Registrar cambio de turno',  'boton'],
        ],
        'TUR_CUA' => [
            [0, 'talhum-turnos-reporte-visible', 'Visible en el menú',  'menu'],
            [1, 'talhum-turnos-reporte-ver',     'Ver reporte de turnos', 'accion'],
        ],
        'TUR_CFG' => [
            [0, 'talhum-turnos-plantillas-visible',  'Visible en el menú', 'menu'],
            [1, 'talhum-turnos-plantillas-ver',      'Ver plantillas',     'accion'],
            [2, 'talhum-turnos-plantillas-crear',    'Crear plantilla',    'boton'],
            [3, 'talhum-turnos-plantillas-editar',   'Editar plantilla',   'boton'],
            [4, 'talhum-turnos-plantillas-eliminar', 'Eliminar plantilla', 'boton'],
        ],
        'TUR_HORAS' => [
            [0, 'talhum-turnos-config-visible', 'Visible en el menú',                'menu'],
            [1, 'talhum-turnos-config-ver',     'Ver parámetros de turnos',          'accion'],
            [2, 'talhum-turnos-config-editar',  'Editar parámetros, cierre y festivos', 'boton'],
        ],
    ];

    public function run(): void
    {
        $now = now();

        DB::transaction(function () use ($now) {
            $ids = $this->sembrarModulos($now);
            $permisos = $this->sembrarPermisos($ids, $now);
            $this->asignarEmpresas($ids, $now);
            $this->asignarPerfilAdministrador($ids['TUR'], $permisos, $now);
        });

        // El menu del usuario se cachea; se invalida para que el cambio se vea de inmediato.
        app(SidebarService::class)->invalidateAllSidebarCache();

        $this->command?->info('Acceso a Cuadro de Turnos configurado (módulos, permisos talhum-turnos-* y perfil tur-admin).');
    }

    /** @return array<string,int> codigo => id */
    private function sembrarModulos($now): array
    {
        $ids = ['TALHUM' => (int) DB::table('seg_modulos')->where('codigo', 'TALHUM')->value('id')];

        if (!$ids['TALHUM']) {
            throw new \RuntimeException("No existe el módulo raíz 'TALHUM' (Talento Humano).");
        }

        foreach (self::MODULOS as $codigo => $m) {
            $fila = DB::table('seg_modulos')->where('codigo', $codigo)->first()
                ?? DB::table('seg_modulos')->where('codigo', $m['legado'])->first();

            $datos = [
                'id_modulo_padre' => $ids[$m['padre']],
                'codigo'          => $codigo,
                'nombre'          => $m['nombre'],
                'ruta'            => $m['ruta'],
                'orden'           => $m['orden'],
                'nivel'           => $m['nivel'],
                'estado'          => 1,
                'updated_at'      => $now,
            ];

            if ($fila) {
                $datos['icono'] = $m['icono'];
                DB::table('seg_modulos')->where('id', $fila->id)->update($datos);
                $ids[$codigo] = (int) $fila->id;
            } else {
                $ids[$codigo] = (int) DB::table('seg_modulos')->insertGetId($datos + ['icono' => $m['icono'], 'created_at' => $now]);
            }
        }

        return $ids;
    }

    /**
     * @param array<string,int> $ids
     * @return int[] ids de todos los permisos activos de los modulos de turnos
     */
    private function sembrarPermisos(array $ids, $now): array
    {
        $activos = [];

        foreach (self::PERMISOS as $codigoModulo => $lista) {
            $idModulo = $ids[$codigoModulo];
            $ordenesSpec = [];

            foreach ($lista as [$orden, $codigo, $nombre, $tipo]) {
                $ordenesSpec[] = $orden;

                // Reutiliza la fila del mismo modulo y orden (permisos legados) o la del mismo codigo.
                $fila = DB::table('seg_permisos')->where('codigo', $codigo)->first()
                    ?? DB::table('seg_permisos')->where('id_modulo', $idModulo)->where('orden', $orden)->first();

                $datos = [
                    'id_modulo'  => $idModulo,
                    'nombre'     => $nombre,
                    'codigo'     => $codigo,
                    'tipo'       => $tipo,
                    'orden'      => $orden,
                    'estado'     => 1,
                    'updated_at' => $now,
                ];

                if ($fila) {
                    DB::table('seg_permisos')->where('id', $fila->id)->update($datos);
                    $activos[] = (int) $fila->id;
                } else {
                    $activos[] = (int) DB::table('seg_permisos')->insertGetId($datos + ['created_at' => $now]);
                }
            }

            // Permisos legados del modulo que ya no se usan: se desactivan (no se borran).
            DB::table('seg_permisos')
                ->where('id_modulo', $idModulo)
                ->whereNotIn('orden', $ordenesSpec)
                ->update(['estado' => 0, 'updated_at' => $now]);
        }

        return array_values(array_unique($activos));
    }

    /** Los modulos de turnos se habilitan para las empresas que ya tienen Talento Humano o Cuadro de Turnos. */
    private function asignarEmpresas(array $ids, $now): void
    {
        if (!Schema::hasTable('seg_modulo_empresa')) {
            return;
        }

        $empresas = DB::table('seg_modulo_empresa')
            ->whereIn('id_modulo', [$ids['TALHUM'], $ids['TUR']])
            ->where('activo', 1)
            ->distinct()
            ->pluck('id_empresa');

        foreach (array_diff_key($ids, ['TALHUM' => 1]) as $idModulo) {
            foreach ($empresas as $idEmpresa) {
                $existe = DB::table('seg_modulo_empresa')->where('id_modulo', $idModulo)->where('id_empresa', $idEmpresa)->exists();
                if (!$existe) {
                    DB::table('seg_modulo_empresa')->insert([
                        'id_modulo' => $idModulo, 'id_empresa' => $idEmpresa, 'activo' => 1,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    private function asignarPerfilAdministrador(int $idModuloRaiz, array $permisos, $now): void
    {
        $perfil = DB::table('seg_perfiles')->where('codigo', 'tur-admin')->first();
        $datos = [
            'nombre'         => 'Administrador de Turnos',
            'id_modulo'      => $idModuloRaiz,
            'descripcion'    => 'Acceso total al módulo Cuadro de Turnos y sus parámetros',
            'puede_crear'    => 1,
            'puede_leer'     => 1,
            'puede_editar'   => 1,
            'puede_eliminar' => 1,
            'estado'         => 1,
            'updated_at'     => $now,
        ];

        if ($perfil) {
            DB::table('seg_perfiles')->where('id', $perfil->id)->update($datos);
            $idPerfil = (int) $perfil->id;
        } else {
            $idPerfil = (int) DB::table('seg_perfiles')->insertGetId($datos + ['codigo' => 'tur-admin', 'created_at' => $now]);
        }

        foreach ($permisos as $idPermiso) {
            $existe = DB::table('seg_perfil_permiso')->where('id_perfil', $idPerfil)->where('id_permiso', $idPermiso)->exists();
            if (!$existe) {
                DB::table('seg_perfil_permiso')->insert([
                    'id_perfil' => $idPerfil, 'id_permiso' => $idPermiso, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }

        $roles = DB::table('seg_roles_custom')->whereIn('codigo', self::ROLES_ADMIN)->where('estado', 1)->pluck('id');
        foreach ($roles as $idRol) {
            $existe = DB::table('seg_rol_perfil')->where('id_rol', $idRol)->where('id_perfil', $idPerfil)->exists();
            if (!$existe) {
                DB::table('seg_rol_perfil')->insert([
                    'id_rol' => $idRol, 'id_perfil' => $idPerfil, 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }
}
