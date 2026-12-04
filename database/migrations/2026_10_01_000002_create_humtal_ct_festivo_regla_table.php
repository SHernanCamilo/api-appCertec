<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reglas parametrizables para generar los festivos de cada anio.
 *
 * base = 'fecha'  -> mes/dia fijos (ej. 25 de diciembre).
 * base = 'pascua' -> domingo de Pascua + dias_desde_pascua (ej. Viernes Santo = -2).
 * traslada_lunes  -> si la fecha no cae lunes, pasa al lunes siguiente (Ley 51 de 1983, "Ley Emiliani").
 * vigente_desde_anio / vigente_hasta_anio permiten activar o retirar un festivo por anio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('humtal_ct_festivo_regla', function (Blueprint $table) {
            $table->id();
            $table->string('pais', 2)->default('CO');
            $table->string('nombre', 150);
            $table->enum('base', ['fecha', 'pascua'])->default('fecha');
            $table->unsignedTinyInteger('mes')->nullable();
            $table->unsignedTinyInteger('dia')->nullable();
            $table->smallInteger('dias_desde_pascua')->nullable();
            $table->boolean('traslada_lunes')->default(false);
            $table->unsignedSmallInteger('vigente_desde_anio')->default(1983);
            $table->unsignedSmallInteger('vigente_hasta_anio')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->index(['pais', 'activo'], 'idx_festivo_regla_pais');
        });

        $f = fn (string $n, int $m, int $d, bool $lunes = false) =>
            ['nombre' => $n, 'base' => 'fecha', 'mes' => $m, 'dia' => $d, 'dias_desde_pascua' => null, 'traslada_lunes' => $lunes];
        $p = fn (string $n, int $off, bool $lunes = false) =>
            ['nombre' => $n, 'base' => 'pascua', 'mes' => null, 'dia' => null, 'dias_desde_pascua' => $off, 'traslada_lunes' => $lunes];

        $reglas = [
            $f('Año Nuevo', 1, 1),
            $f('Día de los Reyes Magos', 1, 6, true),
            $f('Día de San José', 3, 19, true),
            $p('Jueves Santo', -3),
            $p('Viernes Santo', -2),
            $f('Día del Trabajo', 5, 1),
            $p('Ascensión del Señor', 43, true),
            $p('Corpus Christi', 64, true),
            $p('Sagrado Corazón de Jesús', 71, true),
            $f('San Pedro y San Pablo', 6, 29, true),
            $f('Día de la Independencia', 7, 20),
            $f('Batalla de Boyacá', 8, 7),
            $f('La Asunción de la Virgen', 8, 15, true),
            $f('Día de la Raza', 10, 12, true),
            $f('Todos los Santos', 11, 1, true),
            $f('Independencia de Cartagena', 11, 11, true),
            $f('Inmaculada Concepción', 12, 8),
            $f('Navidad', 12, 25),
        ];

        $now = now();
        DB::table('humtal_ct_festivo_regla')->insert(array_map(
            fn ($r) => $r + ['pais' => 'CO', 'vigente_desde_anio' => 1983, 'activo' => true, 'created_at' => $now, 'updated_at' => $now],
            $reglas
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('humtal_ct_festivo_regla');
    }
};
