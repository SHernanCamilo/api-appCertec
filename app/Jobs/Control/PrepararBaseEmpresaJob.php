<?php

declare(strict_types=1);

namespace App\Jobs\Control;

use App\Services\Control\EmpresaConfigService;
use App\Services\Control\Tenancy\EstructuraEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Prepara la base de datos de una empresa: crea las tablas que faltan y las vistas centrales.
 * Lo lanza un super administrador desde el Administrador (Empresas › Base de datos).
 * No borra ni reemplaza nada: los comandos que ejecuta solo crean lo que falta.
 */
class PrepararBaseEmpresaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;
    public int $tries = 1;

    public function __construct(public readonly int $empresaId, public readonly int $actorId)
    {
    }

    public function handle(EmpresaConfigService $config): void
    {
        $estructura = app(EstructuraEmpresa::class);
        $estructura->registrar($this->empresaId, ['estado' => 'ejecutando', 'inicio_at' => now()->toIso8601String(), 'salida' => '']);

        $salida = '';
        $ok = true;
        $pasos = [
            'tenants:crear-estructura' => [],
            // Los super administradores de la plataforma quedan con acceso a la empresa y rol de Super Administrador
            'tenants:preparar' => ['--dar-acceso-superadmins' => true],
        ];
        foreach ($pasos as $comando => $extra) {
            $buffer = new BufferedOutput();
            try {
                $codigo = Artisan::call($comando, ['empresa' => $this->empresaId, '--aplicar' => true, '--confirmado' => true] + $extra, $buffer);
            } catch (Throwable $e) {
                Log::error('Preparar base de empresa: fallo el comando', ['comando' => $comando, 'empresa' => $this->empresaId, 'error' => $e->getMessage()]);
                $codigo = 1;
                $buffer->writeln('Error inesperado: ' . $e::class);
            }
            $salida .= "» {$comando}\n" . $this->limpiar($buffer->fetch()) . "\n";
            $estructura->registrar($this->empresaId, ['salida' => $this->recortar($salida)]);
            if ($codigo !== 0) {
                $ok = false;
                break;
            }
        }

        $estructura->registrar($this->empresaId, [
            'estado' => $ok ? 'ok' : 'error',
            'fin_at' => now()->toIso8601String(),
            'salida' => $this->recortar($salida),
        ]);
        $config->auditar('preparar_base', 'empresa', $this->empresaId, $this->empresaId, ['resultado' => $ok ? 'ok' : 'error', 'por' => $this->actorId]);
    }

    public function failed(Throwable $e): void
    {
        app(EstructuraEmpresa::class)->registrar($this->empresaId, [
            'estado' => 'error',
            'fin_at' => now()->toIso8601String(),
            'salida' => 'El trabajo se detuvo antes de terminar (' . $e::class . '). Revise el registro del servidor.',
        ]);
    }

    /** Quita los códigos de color de la consola. */
    private function limpiar(string $texto): string
    {
        return (string) preg_replace('/\e\[[\d;]*m/', '', $texto);
    }

    private function recortar(string $texto): string
    {
        return mb_strlen($texto) > 20000 ? mb_substr($texto, -20000) : $texto;
    }
}
