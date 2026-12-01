+<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Renombra id_perfil_jornada → id_perfil en config_person_tercero.
 *
 * La tabla es un maestro genérico (personas, terceros, proveedores).
 * El nombre id_perfil es más neutro y no amarra la columna a un dominio
 * específico (jornada). La tabla humtal_perfiles_jornada seguirá siendo
 * la referencia; en el futuro podrían existir otros catálogos de perfiles.
 *
 * También renombra la FK en config_cargo (id_perfil_jornada → id_perfil)
 * para mantener coherencia.
 */
return new class extends Migration
{
    public function up(): void
    {
        // config_person_tercero
        if (Schema::hasColumn('config_person_tercero', 'id_perfil_jornada')
            && !Schema::hasColumn('config_person_tercero', 'id_perfil')) {
            DB::statement('ALTER TABLE `config_person_tercero` DROP FOREIGN KEY IF EXISTS `config_person_tercero_id_perfil_jornada_foreign`');
            DB::statement('ALTER TABLE `config_person_tercero` DROP FOREIGN KEY IF EXISTS `fk_person_perfil_jornada`');
            DB::statement('ALTER TABLE `config_person_tercero` CHANGE COLUMN `id_perfil_jornada` `id_perfil` BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE `config_person_tercero` ADD CONSTRAINT `fk_person_perfil` FOREIGN KEY (`id_perfil`) REFERENCES `humtal_perfiles_jornada`(`id`) ON DELETE SET NULL');
        }

        // config_cargo
        if (Schema::hasColumn('config_cargo', 'id_perfil_jornada')
            && !Schema::hasColumn('config_cargo', 'id_perfil')) {
            DB::statement('ALTER TABLE `config_cargo` DROP FOREIGN KEY IF EXISTS `config_cargo_id_perfil_jornada_foreign`');
            DB::statement('ALTER TABLE `config_cargo` DROP FOREIGN KEY IF EXISTS `fk_cargo_perfil_jornada`');
            DB::statement('ALTER TABLE `config_cargo` CHANGE COLUMN `id_perfil_jornada` `id_perfil` BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE `config_cargo` ADD CONSTRAINT `fk_cargo_perfil` FOREIGN KEY (`id_perfil`) REFERENCES `humtal_perfiles_jornada`(`id`) ON DELETE SET NULL');
        }

        // humtal_parametros_jornada — mantener id_perfil_jornada (es específico de jornada)
    }

    public function down(): void
    {
        if (Schema::hasColumn('config_person_tercero', 'id_perfil')) {
            Schema::table('config_person_tercero', function (Blueprint $table): void {
                $table->dropForeign(['id_perfil']);
                $table->renameColumn('id_perfil', 'id_perfil_jornada');
            });
            Schema::table('config_person_tercero', function (Blueprint $table): void {
                $table->foreign('id_perfil_jornada')->references('id')->on('humtal_perfiles_jornada')->nullOnDelete();
            });
        }
        if (Schema::hasColumn('config_cargo', 'id_perfil')) {
            Schema::table('config_cargo', function (Blueprint $table): void {
                $table->dropForeign(['id_perfil']);
                $table->renameColumn('id_perfil', 'id_perfil_jornada');
            });
            Schema::table('config_cargo', function (Blueprint $table): void {
                $table->foreign('id_perfil_jornada')->references('id')->on('humtal_perfiles_jornada')->nullOnDelete();
            });
        }
    }
};
