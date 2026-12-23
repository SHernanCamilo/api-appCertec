<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Verificación en dos pasos (TOTP) para el panel Administrador.
 * El secreto se guarda cifrado; los códigos de respaldo, solo como hash.
 */
return new class extends Migration
{
    protected $connection = 'control';

    public function up(): void
    {
        Schema::connection('control')->create('usuario_mfa', function (Blueprint $table) {
            $table->unsignedBigInteger('usuario_id')->primary();
            $table->text('secreto'); // cifrado
            $table->timestamp('confirmado_at')->nullable(); // null = enrolamiento sin terminar
            $table->unsignedBigInteger('ultimo_paso')->nullable(); // evita reutilizar un código ya usado
            $table->json('codigos_respaldo')->nullable(); // hashes
            $table->unsignedSmallInteger('intentos_fallidos')->default(0);
            $table->timestamp('bloqueado_hasta')->nullable();
            $table->timestamp('ultimo_uso_at')->nullable();
            $table->timestamps();
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection('control')->dropIfExists('usuario_mfa');
    }
};
