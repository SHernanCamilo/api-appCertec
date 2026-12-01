<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Separa los dos conceptos que hoy comparten la columna `id_user`:
 *
 *   id_person -> config_person_tercero.id  (la persona: empleado o tercero)
 *   id_user   -> users.id                  (auditoria: quien hizo la asignacion)
 *
 * Hasta ahora `id_user` guardaba el id de la persona (sin FK). Se renombra a `id_person`
 * con FK real y se crea un `id_user` nuevo, nullable, para la auditoria.
 * En config_unidades_fun_terceros se renombra `id_tercero` a `id_person`.
 */
return new class extends Migration
{
    /** tabla => columna actual que guarda a la persona */
    private const TABLAS = [
        'config_unidades_fun_usuarios'    => 'id_user',
        'config_unidades_fun_responsable' => 'id_user',
        'config_unidades_fun_terceros'    => 'id_tercero',
    ];

    public function up(): void
    {
        // 1) Verificar integridad antes de tocar nada (DDL de MySQL no es transaccional).
        foreach (self::TABLAS as $tabla => $columna) {
            if (!Schema::hasTable($tabla) || Schema::hasColumn($tabla, 'id_person')) {
                continue;
            }

            $huerfanos = DB::table("{$tabla} as t")
                ->leftJoin('config_person_tercero as p', 'p.id', '=', "t.{$columna}")
                ->whereNull('p.id')
                ->count();

            if ($huerfanos > 0) {
                throw new RuntimeException(
                    "{$tabla}.{$columna} tiene {$huerfanos} filas que no existen en config_person_tercero. " .
                    'Depure esos registros antes de migrar.'
                );
            }
        }

        // 2) Renombrar, crear FK de persona y columna de auditoria.
        foreach (self::TABLAS as $tabla => $columna) {
            if (!Schema::hasTable($tabla) || Schema::hasColumn($tabla, 'id_person')) {
                continue;
            }

            DB::statement("ALTER TABLE `{$tabla}` CHANGE `{$columna}` `id_person` BIGINT UNSIGNED NOT NULL");

            Schema::table($tabla, function (Blueprint $table) use ($tabla, $columna) {
                $table->foreign('id_person', "fk_{$tabla}_person")
                    ->references('id')->on('config_person_tercero')
                    ->cascadeOnDelete();

                if ($columna === 'id_tercero' || !Schema::hasColumn($tabla, 'id_user')) {
                    $table->unsignedBigInteger('id_user')->nullable()->after('id_person')
                        ->comment('users.id que realizo la asignacion (auditoria)');
                    $table->foreign('id_user', "fk_{$tabla}_user")
                        ->references('id')->on('users')
                        ->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla => $columna) {
            if (!Schema::hasTable($tabla) || !Schema::hasColumn($tabla, 'id_person')) {
                continue;
            }

            Schema::table($tabla, function (Blueprint $table) use ($tabla) {
                $table->dropForeign("fk_{$tabla}_user");
                $table->dropForeign("fk_{$tabla}_person");
                $table->dropColumn('id_user');
            });

            DB::statement("ALTER TABLE `{$tabla}` CHANGE `id_person` `{$columna}` BIGINT UNSIGNED NOT NULL");
        }
    }
};
