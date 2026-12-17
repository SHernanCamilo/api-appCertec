<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Agremiación de PRUEBA para el flujo de validación por correo (Fichas Técnicas).
 *
 * Solo para entornos locales / de pruebas: su correo recibe los enlaces de
 * validación reales. NO se ejecuta desde DatabaseSeeder.
 *
 *   php artisan db:seed --class=FichasAgremiacionPruebaSeeder
 *
 * Idempotente: se identifica por el NIT; re-ejecutarlo actualiza la misma fila.
 */
class FichasAgremiacionPruebaSeeder extends Seeder
{
    public const NIT = '900000000-T';

    public function run(): void
    {
        $ahora = now();

        $existe = DB::table('fich_agremiaciones')->where('nit', self::NIT)->exists();

        if ($existe) {
            DB::table('fich_agremiaciones')->where('nit', self::NIT)->update([
                'nombre'     => 'AGREMIACION PRUEBA JADE',
                'rep_legal'  => 'PRUEBA JADE',
                'correo'     => 'jscabreras@medilaser.com.co',
                'estado'     => 1,
                'updated_at' => $ahora,
            ]);
        } else {
            DB::table('fich_agremiaciones')->insert([
                'nombre'     => 'AGREMIACION PRUEBA JADE',
                'nit'        => self::NIT,
                'rep_legal'  => 'PRUEBA JADE',
                'correo'     => 'jscabreras@medilaser.com.co',
                'estado'     => 1,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        $this->command?->info('✓ Agremiación de prueba: AGREMIACION PRUEBA JADE (jscabreras@medilaser.com.co)');
    }
}
