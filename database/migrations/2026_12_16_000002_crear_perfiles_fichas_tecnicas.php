<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perfiles (`seg_perfiles`) del módulo Fichas Técnicas y su vínculo con los
 * permisos `fichas-*` (`seg_perfil_permiso`), creados por
 * `2026_09_03_000002_seed_modulo_fichas_tecnicas`.
 *
 * NO se asignan a ningún rol ni usuario: esa es una decisión del administrador
 * desde la pantalla de roles. Hasta que se asignen, los usuarios sin un perfil
 * de Fichas reciben 403 en el módulo (salvo los roles `es_admin`).
 *
 * Idempotente: cada perfil se identifica por `codigo` (único) y cada vínculo por
 * (id_perfil, id_permiso); re-ejecutarla no duplica nada. Los perfiles existentes
 * no se modifican. `down()` borra solo los perfiles `FICHAS-*` de esta lista y
 * sus vínculos con permisos (y los vínculos con roles de esos perfiles).
 *
 * Mapa perfil → módulo y permisos:
 *  - FICHAS-GENERADOR     (módulo 96 CONT-FICHAS-GEN)    Asistente administrativo
 *  - FICHAS-AUTORIZADOR   (módulo 97 CONT-FICHAS-BANDEJA) Director Médico
 *  - FICHAS-APROBADOR     (módulo 97 CONT-FICHAS-BANDEJA) Vicepresidencia Financiera
 *  - FICHAS-PARAM         (módulo 98 CONT-FICHAS-PARAM)  Parametrizador (el código
 *                          FICHAS-PARAMETRIZADOR excede los 20 caracteres de seg_perfiles.codigo)
 *  - FICHAS-VISOR         (módulo 97 CONT-FICHAS-BANDEJA) Solo consulta
 */
return new class extends Migration
{
    /**
     * codigo => [nombre, descripcion, módulo (seg_modulos.codigo), permisos]
     *
     * `seg_perfiles.codigo` admite 20 caracteres y `nombre` 50.
     */
    private const PERFILES = [
        'FICHAS-GENERADOR' => [
            'Fichas - Generador',
            'Asistente administrativo: crea, edita, envía y cancela sus fichas técnicas.',
            'CONT-FICHAS-GEN',
            [
                'fichas-visible', 'fichas-gen-visible', 'fichas-bandeja-visible',
                'fichas-generar', 'fichas-editar', 'fichas-enviar', 'fichas-cancelar',
                'fichas-solicitar-modif', 'fichas-pdf', 'fichas-ver',
                'fichas-cups-buscar', 'fichas-cups-visible',
            ],
        ],
        'FICHAS-AUTORIZADOR' => [
            'Fichas - Autorizador (Director Médico)',
            'Autoriza o devuelve las fichas de las sucursales asignadas en fich_autorizador_sucursal.',
            'CONT-FICHAS-BANDEJA',
            [
                'fichas-visible', 'fichas-bandeja-visible', 'fichas-ver', 'fichas-pdf',
                'fichas-autorizar', 'fichas-rechazar',
            ],
        ],
        'FICHAS-APROBADOR' => [
            'Fichas - Aprobador (VP Financiera)',
            'Aprueba o devuelve las fichas autorizadas y asigna el consecutivo oficial.',
            'CONT-FICHAS-BANDEJA',
            [
                'fichas-visible', 'fichas-bandeja-visible', 'fichas-ver', 'fichas-pdf',
                'fichas-aprobar', 'fichas-rechazar', 'fichas-cancelar',
            ],
        ],
        'FICHAS-PARAM' => [
            'Fichas - Parametrizador',
            'Administra los catálogos del módulo y consulta CUPS y homólogos.',
            'CONT-FICHAS-PARAM',
            [
                'fichas-visible', 'fichas-param-visible', 'fichas-parametrizar',
                'fichas-cups-buscar', 'fichas-cups-visible',
            ],
        ],
        'FICHAS-VISOR' => [
            'Fichas - Visor',
            'Solo consulta: ve todas las fichas y descarga el PDF, sin acciones.',
            'CONT-FICHAS-BANDEJA',
            ['fichas-visible', 'fichas-bandeja-visible', 'fichas-ver', 'fichas-pdf'],
        ],
    ];

    public function up(): void
    {
        foreach (['seg_perfiles', 'seg_perfil_permiso', 'seg_permisos', 'seg_modulos'] as $tabla) {
            if (! Schema::hasTable($tabla)) {
                return;
            }
        }

        DB::transaction(function (): void {
            $this->crearPerfiles();
        });
    }

    private function crearPerfiles(): void
    {
        $ahora = now();

        foreach (self::PERFILES as $codigo => [$nombre, $descripcion, $moduloCodigo, $permisos]) {
            $idModulo = DB::table('seg_modulos')->where('codigo', $moduloCodigo)->value('id');

            if ($idModulo === null) {
                // Sin el módulo de Fichas (migración 2026_09_03_000002) no hay a qué colgar el perfil.
                continue;
            }

            // Solo se crea si no existe: no se pisa un perfil que el administrador haya ajustado.
            DB::table('seg_perfiles')->insertOrIgnore([
                'codigo'         => $codigo,
                'nombre'         => $nombre,
                'id_modulo'      => $idModulo,
                'descripcion'    => $descripcion,
                'puede_crear'    => 0,
                'puede_leer'     => 1,
                'puede_editar'   => 0,
                'puede_eliminar' => 0,
                'permisos_extra' => null,
                'estado'         => 1,
                'created_at'     => $ahora,
                'updated_at'     => $ahora,
            ]);

            $idPerfil = DB::table('seg_perfiles')->where('codigo', $codigo)->value('id');
            $idsPermisos = DB::table('seg_permisos')->whereIn('codigo', $permisos)->pluck('id');

            foreach ($idsPermisos as $idPermiso) {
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
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('seg_perfiles')) {
            return;
        }

        $ids = DB::table('seg_perfiles')->whereIn('codigo', array_keys(self::PERFILES))->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        if (Schema::hasTable('seg_perfil_permiso')) {
            DB::table('seg_perfil_permiso')->whereIn('id_perfil', $ids)->delete();
        }

        if (Schema::hasTable('seg_rol_perfil')) {
            DB::table('seg_rol_perfil')->whereIn('id_perfil', $ids)->delete();
        }

        DB::table('seg_perfiles')->whereIn('id', $ids)->delete();
    }
};
