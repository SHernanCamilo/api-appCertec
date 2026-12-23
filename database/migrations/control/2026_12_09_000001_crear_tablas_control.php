<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas de la base central de control (conexión 'control').
 */
return new class extends Migration
{
    protected $connection = 'control';

    public function up(): void
    {
        Schema::connection('control')->create('empresas', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 100);
            $table->string('prefijo', 10);
            $table->string('nit', 20)->nullable();
            $table->boolean('estado')->default(true);
            $table->timestamps();

            $table->index('prefijo');
        });

        Schema::connection('control')->create('empresa_conexiones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('motor', 20)->default('mysql');
            $table->string('host', 255);
            $table->unsignedSmallInteger('puerto')->default(3306);
            $table->string('base_datos', 128);
            $table->string('usuario', 128);
            $table->text('password')->nullable(); // texto cifrado
            $table->string('charset', 20)->default('utf8mb4');
            $table->string('collation', 40)->default('utf8mb4_unicode_ci');
            $table->string('estado', 20)->default('activa'); // activa, mantenimiento, inactiva
            $table->string('version_esquema', 40)->nullable();
            $table->timestamp('ultima_verificacion_at')->nullable();
            $table->timestamps();

            $table->unique('empresa_id');
        });

        Schema::connection('control')->create('empresa_azure_apps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('proposito', 40); // login, tenant_sync, almacenamiento, correo
            $table->string('tenant_id', 64)->nullable();
            $table->string('client_id', 64)->nullable();
            $table->text('client_secret')->nullable(); // cifrado
            $table->string('redirect_uri', 500)->nullable();
            $table->json('extra')->nullable(); // solo datos NO secretos
            $table->boolean('activo')->default(true);
            $table->timestamps();

            $table->unique(['empresa_id', 'proposito']);
        });

        Schema::connection('control')->create('empresa_configuraciones', function (Blueprint $table) {
            $table->id();
            // NULL = configuración global. En MySQL/MariaDB los NULL no colisionan en índices únicos,
            // por eso empresa_scope (columna generada = IFNULL(empresa_id, 0)) entra en el único:
            // así las filas globales también son únicas a nivel de base de datos.
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->string('grupo', 60);
            $table->string('clave', 100);
            $table->text('valor')->nullable();
            $table->boolean('cifrado')->default(false);
            $table->unsignedBigInteger('empresa_scope')->storedAs('IFNULL(empresa_id, 0)');
            $table->timestamps();

            $table->foreign('empresa_id')->references('id')->on('empresas')->restrictOnDelete();
            $table->unique(['empresa_scope', 'grupo', 'clave']);
        });

        Schema::connection('control')->create('control_auditoria', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable(); // sin FK
            $table->string('accion', 60);
            $table->string('entidad', 60);
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->json('detalle')->nullable(); // NUNCA secretos
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index('accion');
        });
    }

    public function down(): void
    {
        Schema::connection('control')->dropIfExists('control_auditoria');
        Schema::connection('control')->dropIfExists('empresa_configuraciones');
        Schema::connection('control')->dropIfExists('empresa_azure_apps');
        Schema::connection('control')->dropIfExists('empresa_conexiones');
        Schema::connection('control')->dropIfExists('empresas');
    }
};
