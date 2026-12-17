<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Validación de la ficha por la agremiación mediante enlace público por correo.
 *
 * Solo se guarda el hash (sha256) del token: el token en claro viaja únicamente
 * en el correo. Cada emisión crea una fila nueva; las anteriores de la misma
 * ficha se invalidan (`usado_en` queda nulo y `expira_en` se adelanta), de modo
 * que solo existe un enlace activo por ficha.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fich_validaciones_agremiacion')) {
            return;
        }

        Schema::create('fich_validaciones_agremiacion', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('id_ficha');
            $table->unsignedBigInteger('id_agremiacion');
            $table->string('correo_destino', 150);
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expira_en');
            $table->dateTime('usado_en')->nullable();
            $table->enum('decision', ['aceptada', 'rechazada'])->nullable();
            $table->string('nombre_validador', 255)->nullable();
            $table->string('documento_validador', 50)->nullable();
            $table->text('observacion')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->unsignedBigInteger('enviado_por')->nullable();
            $table->unsignedInteger('reenvios')->default(0);
            $table->timestamps();

            $table->index(['id_ficha', 'usado_en', 'expira_en'], 'fvag_ficha_activa_idx');

            $table->foreign('id_ficha', 'fvag_ficha_fk')
                ->references('id')->on('fich_fichas')->cascadeOnDelete();
            $table->foreign('id_agremiacion', 'fvag_agremiacion_fk')
                ->references('id')->on('fich_agremiaciones')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fich_validaciones_agremiacion');
    }
};
