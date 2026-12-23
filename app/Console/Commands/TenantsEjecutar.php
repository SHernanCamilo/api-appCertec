<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Control\EmpresaConexion;
use App\Services\Control\Tenancy\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Ejecuta un comando de Artisan una vez en la base principal y una vez en cada empresa
 * que tenga base de datos propia y activa. Sirve para tareas programadas que trabajan
 * con datos de empresa (festivos, vigencias de fichas, ...).
 *
 * Con MULTIEMPRESA apagado ejecuta el comando una sola vez, como siempre.
 * Un fallo en una empresa no detiene a las demás; el código de salida refleja si alguna falló.
 *
 *   php artisan tenants:ejecutar "festivos:sincronizar --next"
 */
class TenantsEjecutar extends Command
{
    protected $signature = 'tenants:ejecutar {comando : Comando y opciones, entre comillas}';

    protected $description = 'Ejecuta un comando en la base principal y en cada empresa con base propia activa';

    public function handle(TenantManager $tenants): int
    {
        $comando = trim((string) $this->argument('comando'));
        if ($comando === '' || str_starts_with($comando, 'tenants:')) {
            $this->error('Indique un comando válido (no se permite anidar tenants:*).');

            return self::FAILURE;
        }

        $fallos = 0;
        $this->line("Base principal: {$comando}");
        $fallos += $this->correr($comando) === 0 ? 0 : 1;

        if (! $tenants->habilitado()) {
            return $fallos === 0 ? self::SUCCESS : self::FAILURE;
        }

        $principal = (string) config('database.connections.central.database');
        $empresas = EmpresaConexion::query()->where('estado', 'activa')->orderBy('empresa_id')->get()
            ->filter(fn (EmpresaConexion $c): bool => $c->base_datos !== $principal);

        foreach ($empresas as $c) {
            $this->line("Empresa {$c->empresa_id}: {$comando}");
            try {
                $codigo = $tenants->ejecutar((int) $c->empresa_id, fn (): int => $this->correr($comando));
            } catch (Throwable $e) {
                $this->error("Empresa {$c->empresa_id}: no se pudo ejecutar (" . $e::class . ')');
                $codigo = 1;
            }
            $fallos += $codigo === 0 ? 0 : 1;
        }

        return $fallos === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function correr(string $comando): int
    {
        try {
            $codigo = Artisan::call($comando);
            $salida = trim(Artisan::output());
            if ($salida !== '') {
                $this->line($salida);
            }

            return $codigo;
        } catch (Throwable $e) {
            $this->error('Falló: ' . $e::class);

            return 1;
        }
    }
}
