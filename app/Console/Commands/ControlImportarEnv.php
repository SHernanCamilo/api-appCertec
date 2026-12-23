<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Control\Importacion\FuentesConfiguracion;
use App\Services\Control\Importacion\ImportacionException;
use App\Services\Control\Importacion\ImportadorConfiguracion;
use App\Services\Control\SecretVaultException;
use Illuminate\Console\Command;
use Throwable;

/**
 * Copia la configuración actual del entorno (.env/config) a la base central de control,
 * cifrando los secretos. No elimina nada del .env. Nunca imprime valores de configuración.
 */
class ControlImportarEnv extends Command
{
    protected $signature = 'control:importar-env
        {--aplicar : Escribe en la base de control (sin esta opción es solo simulación)}
        {--sobrescribir : Sobrescribe los valores que ya existen en control y difieren}
        {--forzar-produccion : Permite --aplicar en entorno production}';

    protected $description = 'Importa la configuración del entorno a la base de control (simulación por defecto)';

    public function handle(FuentesConfiguracion $fuentes, ImportadorConfiguracion $importador): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $sobrescribir = (bool) $this->option('sobrescribir');

        if ($aplicar && app()->environment('production') && !$this->option('forzar-produccion')) {
            $this->error('Entorno production: --aplicar requiere --forzar-produccion. No se escribió nada.');

            return self::FAILURE;
        }

        $this->info($aplicar
            ? 'MODO APLICAR: se escribirá en la base de control.'
            : 'SIMULACIÓN: no se escribe nada en la base de control (use --aplicar para escribir).');

        try {
            $origen = $fuentes->construir();
            $resultado = $importador->importar(
                $origen['items'],
                $fuentes->empresasOrigen(),
                $aplicar,
                $sobrescribir,
                $origen['omitidos']
            );
        } catch (ImportacionException | SecretVaultException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            // El mensaje de la excepción puede traer valores (p. ej. SQL con parámetros): solo se muestra la clase
            $this->error('Error inesperado (' . $e::class . '). No se imprime el detalle para no exponer valores.');

            return self::FAILURE;
        }

        $this->mostrar($resultado, $sobrescribir);

        return self::SUCCESS;
    }

    /** @param array<string, mixed> $r */
    private function mostrar(array $r, bool $sobrescribir): void
    {
        $filas = [];
        foreach ($r['items'] as $item) {
            foreach ($item['campos'] as $campo) {
                $nota = [];
                if ($campo['secreto']) {
                    $nota[] = "secreto ({$campo['longitud']} caracteres)";
                }
                if ($campo['estado'] === ImportadorConfiguracion::ESTADO_DIFERENTE && !$sobrescribir) {
                    $nota[] = 'no se sobrescribe';
                }
                $filas[] = [
                    $item['nombre'] . '.' . $campo['campo'],
                    $item['destino'],
                    $campo['estado'],
                    implode('; ', $nota),
                ];
            }
        }
        $this->table(['Ítem', 'Destino', 'Estado', 'Nota'], $filas);

        foreach ($r['empresas'] as $e) {
            $this->line("Empresa {$e['id']} ({$e['nombre']}): {$e['estado']}");
        }
        if ($r['omitidos'] !== []) {
            $this->line('Omitidos por datos insuficientes: ' . implode(', ', $r['omitidos']));
        }

        $s = $r['resumen'];
        $this->line("Resumen: nuevos {$s['nuevos']} / iguales {$s['iguales']} / diferentes {$s['diferentes']} / omitidos {$s['omitidos']}");

        if ($r['aplicado']) {
            $v = $r['verificacion'];
            $this->info("Verificación: {$v['coinciden']}/{$v['total']} coinciden");
        } else {
            $this->warn('Simulación terminada: no se escribió nada.');
        }
    }
}