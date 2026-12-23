<?php

declare(strict_types=1);

namespace App\Services\Control\Permisos;

use Illuminate\Support\Facades\DB;

/**
 * Catálogo de permisos del panel Administrador y de los roles de sistema.
 * `sincronizar` es idempotente: agrega lo que falta y actualiza nombres, sin quitar
 * permisos que un administrador haya agregado a un rol.
 */
final class CatalogoPermisos
{
    public const SUPERADMIN = 'Super administrador';

    /** codigo => [nombre, grupo, descripcion] */
    private const PERMISOS = [
        'admin.resumen.ver' => ['Ver el resumen', 'Resumen', 'Indicadores generales de la plataforma'],
        'admin.empresas.ver' => ['Ver empresas', 'Empresas', 'Consultar empresas y el estado de sus bases de datos'],
        'admin.empresas.crear' => ['Crear empresas', 'Empresas', 'Registrar una empresa nueva'],
        'admin.empresas.editar' => ['Editar empresas', 'Empresas', 'Cambiar datos y activar o inactivar empresas'],
        'admin.conexiones.editar' => ['Administrar bases de datos', 'Empresas', 'Editar y probar la conexión de cada empresa'],
        'admin.azure.editar' => ['Administrar apps de Azure', 'Empresas', 'Editar las aplicaciones de Microsoft de cada empresa'],
        'admin.config.ver' => ['Ver configuración', 'Configuración', 'Consultar parámetros globales y por empresa'],
        'admin.config.editar' => ['Editar configuración', 'Configuración', 'Crear y cambiar parámetros, incluidos los cifrados'],
        'admin.accesos.ver' => ['Ver accesos de usuarios', 'Accesos', 'Consultar a qué empresas entra cada usuario'],
        'admin.accesos.editar' => ['Editar accesos de usuarios', 'Accesos', 'Dar, suspender o quitar el acceso a empresas'],
        'admin.roles.ver' => ['Ver roles y permisos', 'Roles', 'Consultar los roles del Administrador'],
        'admin.roles.editar' => ['Editar roles y permisos', 'Roles', 'Crear roles y asignarlos a usuarios'],
        'admin.auditoria.ver' => ['Ver la auditoría', 'Auditoría', 'Consultar el registro de cambios'],
    ];

    /** Roles de sistema: nombre => [descripcion, permisos (null = todos)] */
    private const ROLES = [
        self::SUPERADMIN => ['Acceso total al Administrador, incluido otorgar el rol de super administrador.', null],
        'Administrador de empresas' => [
            'Gestiona empresas, bases de datos, Azure y configuración.',
            [
                'admin.resumen.ver', 'admin.empresas.ver', 'admin.empresas.crear', 'admin.empresas.editar',
                'admin.conexiones.editar', 'admin.azure.editar', 'admin.config.ver', 'admin.config.editar',
                'admin.auditoria.ver',
            ],
        ],
        'Gestor de accesos' => [
            'Da y quita el acceso de los usuarios a las empresas.',
            ['admin.resumen.ver', 'admin.empresas.ver', 'admin.accesos.ver', 'admin.accesos.editar'],
        ],
        'Auditor' => [
            'Solo consulta: empresas, accesos, configuración y auditoría.',
            ['admin.resumen.ver', 'admin.empresas.ver', 'admin.config.ver', 'admin.accesos.ver', 'admin.roles.ver', 'admin.auditoria.ver'],
        ],
    ];

    /** @return list<string> */
    public static function codigos(): array
    {
        return array_keys(self::PERMISOS);
    }

    public static function sincronizar(string $conexion): void
    {
        $db = DB::connection($conexion);
        $ahora = now()->toDateTimeString();

        $orden = 0;
        foreach (self::PERMISOS as $codigo => [$nombre, $grupo, $desc]) {
            $datos = ['nombre' => $nombre, 'grupo' => $grupo, 'descripcion' => $desc, 'orden' => $orden++, 'updated_at' => $ahora];
            $existe = $db->table('plataforma_permisos')->where('codigo', $codigo)->exists();
            $existe
                ? $db->table('plataforma_permisos')->where('codigo', $codigo)->update($datos)
                : $db->table('plataforma_permisos')->insert($datos + ['codigo' => $codigo, 'created_at' => $ahora]);
        }
        $ids = $db->table('plataforma_permisos')->pluck('id', 'codigo')->all();

        foreach (self::ROLES as $nombre => [$desc, $permisos]) {
            $rol = $db->table('plataforma_roles')->where('nombre', $nombre)->first();
            if ($rol === null) {
                $rolId = (int) $db->table('plataforma_roles')->insertGetId([
                    'nombre' => $nombre, 'descripcion' => $desc, 'sistema' => true, 'activo' => true,
                    'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            } else {
                $rolId = (int) $rol->id;
            }
            $deseados = $permisos === null ? array_keys(self::PERMISOS) : $permisos;
            $actuales = $db->table('plataforma_rol_permisos')->where('rol_id', $rolId)->pluck('permiso_id')->map(fn ($i) => (int) $i)->all();
            foreach ($deseados as $codigo) {
                if (! in_array((int) $ids[$codigo], $actuales, true)) {
                    $db->table('plataforma_rol_permisos')->insert(['rol_id' => $rolId, 'permiso_id' => $ids[$codigo]]);
                }
            }
        }
    }
}