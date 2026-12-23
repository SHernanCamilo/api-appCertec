<?php

namespace App\Console\Commands;

use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionFracttalService;
use Illuminate\Console\Command;
use Throwable;

class VerificarSeguimientosFracttal extends Command
{
    protected $signature = 'glpi:verificar-seguimientos';

    protected $description = 'Lee tickets nuevos del plugin GLPI y los deja en estado 0 si el activo y el técnico existen en Fracttal';

    public function handle(IntegracionFracttalService $servicio): int
    {
        try {
            $resultado = FracttalLock::run(fn () => $servicio->verificarSeguimientos());
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Leídos %d, guardados %d, avisos %d, omitidos %d.',
            $resultado['leidos'],
            $resultado['guardados'],
            $resultado['avisos'],
            $resultado['omitidos']
        ));
        if ($resultado['detenido']) {
            $this->error($resultado['detenido']);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
