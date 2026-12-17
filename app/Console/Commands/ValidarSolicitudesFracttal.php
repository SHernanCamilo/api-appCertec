<?php

namespace App\Console\Commands;

use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionFracttalService;
use Illuminate\Console\Command;
use Throwable;

class ValidarSolicitudesFracttal extends Command
{
    protected $signature = 'fracttal:validar-solicitudes';

    protected $description = 'Consulta el estado en Fracttal y cierra el ticket de GLPI cuando la solicitud pasa a OT en proceso';

    public function handle(IntegracionFracttalService $servicio): int
    {
        try {
            $resultado = FracttalLock::run(fn () => $servicio->validarSolicitudes());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Revisadas %d, sin cambio %d, cerradas %d, canceladas %d, registradas %d.',
            $resultado['revisados'],
            $resultado['sin_cambio'],
            $resultado['cerrados'],
            $resultado['cancelados'],
            $resultado['registrados']
        ));

        return self::SUCCESS;
    }
}
