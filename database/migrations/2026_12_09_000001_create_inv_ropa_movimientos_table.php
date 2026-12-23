<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bajas y entregas de ropa hospitalaria.
 *
 * No modifican el conteo cerrado. Guardan cuántas unidades de una prenda
 * se dieron de baja o se entregaron, y la unidad funcional afectada.
 * La sucursal y la sede se copian de la unidad al registrarlas, igual que
 * al iniciar un inventario.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inv_ropa_movimientos', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 10)->comment('baja o entrega');
            $table->foreignId('id_prenda')->constrained('inv_ropa_prendas');
            $table->foreignId('id_unidad_funcional')->constrained('config_unidades_funcionales');
            $table->foreignId('id_sucursal')->constrained('config_ubi_sucursales');
            $table->foreignId('id_sede')->nullable()->constrained('config_ubi_sede');
            $table->unsignedInteger('cantidad');
            $table->date('fecha');
            $table->string('observacion', 255)->nullable();
            $table->foreignId('id_usuario')->constrained('users');
            $table->timestamps();

            $table->index(['id_sucursal', 'id_sede', 'tipo', 'fecha'], 'inv_ropa_mov_ubicacion');
            $table->index(['id_unidad_funcional', 'tipo'], 'inv_ropa_mov_unidad');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inv_ropa_movimientos');
    }
};
