<?php

namespace App\Console\Commands;

use App\Services\Fracttal\FracttalLock;
use App\Services\Fracttal\IntegracionMiddlewareService;
use Illuminate\Console\Command;
use Throwable;

class IntegracionMiddleware extends Command
{
    protected $signature = 'proceso:integracion-middleware
        {--ticket= : tickets_id de GLPI. Sin este valor toma los cambios recientes del plugin nuevo}
        {--simular : Lee el plugin y arma Fracttal o Qsystem, sin crear la solicitud ni escribir en el ticket}';

    protected $description = 'Prueba el plugin nuevo de GLPI y envía el ticket a Fracttal o a Qsystem';

    public function handle(IntegracionMiddlewareService $servicio): int
    {
        $ticket = $this->option('ticket');
        $tickets = ($ticket !== null && $ticket !== '') ? [(int) $ticket] : [];

        try {
            $resultado = FracttalLock::run(fn () => $servicio->ejecutar($tickets, (bool) $this->option('simular')));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info($resultado['message']);
        $this->line('GLPI: ' . $resultado['glpi']);
        foreach ($resultado['resultados'] as $fila) {
            $codigo = $fila['integration_code'] ?? '-';
            $this->line(sprintf('#%d [%s] %s — %s', $fila['ticket'], $codigo, $fila['accion'], $fila['detalle']));
            if (!empty($fila['envio'])) {
                $this->line(json_encode($fila['envio'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }
        }

        return self::SUCCESS;
    }
}
