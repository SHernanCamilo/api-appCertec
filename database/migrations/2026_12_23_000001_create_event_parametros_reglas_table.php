<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('event_parametros_reglas')) {
            Schema::create('event_parametros_reglas', function (Blueprint $table) {
                $table->id();
                $table->unsignedInteger('duracion_minima_minutos')->default(30);
                $table->decimal('duracion_maxima_horas', 8, 2)->nullable();
                $table->decimal('suma_horas_maxima', 8, 2)->nullable();
                $table->boolean('cruce_activo')->default(true);
                $table->json('cruce_estados')->nullable();
                $table->boolean('permitir_fechas_pasadas')->default(true);
                $table->boolean('permitir_fechas_futuras')->default(true);
                $table->unsignedInteger('dias_atras')->nullable();
                $table->unsignedInteger('dias_adelante')->nullable();
                $table->decimal('redondeo_desde', 4, 2)->default(0.55);
                $table->json('estados_editar')->nullable();
                $table->boolean('permitir_corregir_rechazo')->default(true);
                $table->json('estados_anular')->nullable();
                $table->boolean('rechazo_devuelve_aprobar')->default(true);
                $table->boolean('rechazo_devuelve_autorizar')->default(true);
                $table->boolean('rechazo_devuelve_digitalizar')->default(false);
                $table->json('campos_bloqueados_correccion')->nullable();
                $table->boolean('comentario_obligatorio_crear')->default(false);
                $table->boolean('comentario_obligatorio_aprobar')->default(false);
                $table->boolean('comentario_obligatorio_rechazar')->default(false);
                $table->timestamps();
            });
        }

        if (DB::table('event_parametros_reglas')->count() === 0) {
            DB::table('event_parametros_reglas')->insert([
                'duracion_minima_minutos' => 30,
                'cruce_activo' => true,
                'cruce_estados' => json_encode([1, 2, 3, 5]),
                'permitir_fechas_pasadas' => true,
                'permitir_fechas_futuras' => true,
                'redondeo_desde' => 0.55,
                'estados_editar' => json_encode([1]),
                'permitir_corregir_rechazo' => true,
                'estados_anular' => json_encode([1, 4]),
                'rechazo_devuelve_aprobar' => true,
                'rechazo_devuelve_autorizar' => true,
                'rechazo_devuelve_digitalizar' => false,
                'campos_bloqueados_correccion' => json_encode(['empleado', 'unidad_funcional', 'empleado_cubre']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('event_parametros_reglas');
    }
};
