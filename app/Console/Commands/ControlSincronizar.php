<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Control\Importacion\ImportacionException;
use App\Services\Control\Importacion\SincronizadorIdentidad;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copia la identidad (usuarios, membresías, contexto, dominios) a la base de control.
 * Simulación por defecto. No borra nada. No imprime datos personales ni hashes.
*/
class ControlSincronizar extends Command
{
    protected $signature = 'control:sincronizar
        {--aplicar : Escribe en la base de control (sin esta opción es solo simulación)}
        {--forzar-produccion : Permite --aplicar en entorno production}';

    protected $description = 'Sincroniza usuarios, accesos por empresa y dominios a la base de control (simulación por defecto)';

    public function handle(SincronizadorIdentidad $sync): int
    {
        $aplicar = (bool) $this->option('aplicar');

        if ($aplicar && app()->environment('production') && ! $this->option('forzar-produccion')) {
            $this->error('Entorno production: --aplicar requiere --forzar-produccion. No se escribió nada.');

            return self::FAILURE;
        }

        $this->info($aplicar
            ? 'MODO APLICAR: se escribirá en la base de control.'
            : 'SIMULACIÓN: no se escribe nada (use --aplicar para escribir).');

        try {
            $r = $sync->ejecutar($aplicar);
        } catch (ImportacionException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('Error inesperado (' . $e::class . '). No se imprime el detalle para no exponer datos.');

            return self::FAILURE;
        }

        $filas = [];
        foreach ($r['resumen'] as $entidad => $v) {
            $filas[] = [$entidad, $v['nuevos'], $v['actualizados'], $v['iguales'], $v['superadmin_nuevos'] ?? ''];
        }
        $this->table(['Entidad', 'Nuevos', 'Actualizados', 'Iguales', 'Super admin nuevos'], $filas);
        foreach ($r['advertencias'] as $a) {
            $this->warn($a);
        }

        if ($aplicar) {
            $v = $sync->verificar();
            $okU = $v['usuarios_origen'] === $v['usuarios_control'];
            
            $okM = $v['membresias_origen'] === $v['membresias_control'];
            $this->line("Usuarios: origen {$v['usuarios_origen']} / control {$v['usuarios_control']} " . ($okU ? 'OK' : 'DIFERENTE'));
            $this->line("Membresías: origen {$v['membresias_origen']} / control {$v['membresias_control']} " . ($okM ? 'OK' : 'DIFERENTE'));

            return $okU && $okM ? self::SUCCESS : self::FAILURE;
        }

        $this->warn('Simulación terminada: no se escribió nada.');

        return self::SUCCESS;
    }
}