<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permiso `fichas-juridica` y perfil `FICHAS-JURIDICA` (Fichas Técnicas, fase 2).
 *
 * Jurídica recibe un correo cuando la Vicepresidencia Financiera aprueba una
 * ficha (la agremiación queda pendiente de validar). Los destinatarios son los
 * usuarios activos con el permiso `fichas-juridica`, más los correos extra que
 * se parametricen en `wf_pasos.reglas` del paso de aprobación (ver migración
 * 2026_12_17_000004).
 *
 * El perfil no se asigna a ningún rol ni usuario: lo hace el administrador.
 *
 * Idempotente (clave: seg_permisos.codigo, seg_perfiles.codigo y el par
 * perfil/permiso). `down()` borra solo el permiso y el perfil de esta migración
 * y sus vínculos.
 */
return new class extends Migration
{
    private const PERMISO  = 'fichas-juridica';
    private const PERFIL   = 'FICHAS-JURIDICA'; // seg_perfiles.codigo admite 20 caracteres
    private const MODULO   = 'CONT-FICHAS-BANDEJA'; // módulo 97

    private const PERMISOS_PERFIL = [
        'fichas-visible', 'fichas-bandeja-visible', 'fichas-ver', 'fichas-pdf', 'fichas-juridica',
    ];

    public function up(): void
    {
        foreach (['seg_perfiles', 'seg_perfil_permiso', 'seg_permisos', 'seg_modulos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                return;
            }
        }

        $idModulo = DB::table('seg_modulos')->where('codigo', self::MODULO)->value('id');

        if ($idModulo === null) {
            // Sin el módulo de Fichas (migración 2026_09_03_000002) no hay a qué colgarlo.
            return;
        }

        DB::transaction(function () use ($idModulo): void {
            $ahora = now();

            DB::table('seg_permisos')->insertOrIgnore([
                'id_modulo'   => $idModulo,
                'nombre'      => 'Jurídica: notificación de fichas aprobadas',
                'codigo'      => self::PERMISO,
                'descripcion' => 'Recibe el aviso cuando la Vicepresidencia Financiera aprueba una ficha técnica.',
                'tipo'        => 'accion',
                'orden'       => 0,
                'estado'      => 1,
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ]);

            DB::table('seg_perfiles')->insertOrIgnore([
                'codigo'         => self::PERFIL,
                'nombre'         => 'Fichas - Jurídica',
                'id_modulo'      => $idModulo,
                'descripcion'    => 'Consulta fichas técnicas y recibe el aviso de las aprobadas por la Vicepresidencia Financiera.',
                'puede_crear'    => 0,
                'puede_leer'     => 1,
                'puede_editar'   => 0,
                'puede_eliminar' => 0,
                'permisos_extra' => null,
                'estado'         => 1,
                'created_at'     => $ahora,
                'updated_at'     => $ahora,
            ]);

            $idPerfil = DB::table('seg_perfiles')->where('codigo', self::PERFIL)->value('id');

            foreach (DB::table('seg_permisos')->whereIn('codigo', self::PERMISOS_PERFIL)->pluck('id') as $idPermiso) {
                $existe = DB::table('seg_perfil_permiso')
                    ->where('id_perfil', $idPerfil)
                    ->where('id_permiso', $idPermiso)
                    ->exists();

                if (! $existe) {
                    DB::table('seg_perfil_permiso')->insert([
                        'id_perfil'  => $idPerfil,
                        'id_permiso' => $idPermiso,
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_perfiles') || ! Schema::hasTable('seg_permisos')) {
            return;
        }

        $idPerfil  = DB::table('seg_perfiles')->where('codigo', self::PERFIL)->value('id');
        $idPermiso = DB::table('seg_permisos')->where('codigo', self::PERMISO)->value('id');

        if ($idPerfil !== null) {
            if (Schema::hasTable('seg_perfil_permiso')) {
                DB::table('seg_perfil_permiso')->where('id_perfil', $idPerfil)->delete();
            }
            if (Schema::hasTable('seg_rol_perfil')) {
                DB::table('seg_rol_perfil')->where('id_perfil', $idPerfil)->delete();
            }
            DB::table('seg_perfiles')->where('id', $idPerfil)->delete();
        }

        if ($idPermiso !== null) {
            if (Schema::hasTable('seg_perfil_permiso')) {
                DB::table('seg_perfil_permiso')->where('id_permiso', $idPermiso)->delete();
            }
            DB::table('seg_permisos')->where('id', $idPermiso)->delete();
        }
    }
};
