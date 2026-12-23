<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Repara el esquema del Cuadro de Turnos en bases donde las migraciones de octubre
 * quedaron registradas como ejecutadas pero con una versión anterior de su contenido
 * (producción). En una base al día no hace nada.
 *
 *  - humtal_ct_auditoria, humtal_ct_festivo_regla, humtal_ct_cambio_turno: si les falta la columna
 *    clave del diseño actual, la tabla vieja se RENOMBRA (no se borra) a <tabla>_old_<fecha>
 *    y se vuelve a crear con la migración original.
 *  - config_unidades_fun_usuarios / _responsable / _terceros: deja id_person (persona, NOT NULL, FK)
 *    e id_user (auditoría, NULL, FK a users), igual que 2026_10_02_000001.
 *
 * No borra datos:
 *  - las tablas reconstruidas conservan su contenido en <tabla>_old_<fecha>;
 *  - antes de alterar un pivote se copia completo a <tabla>_bak_<fecha>;
 *  - id_user_audit no se elimina (se copia a id_user y la columna se conserva);
 *  - si id_person y id_user difieren en alguna fila, se aborta sin cambiar nada.
 *
 * Es idempotente: cada paso se omite si ya está aplicado.
 */
return new class extends Migration
{
    private const PIVOTES = [
        'config_unidades_fun_usuarios' => 'id_user',
        'config_unidades_fun_responsable' => 'id_user',
        'config_unidades_fun_terceros' => 'id_tercero',
    ];

    public function up(): void
    {
        $this->reconstruir('humtal_ct_auditoria', 'id_cuadro', '2026_10_01_000001_create_humtal_ct_auditoria_table.php');
        $this->reconstruir('humtal_ct_festivo_regla', 'base', '2026_10_01_000002_create_humtal_ct_festivo_regla_table.php');
        $this->reconstruir('humtal_ct_cambio_turno', 'id_person_origen', '2026_10_02_000002_validaciones_jornada_y_cambio_turno.php');

        foreach (self::PIVOTES as $tabla => $columnaPersona) {
            $this->repararPivote($tabla, $columnaPersona);
        }
    }

    public function down(): void
    {
        // Reparación de esquema: no se revierte. Las tablas anteriores quedaron como *_old_<fecha>.
    }

    /** Renombra la tabla vieja (conserva sus datos) y la crea de nuevo con la migración original. */
    private function reconstruir(string $tabla, string $columnaClave, string $archivo): void
    {
        if (! Schema::hasTable($tabla) || Schema::hasColumn($tabla, $columnaClave)) {
            return;
        }
        $respaldo = $tabla . '_old_' . date('Ymd');
        if (Schema::hasTable($respaldo)) {
            throw new RuntimeException("Ya existe {$respaldo}. Revísela antes de repetir la reparación.");
        }
        Schema::rename($tabla, $respaldo);
        (require database_path('migrations/' . $archivo))->up();
    }

    private function repararPivote(string $tabla, string $columnaPersona): void
    {
        if (! Schema::hasTable($tabla) || $this->existeFk($tabla, "fk_{$tabla}_person")) {
            return;
        }

        $this->respaldarPivote($tabla);

        if ($columnaPersona === 'id_tercero') {
            // terceros: id_tercero pasa a id_person y se agrega id_user (auditoría)
            if (Schema::hasColumn($tabla, 'id_tercero') && ! Schema::hasColumn($tabla, 'id_person')) {
                $this->verificarHuerfanos($tabla, 'id_tercero');
                DB::statement("ALTER TABLE `{$tabla}` CHANGE `id_tercero` `id_person` BIGINT UNSIGNED NOT NULL");
            }
            if (! Schema::hasColumn($tabla, 'id_user')) {
                DB::statement("ALTER TABLE `{$tabla}` ADD COLUMN `id_user` BIGINT UNSIGNED NULL COMMENT 'users.id que realizo la asignacion (auditoria)' AFTER `id_person`");
            }
        } else {
            // usuarios / responsable: id_user guardaba la persona; id_person puede estar vacío o ser copia
            if (! Schema::hasColumn($tabla, 'id_person')) {
                DB::statement("ALTER TABLE `{$tabla}` ADD COLUMN `id_person` BIGINT UNSIGNED NULL AFTER `id_user`");
            }
            // Si ya hay un id_person distinto de id_user no se adivina cuál es el correcto: se detiene
            $distintas = DB::table($tabla)->whereNotNull('id_person')->whereColumn('id_person', '!=', 'id_user')->count();
            if ($distintas > 0) {
                throw new RuntimeException("{$tabla}: {$distintas} filas con id_person distinto de id_user. Revíselas a mano antes de migrar.");
            }
            DB::statement("UPDATE `{$tabla}` SET `id_person` = `id_user` WHERE `id_person` IS NULL");
            $this->verificarHuerfanos($tabla, 'id_person');

            // El único nuevo se crea ANTES de quitar el viejo: la FK de la unidad necesita un índice que empiece por ella
            $unicoNuevo = "uq_{$tabla}_unidad_person";
            if (! $this->existeUnicoUnidadPersona($tabla)) {
                DB::statement("ALTER TABLE `{$tabla}` ADD UNIQUE KEY `{$unicoNuevo}` (`id_unidad_funcional`, `id_person`)");
            }
            $this->quitarIndicesDeColumna($tabla, 'id_user');
            DB::statement("ALTER TABLE `{$tabla}` MODIFY `id_user` BIGINT UNSIGNED NULL COMMENT 'users.id que realizo la asignacion (auditoria)'");
            if (Schema::hasColumn($tabla, 'id_user_audit')) {
                // El auditor válido se conserva; si el usuario ya no existe queda en NULL
                DB::statement("UPDATE `{$tabla}` t LEFT JOIN `users` u ON u.id = t.id_user_audit SET t.id_user = u.id");
                // id_user_audit se conserva como respaldo del dato original
            } else {
                DB::statement("UPDATE `{$tabla}` SET `id_user` = NULL");
            }
            DB::statement("ALTER TABLE `{$tabla}` MODIFY `id_person` BIGINT UNSIGNED NOT NULL");
        }

        $unico = "uq_{$tabla}_unidad_person";
        if (! $this->existeIndice($tabla, $unico) && ! $this->existeUnicoUnidadPersona($tabla)) {
            DB::statement("ALTER TABLE `{$tabla}` ADD UNIQUE KEY `{$unico}` (`id_unidad_funcional`, `id_person`)");
        }
        DB::statement("ALTER TABLE `{$tabla}` ADD CONSTRAINT `fk_{$tabla}_person` FOREIGN KEY (`id_person`) REFERENCES `config_person_tercero` (`id`) ON DELETE CASCADE");
        if (! $this->existeFk($tabla, "fk_{$tabla}_user")) {
            DB::statement("ALTER TABLE `{$tabla}` ADD CONSTRAINT `fk_{$tabla}_user` FOREIGN KEY (`id_user`) REFERENCES `users` (`id`) ON DELETE SET NULL");
        }
    }

    /** Copia completa del pivote antes de alterarlo (una vez por fecha). */
    private function respaldarPivote(string $tabla): void
    {
        $bak = $tabla . '_bak_' . date('Ymd');
        if (! Schema::hasTable($bak)) {
            DB::statement("CREATE TABLE `{$bak}` AS SELECT * FROM `{$tabla}`");
        }
    }

    private function verificarHuerfanos(string $tabla, string $columna): void
    {
        $n = DB::table("{$tabla} as t")->leftJoin('config_person_tercero as p', 'p.id', '=', "t.{$columna}")->whereNull('p.id')->count();
        if ($n > 0) {
            throw new RuntimeException("{$tabla}.{$columna} tiene {$n} filas que no existen en config_person_tercero. Depure esos registros antes de migrar.");
        }
    }

    private function existeFk(string $tabla, string $nombre): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))->where('TABLE_NAME', $tabla)
            ->where('CONSTRAINT_NAME', $nombre)->where('CONSTRAINT_TYPE', 'FOREIGN KEY')->exists();
    }

    private function existeIndice(string $tabla, string $nombre): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))->where('TABLE_NAME', $tabla)->where('INDEX_NAME', $nombre)->exists();
    }

    /** ¿Ya hay un único (unidad, persona)? Evita duplicar el índice de la migración original. */
    private function existeUnicoUnidadPersona(string $tabla): bool
    {
        $filas = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))->where('TABLE_NAME', $tabla)->where('NON_UNIQUE', 0)
            ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME', 'COLUMN_NAME']);
        $porIndice = [];
        foreach ($filas as $f) {
            $porIndice[$f->INDEX_NAME][] = $f->COLUMN_NAME;
        }
        foreach ($porIndice as $cols) {
            if ($cols === ['id_unidad_funcional', 'id_person']) {
                return true;
            }
        }

        return false;
    }

    /** Quita los índices (únicos o no) que incluyen la columna, salvo la clave primaria. */
    private function quitarIndicesDeColumna(string $tabla, string $columna): void
    {
        $indices = DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))->where('TABLE_NAME', $tabla)
            ->where('COLUMN_NAME', $columna)->where('INDEX_NAME', '!=', 'PRIMARY')->pluck('INDEX_NAME')->unique();
        foreach ($indices as $indice) {
            DB::statement("ALTER TABLE `{$tabla}` DROP INDEX `{$indice}`");
        }
    }
};
