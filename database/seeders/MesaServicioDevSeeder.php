<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MesaServicioDevSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {

            $now = now();

            // ----------------------------------------------------------------
            // 1. MÓDULOS
            // ----------------------------------------------------------------

            // Nivel 1 — raíz
            DB::table('seg_modulos')->updateOrInsert(
                ['codigo' => 'MESA'],
                [
                    'id_modulo_padre' => null,
                    'nombre'          => 'Mesa de Servicio',
                    'codigo'          => 'MESA',
                    'descripcion'     => 'Módulo Mesa de Servicio',
                    'icono'           => 'bi bi-headset',
                    'ruta'            => '/mesaServicio',
                    'orden'           => 10,
                    'nivel'           => 1,
                    'estado'          => 1,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]
            );
            $mesaId = DB::table('seg_modulos')->where('codigo', 'MESA')->value('id');

            // Nivel 2 — Parametrizador GLPI
            DB::table('seg_modulos')->updateOrInsert(
                ['codigo' => 'MESA-GLPI'],
                [
                    'id_modulo_padre' => $mesaId,
                    'nombre'          => 'Parametrizador GLPI',
                    'codigo'          => 'MESA-GLPI',
                    'descripcion'     => 'Parámetros y configuración GLPI',
                    'icono'           => 'bi bi-sliders',
                    'ruta'            => null,
                    'orden'           => 1,
                    'nivel'           => 2,
                    'estado'          => 1,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ]
            );
            $glpiId = DB::table('seg_modulos')->where('codigo', 'MESA-GLPI')->value('id');

            // Nivel 3 — hijos de MESA-GLPI
            $nivel3 = [
                [
                    'codigo'     => 'MESA-GLPI-PLANTILLA',
                    'nombre'     => 'Plantillas',
                    'descripcion'=> 'Plantillas GLPI',
                    'icono'      => 'bi bi-file-earmark-text',
                    'ruta'       => '/mesaServicio/parametrizadorGLPI/plantillas',
                    'orden'      => 1,
                ],
                [
                    'codigo'     => 'MESA-GLPI-VALIDADOR',
                    'nombre'     => 'Validador',
                    'descripcion'=> 'Validador GLPI',
                    'icono'      => 'bi bi-check2-square',
                    'ruta'       => '/mesaServicio/parametrizadorGLPI/validador',
                    'orden'      => 2,
                ],
                [
                    'codigo'     => 'MESA-GLPI-TABLERO',
                    'nombre'     => 'Tablero TIC',
                    'descripcion'=> 'Tablero TIC Mesa de Servicio',
                    'icono'      => 'bi bi-clock-history',
                    'ruta'       => '/mesaServicio/tableros/tic',
                    'orden'      => 3,
                ],
            ];

            foreach ($nivel3 as $mod) {
                DB::table('seg_modulos')->updateOrInsert(
                    ['codigo' => $mod['codigo']],
                    [
                        'id_modulo_padre' => $glpiId,
                        'nombre'          => $mod['nombre'],
                        'codigo'          => $mod['codigo'],
                        'descripcion'     => $mod['descripcion'],
                        'icono'           => $mod['icono'],
                        'ruta'            => $mod['ruta'],
                        'orden'           => $mod['orden'],
                        'nivel'           => 3,
                        'estado'          => 1,
                        'created_at'      => $now,
                        'updated_at'      => $now,
                    ]
                );
            }

            $plantillaId  = DB::table('seg_modulos')->where('codigo', 'MESA-GLPI-PLANTILLA')->value('id');
            $validadorId  = DB::table('seg_modulos')->where('codigo', 'MESA-GLPI-VALIDADOR')->value('id');
            $tableroId    = DB::table('seg_modulos')->where('codigo', 'MESA-GLPI-TABLERO')->value('id');

            echo "  [módulos] MESA={$mesaId}  MESA-GLPI={$glpiId}  PLANTILLA={$plantillaId}  VALIDADOR={$validadorId}  TABLERO={$tableroId}\n";

            // ----------------------------------------------------------------
            // 2. PERMISOS
            // ----------------------------------------------------------------

            $permisos = [
                // MESA-GLPI-PLANTILLA
                [
                    'id_modulo'   => $plantillaId,
                    'codigo'      => 'plantillas-glpi-visible',
                    'nombre'      => 'Plantillas GLPI Visible',
                    'descripcion' => 'Acceso visible a Plantillas GLPI',
                    'tipo'        => 'accion',
                    'icono'       => null,
                    'orden'       => 1,
                ],
                [
                    'id_modulo'   => $plantillaId,
                    'codigo'      => 'mesa-glpi-plantilla-crear',
                    'nombre'      => 'Crear Plantilla',
                    'descripcion' => 'Permite crear plantillas GLPI',
                    'tipo'        => 'boton',
                    'icono'       => null,
                    'orden'       => 2,
                ],
                [
                    'id_modulo'   => $plantillaId,
                    'codigo'      => 'mesa-glpi-plantilla-editar',
                    'nombre'      => 'Editar Plantilla',
                    'descripcion' => 'Permite editar plantillas GLPI',
                    'tipo'        => 'boton',
                    'icono'       => null,
                    'orden'       => 3,
                ],
                // MESA-GLPI-VALIDADOR
                [
                    'id_modulo'   => $validadorId,
                    'codigo'      => 'validador-glpi-visible',
                    'nombre'      => 'Validador GLPI Visible',
                    'descripcion' => 'Acceso al validador GLPI',
                    'tipo'        => 'boton',
                    'icono'       => null,
                    'orden'       => 1,
                ],
                // MESA-GLPI-TABLERO
                [
                    'id_modulo'   => $tableroId,
                    'codigo'      => 'tablero-tic-visible',
                    'nombre'      => 'Tablero TIC Visible',
                    'descripcion' => 'Acceso visible al Tablero TIC',
                    'tipo'        => 'accion',
                    'icono'       => null,
                    'orden'       => 1,
                ],
                [
                    'id_modulo'   => $tableroId,
                    'codigo'      => 'mesa-glpi-tablero-notificar',
                    'nombre'      => 'Notificaciones Teams',
                    'descripcion' => 'Enviar notificaciones por Teams desde el Tablero TIC',
                    'tipo'        => 'boton',
                    'icono'       => null,
                    'orden'       => 2,
                ],
                [
                    'id_modulo'   => $tableroId,
                    'codigo'      => 'mesa-glpi-tablero-ver',
                    'nombre'      => 'Ver Tablero TIC',
                    'descripcion' => 'Ver detalle del Tablero TIC',
                    'tipo'        => 'accion',
                    'icono'       => null,
                    'orden'       => 3,
                ],
            ];

            foreach ($permisos as $p) {
                DB::table('seg_permisos')->updateOrInsert(
                    ['codigo' => $p['codigo']],
                    [
                        'id_modulo'   => $p['id_modulo'],
                        'nombre'      => $p['nombre'],
                        'codigo'      => $p['codigo'],
                        'descripcion' => $p['descripcion'],
                        'tipo'        => $p['tipo'],
                        'icono'       => $p['icono'],
                        'orden'       => $p['orden'],
                        'estado'      => 1,
                        'created_at'  => $now,
                        'updated_at'  => $now,
                    ]
                );
            }

            $permisoIds = DB::table('seg_permisos')
                ->whereIn('codigo', array_column($permisos, 'codigo'))
                ->pluck('id', 'codigo');

            echo "  [permisos] creados/actualizados: " . count($permisoIds) . "\n";

            // ----------------------------------------------------------------
            // 3. USUARIO OBJETIVO
            // ----------------------------------------------------------------

            $user = DB::table('users')->where('id', 17)->first();
            if (!$user) {
                $user = DB::table('users')->where('email', 'jscabreras@medilaser.com.co')->first();
            }
            if (!$user) {
                // Buscar primer usuario con rol super-admin como fallback
                $superRol = DB::table('seg_roles_custom')
                    ->where('codigo', 'super-administrador')
                    ->orWhere('codigo', 'administrador')
                    ->orWhere('es_admin', 1)
                    ->orderBy('id')
                    ->first();
                if ($superRol) {
                    $ur = DB::table('seg_usuario_rol')->where('id_rol', $superRol->id)->first();
                    if ($ur) {
                        $user = DB::table('users')->where('id', $ur->user_id)->first();
                    }
                }
            }

            if (!$user) {
                echo "  [advertencia] No se encontró usuario objetivo. Se crean módulos y permisos pero NO se asignan.\n";
                return;
            }

            echo "  [usuario] id={$user->id}  email={$user->email}\n";

            // ----------------------------------------------------------------
            // 4. ROL ADMINISTRADOR
            // ----------------------------------------------------------------

            DB::table('seg_roles_custom')->updateOrInsert(
                ['codigo' => 'super-administrador'],
                [
                    'nombre'      => 'Super Administrador',
                    'codigo'      => 'super-administrador',
                    'id_empresa'  => 1,
                    'descripcion' => 'Rol con acceso total al sistema',
                    'es_admin'    => 1,
                    'estado'      => 1,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]
            );
            $rolId = DB::table('seg_roles_custom')->where('codigo', 'super-administrador')->value('id');

            echo "  [rol] super-administrador id={$rolId}\n";

            // ----------------------------------------------------------------
            // 5. PERFIL (seg_perfiles) POR MÓDULO
            //    Un perfil "Mesa de Servicio - Admin" asociado al módulo raíz MESA
            // ----------------------------------------------------------------

            DB::table('seg_perfiles')->updateOrInsert(
                ['codigo' => 'mesa-servicio-admin'],
                [
                    'nombre'         => 'Mesa de Servicio - Admin',
                    'codigo'         => 'mesa-servicio-admin',
                    'id_modulo'      => $mesaId,
                    'descripcion'    => 'Perfil con acceso completo a Mesa de Servicio',
                    'puede_crear'    => 1,
                    'puede_leer'     => 1,
                    'puede_editar'   => 1,
                    'puede_eliminar' => 1,
                    'permisos_extra' => null,
                    'estado'         => 1,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]
            );
            $perfilId = DB::table('seg_perfiles')->where('codigo', 'mesa-servicio-admin')->value('id');

            echo "  [perfil] mesa-servicio-admin id={$perfilId}\n";

            // ----------------------------------------------------------------
            // 6. ASIGNAR PERMISOS AL PERFIL (seg_perfil_permiso)
            // ----------------------------------------------------------------

            $asignados = 0;
            foreach ($permisoIds as $permCodigo => $permId) {
                $existe = DB::table('seg_perfil_permiso')
                    ->where('id_perfil', $perfilId)
                    ->where('id_permiso', $permId)
                    ->exists();

                if (!$existe) {
                    DB::table('seg_perfil_permiso')->insert([
                        'id_perfil'  => $perfilId,
                        'id_permiso' => $permId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $asignados++;
                }
            }

            echo "  [perfil_permiso] permisos nuevos asignados al perfil: {$asignados}\n";

            // ----------------------------------------------------------------
            // 7. VINCULAR PERFIL AL ROL (seg_rol_perfil)
            // ----------------------------------------------------------------

            $rolPerfilExiste = DB::table('seg_rol_perfil')
                ->where('id_rol', $rolId)
                ->where('id_perfil', $perfilId)
                ->exists();

            if (!$rolPerfilExiste) {
                DB::table('seg_rol_perfil')->insert([
                    'id_rol'     => $rolId,
                    'id_perfil'  => $perfilId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                echo "  [rol_perfil] vinculado rol={$rolId} → perfil={$perfilId}\n";
            } else {
                echo "  [rol_perfil] ya existía rol={$rolId} → perfil={$perfilId}\n";
            }

            // ----------------------------------------------------------------
            // 8. ASIGNAR ROL AL USUARIO (seg_usuario_rol)
            // ----------------------------------------------------------------

            $usuarioRolExiste = DB::table('seg_usuario_rol')
                ->where('user_id', $user->id)
                ->where('id_rol', $rolId)
                ->where('id_empresa', 1)
                ->exists();

            if (!$usuarioRolExiste) {
                DB::table('seg_usuario_rol')->insert([
                    'user_id'    => $user->id,
                    'id_rol'     => $rolId,
                    'id_empresa' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                echo "  [usuario_rol] asignado user={$user->id} → rol={$rolId} empresa=1\n";
            } else {
                echo "  [usuario_rol] ya existía user={$user->id} → rol={$rolId} empresa=1\n";
            }

            echo "\n  ✔ MesaServicioDevSeeder completado.\n";
        });
    }
}
