<?php

declare(strict_types=1);

use App\Services\Control\Permisos\CatalogoPermisos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permisos del panel Administrador: catálogo, roles de plataforma y asignación a usuarios.
 * Viven en el control porque aplican a toda la plataforma, no a una empresa.
 */
return new class extends Migration
{
    protected $connection = 'control';

    public function up(): void
    {
        Schema::connection('control')->create('plataforma_permisos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 80)->unique();
            $table->string('nombre', 120);
            $table->string('grupo', 60);
            $table->string('descripcion', 255)->nullable();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
        });

        Schema::connection('control')->create('plataforma_roles', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 80)->unique();
            $table->string('descripcion', 255)->nullable();
            $table->boolean('sistema')->default(false); // los roles de sistema no se editan ni se borran
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::connection('control')->create('plataforma_rol_permisos', function (Blueprint $table) {
            $table->unsignedBigInteger('rol_id');
            $table->unsignedBigInteger('permiso_id');
            $table->primary(['rol_id', 'permiso_id']);
            $table->foreign('rol_id')->references('id')->on('plataforma_roles')->cascadeOnDelete();
            $table->foreign('permiso_id')->references('id')->on('plataforma_permisos')->cascadeOnDelete();
        });

        Schema::connection('control')->create('plataforma_usuario_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('rol_id');
            $table->unsignedBigInteger('otorgado_por')->nullable();
            $table->timestamps();
            $table->primary(['usuario_id', 'rol_id']);
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            $table->foreign('rol_id')->references('id')->on('plataforma_roles')->cascadeOnDelete();
        });

        CatalogoPermisos::sincronizar('control');
    }

    public function down(): void
    {
        Schema::connection('control')->dropIfExists('plataforma_usuario_roles');
        Schema::connection('control')->dropIfExists('plataforma_rol_permisos');
        Schema::connection('control')->dropIfExists('plataforma_roles');
        Schema::connection('control')->dropIfExists('plataforma_permisos');
    }
};