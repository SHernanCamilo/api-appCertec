<?php

namespace App\Console\Commands;

use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionFracttalService;
use Illuminate\Console\Command;
use Throwable;

class IntegracionFracttal extends Command
{
    protected $signature = 'proceso:integracion-fracttal';

    protected $description = 'Abre sesión en GLPI, importa tickets, los envía a Fracttal y devuelve el estado al ticket';

    public function handle(IntegracionFracttalService $servicio): int
    {
        try {
            $resultado = FracttalLock::run(fn () => $servicio->ejecutar());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line($resultado['message']);

        return $resultado['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
