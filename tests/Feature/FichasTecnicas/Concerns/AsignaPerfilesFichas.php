<?php

declare(strict_types=1);

namespace Tests\Feature\FichasTecnicas\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Asigna a un usuario de prueba un rol propio (`seg_roles_custom`) enlazado a
 * perfiles `FICHAS-*` (migración `2026_12_16_000002_crear_perfiles_fichas_tecnicas`).
 *
 * Todo se crea dentro de la transacción de la prueba (DatabaseTransactions), así
 * que no deja rastro en la base. Requiere que la migración de perfiles esté
 * aplicada en la base de pruebas.
 */
trait AsignaPerfilesFichas
{
    /**
     * Crea un rol propio con los perfiles indicados y se lo asigna al usuario.
     *
     * @param  bool  $esAdmin  Marca el rol como administrador (pasa todas las comprobaciones).
     * @return int  id del rol creado
     */
    protected function asignarPerfilesFichas(int $userId, array $perfiles, bool $esAdmin = false): int
    {
        $idRol = (int) DB::table('seg_roles_custom')->insertGetId([
            'nombre'      => 'QA Fichas '.uniqid(),
            'codigo'      => 'QA'.uniqid(),
            'id_empresa'  => null,
            'descripcion' => 'Rol de prueba (se revierte con la transacción)',
            'es_admin'    => $esAdmin ? 1 : 0,
            'estado'      => 1,
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        foreach ($perfiles as $codigoPerfil) {
            $idPerfil = DB::table('seg_perfiles')->where('codigo', $codigoPerfil)->value('id');

            if ($idPerfil === null) {
                $this->fail(
                    "No existe el perfil {$codigoPerfil}: aplique la migración 2026_12_16_000002_crear_perfiles_fichas_tecnicas."
                );
            }

            DB::table('seg_rol_perfil')->insert([
                'id_rol'     => $idRol,
                'id_perfil'  => $idPerfil,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('seg_rol_user')->insert([
            'user_id'    => $userId,
            'rol_id'     => $idRol,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $idRol;
    }
}
