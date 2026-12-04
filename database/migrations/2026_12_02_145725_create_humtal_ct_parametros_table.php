<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // ── Tabla de parámetros globales del cuadro de turnos ──────────────
        // Almacena feature-flags y configuraciones que pueden activarse o
        // desactivarse sin despliegue de código.
        Schema::create('humtal_ct_parametros', function (Blueprint $table): void {
            $table->id();
            $table->string('clave', 60)->unique()->comment('Identificador del parámetro, ej: consentimiento_cambio_turno');
            $table->string('nombre', 100)->comment('Nombre legible en la UI');
            $table->text('descripcion')->nullable()->comment('Explicación detallada del parámetro y su impacto');
            $table->string('grupo', 60)->default('general')->comment('Agrupación visual: notificaciones, permisos, validaciones…');
            $table->boolean('activo')->default(false)->comment('Estado actual del parámetro');
            $table->string('valor', 500)->nullable()->comment('Valor de configuración opcional (JSON o texto simple)');
            $table->string('norma_referencia', 255)->nullable()->comment('Norma o resolución que respalda el parámetro');
            $table->string('norma_url', 500)->nullable()->comment('URL de la norma o resolución');
            $table->boolean('aprobado_por_normativa')->default(false)->comment('true = ya fue aprobado / falso = pendiente de aprobación');
            $table->unsignedBigInteger('modificado_por')->nullable()->comment('users.id');
            $table->timestamps();

            $table->index('grupo');
            $table->index('activo');
        });

        // ── Tabla de solicitudes de cambio de turno con consentimiento ────
        // Cuando el parámetro 'consentimiento_cambio_turno' está activo,
        // cada cambio genera una solicitud que ambas partes deben aceptar
        // antes de que se aplique al cuadro.
        Schema::create('humtal_ct_cambio_solicitud', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('id_cuadro');
            $table->unsignedBigInteger('id_unidad_funcional')->nullable();
            $table->enum('tipo', ['intercambio', 'cobertura'])->comment('intercambio = se intercambian días; cobertura = uno cubre al otro');
            $table->date('fecha')->comment('Fecha del turno afectado');
            $table->unsignedBigInteger('id_person_origen')->comment('config_person_tercero.id del solicitante');
            $table->unsignedBigInteger('id_person_destino')->comment('config_person_tercero.id del solicitado');
            $table->string('motivo', 500)->nullable()->comment('Motivo registrado por el encargado');

            // Estado global de la solicitud
            $table->enum('estado', [
                'pendiente',    // Creada, esperando respuestas
                'aprobada',     // Ambas partes aceptaron → se aplica al cuadro
                'rechazada',    // Al menos una parte rechazó
                'cancelada',    // Cancelada por el encargado antes de resolverse
                'expirada',     // Venció el plazo sin respuesta
            ])->default('pendiente');

            // Respuesta del empleado origen
            $table->enum('respuesta_origen', ['pendiente', 'aceptado', 'rechazado'])->default('pendiente');
            $table->string('motivo_rechazo_origen', 500)->nullable();
            $table->timestamp('respondido_origen_at')->nullable();
            $table->string('token_origen', 64)->unique()->comment('Token único para el enlace de email del empleado origen');

            // Respuesta del empleado destino
            $table->enum('respuesta_destino', ['pendiente', 'aceptado', 'rechazado'])->default('pendiente');
            $table->string('motivo_rechazo_destino', 500)->nullable();
            $table->timestamp('respondido_destino_at')->nullable();
            $table->string('token_destino', 64)->unique()->comment('Token único para el enlace de email del empleado destino');

            // Emails enviados (para reenvío y auditoría)
            $table->string('email_origen', 150)->nullable();
            $table->string('email_destino', 150)->nullable();
            $table->timestamp('enviado_at')->nullable()->comment('Cuándo se enviaron los correos');
            $table->timestamp('expira_at')->nullable()->comment('Fecha límite para responder (default: 48h)');

            // Auditoría
            $table->unsignedBigInteger('creado_por')->nullable()->comment('users.id del encargado que creó la solicitud');
            $table->unsignedBigInteger('id_cambio_turno')->nullable()->comment('humtal_ct_cambio_turno.id — se llena al aplicarse');
            $table->timestamps();

            $table->index(['id_cuadro', 'estado']);
            $table->index('id_person_origen');
            $table->index('id_person_destino');
            $table->index('token_origen');
            $table->index('token_destino');
            $table->index('estado');
        });

        // ── Seed inicial de parámetros ────────────────────────────────────
        $now = now();
        DB::table('humtal_ct_parametros')->insert([
            'clave'                   => 'consentimiento_cambio_turno',
            'nombre'                  => 'Consentimiento de cambio de turno',
            'descripcion'             => 'Cuando está activo, cada solicitud de cambio o cobertura notifica por correo a ambos empleados. El cambio solo se aplica si AMBAS partes aceptan. Si alguna rechaza, se notifica al encargado con el motivo.',
            'grupo'                   => 'notificaciones',
            'activo'                  => false,
            'valor'                   => null,
            'norma_referencia'        => 'Circular 041 de 2024 - Ministerio de Trabajo de Colombia',
            'norma_url'               => 'https://www.mintrabajo.gov.co/normatividad/circulares/2024',
            'aprobado_por_normativa'  => false,
            'modificado_por'          => null,
            'created_at'              => $now,
            'updated_at'              => $now,
        ]);
        DB::table('humtal_ct_parametros')->insert([
            'clave'                   => 'notificar_cambio_encargado',
            'nombre'                  => 'Notificar al encargado en cada cambio',
            'descripcion'             => 'Envía una copia por correo al encargado del cuadro de turnos cada vez que se registra un cambio o cobertura.',
            'grupo'                   => 'notificaciones',
            'activo'                  => false,
            'valor'                   => null,
            'norma_referencia'        => null,
            'norma_url'               => null,
            'aprobado_por_normativa'  => true,
            'modificado_por'          => null,
            'created_at'              => $now,
            'updated_at'              => $now,
        ]);
        DB::table('humtal_ct_parametros')->insert([
            'clave'                   => 'plazo_respuesta_horas',
            'nombre'                  => 'Plazo para responder solicitud (horas)',
            'descripcion'             => 'Horas que tiene cada empleado para aceptar o rechazar una solicitud antes de que expire.',
            'grupo'                   => 'notificaciones',
            'activo'                  => true,
            'valor'                   => '48',
            'norma_referencia'        => null,
            'norma_url'               => null,
            'aprobado_por_normativa'  => true,
            'modificado_por'          => null,
            'created_at'              => $now,
            'updated_at'              => $now,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('humtal_ct_cambio_solicitud');
        Schema::dropIfExists('humtal_ct_parametros');
    }
};
