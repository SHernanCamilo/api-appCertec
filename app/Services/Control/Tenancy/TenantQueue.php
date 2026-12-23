<?php

declare(strict_types=1);

namespace App\Services\Control\Tenancy;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * Lleva la empresa activa a las colas: el job guarda `empresa_id` al despacharse y, al ejecutarse,
 * corre en la base de esa empresa. Con la cola `sync` (el job corre dentro de la misma petición)
 * se vuelve a la empresa que ya estaba activa en lugar de a la base principal.
 */
final class TenantQueue
{
    /** @var list<int|null> empresa activa antes de cada job en curso */
    private static array $previas = [];

    public static function registrar(): void
    {
        Queue::createPayloadUsing(static function (): array {
            if (! config('control.multiempresa')) {
                return [];
            }
            $id = app(TenantManager::class)->actual();

            return $id === null ? [] : ['empresa_id' => $id];
        });

        Event::listen(JobProcessing::class, static function (JobProcessing $e): void {
            $tenants = app(TenantManager::class);
            self::$previas[] = $tenants->actual();
            $id = $e->job->payload()['empresa_id'] ?? null;
            if ($id === null || ! $tenants->habilitado()) {
                return;
            }
            try {
                $tenants->activar((int) $id);
            } catch (Throwable $ex) {
                // Si la empresa ya no está disponible, el job no debe escribir en otra base
                Log::error('Job sin empresa disponible: se marca como fallido', ['empresa_id' => $id, 'job' => $e->job->resolveName()]);
                $e->job->fail($ex);
            }
        });

        $terminar = static function (): void {
            $tenants = app(TenantManager::class);
            $previa = array_pop(self::$previas);
            try {
                $previa === null ? $tenants->restaurar() : $tenants->activar($previa);
            } catch (Throwable) {
                $tenants->restaurar();
            }
        };
        // Cada job termina con exactamente uno de estos dos eventos (JobFailed puede sumarse
        // al de excepción, por eso no se escucha: sacaría dos veces de la pila)
        Event::listen(JobProcessed::class, $terminar);
        Event::listen(JobExceptionOccurred::class, $terminar);
    }
}
