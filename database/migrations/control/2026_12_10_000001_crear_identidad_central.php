<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identidad central: un usuario existe una sola vez y puede pertenecer a varias empresas.
 * Los ids de `usuarios` se conservan desde `users` para no reescribir referencias.
 */
return new class extends Migration
{
    protected $connection = 'control';

    public function up(): void
    {
        Schema::connection('control')->create('usuarios', function (Blueprint $table) {
            $table->unsignedBigInteger('id')->primary(); // id preservado de users.id
            $table->string('nombre', 255);
            $table->string('email', 255)->unique();
            $table->string('tipo_identificacion', 10)->nullable();
            $table->string('numero_identificacion', 50)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('cargo', 255)->nullable();
            $table->string('avatar', 255)->nullable();
            $table->string('microsoft_id', 255)->nullable();
            $table->string('tenant_id', 255)->nullable();
            $table->string('auth_type', 255)->default('local');
            $table->string('password', 255); // hash, nunca texto plano
            $table->timestamp('email_verified_at')->nullable();
            $table->boolean('estado')->default(true);
            $table->boolean('es_superadmin')->default(false);
            $table->timestamps();
            $table->index('numero_identificacion');
            $table->index('microsoft_id');
            $table->index('es_superadmin');
        });

        Schema::connection('control')->create('usuario_empresas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('empresa_id');
            $table->boolean('activo')->default(true);
            $table->boolean('predeterminada')->default(false);
            $table->unsignedBigInteger('otorgado_por')->nullable(); // sin FK: puede ser un usuario retirado
            $table->timestamps();
            $table->unique(['usuario_id', 'empresa_id']);
            $table->index('empresa_id');
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            $table->foreign('empresa_id')->references('id')->on('empresas')->restrictOnDelete();
        });

        Schema::connection('control')->create('usuario_contexto', function (Blueprint $table) {
            $table->unsignedBigInteger('usuario_id')->primary();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->timestamp('ultima_actualizacion')->useCurrent();
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            $table->foreign('empresa_id')->references('id')->on('empresas')->nullOnDelete();
        });

        Schema::connection('control')->create('empresa_dominios', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('dominio', 100)->unique();
            $table->string('tenant_id', 100)->nullable();
            $table->string('tenant_nombre', 100)->nullable();
            $table->boolean('activo')->default(true);
            $table->text('descripcion')->nullable();
            $table->timestamps();
            $table->foreign('empresa_id')->references('id')->on('empresas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('control')->dropIfExists('empresa_dominios');
        Schema::connection('control')->dropIfExists('usuario_contexto');
        Schema::connection('control')->dropIfExists('usuario_empresas');
        Schema::connection('control')->dropIfExists('usuarios');
    }
};
