<?php

namespace App\Console\Commands;

use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionFracttalService;
use Illuminate\Console\Command;
use Throwable;

class EnviarTareasFracttal extends Command
{
    protected $signature = 'fracttal:enviar-tareas';

    protected $description = 'Envía a Fracttal los tickets en estado 0 y publica el número de solicitud en GLPI';

    public function handle(IntegracionFracttalService $servicio): int
    {
        try {
            $resultado = FracttalLock::run(fn () => $servicio->enviarTareas());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Revisados %d, enviados %d, rechazados %d, avisos %d.',
            $resultado['revisados'],
            $resultado['enviados'],
            $resultado['rechazados'],
            $resultado['avisos']
        ));
        if (!$resultado['ok']) {
            $this->error($resultado['detenido'] ?: 'El envío a Fracttal falló.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
