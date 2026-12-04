<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Agrega perfil de jornada y tabla de perfiles parametrizables.
     *
     * Normativa colombiana de referencia:
     *  - Ley 2101/2021 y Ley 2466/2025: jornada maxima para trabajadores en general
     *  - Art. 161 CST: jornada ordinaria max 8 h/dia, 48 h/sem (reducida a 42 h para 2026)
     *  - Decreto 1083/2015: jornada funcionarios publicos (8 h/dia, 44 h/sem)
     *  - Decreto 1042/1978 + Ley 909/2004: empleados publicos del sector salud
     *  - Resolucion 2003/2014 MSPS: habilitacion IPS, turnos minimos de 6 h
     *  - Art. 160 CST: trabajo nocturno desde las 10 pm (antes de Ley 2466),
     *    desde 19:00 a partir del 25/dic/2025 (Ley 2466)
     */
    public function up(): void
    {
        // 1. Tabla de perfiles de jornada (parametrizables por empresa)
        if (!Schema::hasTable('humtal_perfiles_jornada')) {
            Schema::create('humtal_perfiles_jornada', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('id_empresa')->nullable()->index();
                $table->string('codigo', 30)->unique();
                $table->string('nombre', 100);
                $table->text('descripcion')->nullable();
                $table->string('icono', 50)->default('pi pi-users');
                // Valores por defecto del perfil (pre-rellena el formulario)
                $table->decimal('horas_max_dia_defecto', 4, 2)->default(8.00);
                $table->decimal('horas_max_semana_defecto', 5, 2)->default(42.00);
                $table->decimal('horas_extra_max_dia_defecto', 4, 2)->default(2.00);
                $table->decimal('horas_extra_max_semana_defecto', 5, 2)->default(12.00);
                $table->decimal('descanso_min_entre_turnos_defecto', 4, 2)->default(8.00);
                $table->tinyInteger('dias_descanso_min_semana_defecto')->unsigned()->default(1);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        // 2. Columna perfil en parametros_jornada
        if (!Schema::hasColumn('humtal_parametros_jornada', 'id_perfil_jornada')) {
            Schema::table('humtal_parametros_jornada', function (Blueprint $table) {
                $table->unsignedBigInteger('id_perfil_jornada')->nullable()->after('id_empresa');
                $table->foreign('id_perfil_jornada')->references('id')->on('humtal_perfiles_jornada')->nullOnDelete();
            });
        }

        // 3. Sembrar perfiles base (globales, sin empresa)
        $now = now();
        $perfiles = [
            [
                'codigo'                          => 'ASISTENCIAL',
                'nombre'                          => 'Asistencial',
                'descripcion'                     => 'Personal de salud con turnos rotativos (médicos, enfermeros, auxiliares). Jornada 42 h/sem, turnos de 6-12 h, mínimo 8 h de descanso entre turnos. Referencia: Ley 2101/2021, Res. 2003/2014 MSPS.',
                'icono'                           => 'pi pi-heart',
                'horas_max_dia_defecto'           => 12.00,
                'horas_max_semana_defecto'        => 42.00,
                'horas_extra_max_dia_defecto'     => 2.00,
                'horas_extra_max_semana_defecto'  => 12.00,
                'descanso_min_entre_turnos_defecto' => 8.00,
                'dias_descanso_min_semana_defecto' => 1,
            ],
            [
                'codigo'                          => 'ADMINISTRATIVO',
                'nombre'                          => 'Administrativo',
                'descripcion'                     => 'Personal de oficina/administrativo sin turnos rotativos. Jornada 8 h/día, 40 h/sem (lunes-viernes). Referencia: Art. 161 CST, Ley 2101/2021.',
                'icono'                           => 'pi pi-briefcase',
                'horas_max_dia_defecto'           => 8.00,
                'horas_max_semana_defecto'        => 42.00,
                'horas_extra_max_dia_defecto'     => 2.00,
                'horas_extra_max_semana_defecto'  => 12.00,
                'descanso_min_entre_turnos_defecto' => 11.00,
                'dias_descanso_min_semana_defecto' => 2,
            ],
            [
                'codigo'                          => 'SERVICIOS_GENERALES',
                'nombre'                          => 'Servicios generales',
                'descripcion'                     => 'Personal de apoyo (aseo, vigilancia, mantenimiento). Turnos 8 h con rotación. Referencia: Art. 161 CST.',
                'icono'                           => 'pi pi-wrench',
                'horas_max_dia_defecto'           => 8.00,
                'horas_max_semana_defecto'        => 42.00,
                'horas_extra_max_dia_defecto'     => 2.00,
                'horas_extra_max_semana_defecto'  => 12.00,
                'descanso_min_entre_turnos_defecto' => 8.00,
                'dias_descanso_min_semana_defecto' => 1,
            ],
            [
                'codigo'                          => 'DIRECTIVO',
                'nombre'                          => 'Directivo / Gerencia',
                'descripcion'                     => 'Cargos de dirección con jornada flexible. Sin límite rígido por día pero con tope semanal. Referencia: Art. 162 CST (exclusión jornada máxima para cargos de dirección).',
                'icono'                           => 'pi pi-star',
                'horas_max_dia_defecto'           => 10.00,
                'horas_max_semana_defecto'        => 50.00,
                'horas_extra_max_dia_defecto'     => 4.00,
                'horas_extra_max_semana_defecto'  => 20.00,
                'descanso_min_entre_turnos_defecto' => 8.00,
                'dias_descanso_min_semana_defecto' => 1,
            ],
        ];

        foreach ($perfiles as $p) {
            DB::table('humtal_perfiles_jornada')->updateOrInsert(
                ['codigo' => $p['codigo']],
                array_merge($p, ['id_empresa' => null, 'activo' => true, 'created_at' => $now, 'updated_at' => $now])
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('humtal_parametros_jornada', 'id_perfil_jornada')) {
            Schema::table('humtal_parametros_jornada', function (Blueprint $table) {
                $table->dropForeign(['id_perfil_jornada']);
                $table->dropColumn('id_perfil_jornada');
            });
        }
        Schema::dropIfExists('humtal_perfiles_jornada');
    }
};