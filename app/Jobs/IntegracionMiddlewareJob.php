<?php

namespace App\Jobs;

use App\Models\ScheduledTask;
use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionMiddlewareService;
use RuntimeException;

class IntegracionMiddlewareJob extends BaseScheduledJob
{
    public $tries = 1;

    public $timeout = 300;

    protected function execute(ScheduledTask $task)
    {
        try {
            $resultado = FracttalLock::run(
                fn () => app(IntegracionMiddlewareService::class)->ejecutar()
            );
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'ya está en ejecución')) {
                return 'Omitida: ya hay una integración en ejecución.';
            }

            throw $e;
        }

        if (empty($resultado['ok'])) {
            throw new RuntimeException($resultado['message'] ?? 'La integración del plugin nuevo falló.');
        }

        return $resultado['message'];
    }
}
