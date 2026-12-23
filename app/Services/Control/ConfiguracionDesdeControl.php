<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConfiguracion;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Carga en config() los valores guardados en la base de control, para que el código existente
 * (que lee config('services.microsoft...'), config('mail...'), config('fabric...')) use el control
 * sin cambiar cada servicio.
 *
 *  - Al arrancar: configuración global y apps de Azure de la empresa principal (y Jersalud para tenant_sync).
 *  - Al activar una empresa: sus propios parámetros (smtp, fabric, buzón) encima de los globales.
 *
 * Un valor vacío en el control no pisa el del .env (respaldo). Si el control no responde,
 * se queda la configuración del .env y se registra un aviso.
 * Se activa con CONTROL_CONFIG_DESDE_CONTROL=true.
 */
final class ConfiguracionDesdeControl
{
    /** grupo del control => [clave del control => clave de config] */
    private const GRUPOS = [
        'smtp' => [
            'host' => 'mail.mailers.smtp.host', 'port' => 'mail.mailers.smtp.port', 'username' => 'mail.mailers.smtp.username',
            'password' => 'mail.mailers.smtp.password', 'encryption' => 'mail.mailers.smtp.encryption',
            'from_address' => 'mail.from.address', 'from_name' => 'mail.from.name',
        ],
        'fabric' => [
            'url' => 'fabric.url', 'token_admin' => 'fabric.token_admin', 'api_key' => 'fabric.api_key',
            'timeout' => 'fabric.timeout', 'catalog_timeout' => 'fabric.catalog_timeout', 'export_timeout' => 'fabric.export_timeout',
        ],
        'microsoft_buzon' => [
            'usuario' => 'services.microsoft_buzon.usuario', 'password' => 'services.microsoft_buzon.password',
            'usar_graph' => 'services.microsoft_buzon.usar_graph',
        ],
    ];

    /** Valores de config antes de aplicar una empresa, para volver a los globales. @var array<string, mixed> */
    private array $base = [];

    private bool $globalAplicado = false;

    public function habilitado(): bool
    {
        return (bool) config('control.config_desde_control', false);
    }

    /** Configuración global y apps de Azure de la empresa principal. Se llama una vez al arrancar. */
    public function aplicarGlobal(): void
    {
        if (! $this->habilitado() || $this->globalAplicado) {
            return;
        }
        $this->globalAplicado = true;
        try {
            $principal = (int) config('control.empresa_principal', 1);
            $apps = EmpresaAzureApp::query()->where('activo', true)->get()->groupBy('empresa_id');

            $login = $this->app($apps, $principal, EmpresaAzureApp::PROPOSITO_LOGIN);
            if ($login !== null) {
                $this->poner('services.microsoft.tenant', $login->tenant_id);
                $this->poner('services.microsoft.client_id', $login->client_id);
                $this->poner('services.microsoft.client_secret', $login->client_secret);
                $this->poner('services.microsoft.redirect', $login->redirect_uri);
                $this->poner('services.microsoft.mobile_redirect', $login->extra['mobile_redirect'] ?? null);
            }
            $sync = $this->app($apps, $principal, EmpresaAzureApp::PROPOSITO_TENANT_SYNC);
            $this->poner('services.microsoft.medilaser_tenant_id', $sync?->tenant_id);

            $jersalud = $this->app($apps, (int) config('control.empresa_jersalud', 2), EmpresaAzureApp::PROPOSITO_TENANT_SYNC);
            if ($jersalud !== null) {
                $this->poner('services.microsoft.jersalud_tenant_id', $jersalud->tenant_id);
                $this->poner('services.microsoft.jersalud_client_id', $jersalud->client_id);
                $this->poner('services.microsoft.jersalud_client_secret', $jersalud->client_secret);
            }

            $graph = $this->app($apps, $principal, EmpresaAzureApp::PROPOSITO_ALMACENAMIENTO);
            if ($graph !== null) {
                $this->poner('services.microsoft_graph.tenant_id', $graph->tenant_id);
                $this->poner('services.microsoft_graph.client_id', $graph->client_id);
                $this->poner('services.microsoft_graph.client_secret', $graph->client_secret);
                foreach (['drive_id', 'site_id', 'base_path'] as $k) {
                    $this->poner("services.microsoft_graph.$k", $graph->extra[$k] ?? null);
                }
            }

            $correo = $this->app($apps, $principal, EmpresaAzureApp::PROPOSITO_CORREO);
            if ($correo !== null) {
                $this->poner('services.email_azure.tenant_id', $correo->tenant_id);
                $this->poner('services.email_azure.client_id', $correo->client_id);
                $this->poner('services.email_azure.client_secret', $correo->client_secret);
            }

            $this->aplicarFilas(EmpresaConfiguracion::query()->whereNull('empresa_id')->get());
        } catch (Throwable $e) {
            Log::warning('No se pudo cargar la configuración desde el control; se usa la del .env', ['clase' => $e::class]);
        }
    }

    /** Parámetros propios de la empresa encima de los globales. Con null vuelve a los globales. */
    public function aplicarEmpresa(?int $empresaId): void
    {
        if (! $this->habilitado()) {
            return;
        }
        foreach ($this->base as $clave => $valor) {
            config([$clave => $valor]);
        }
        $this->base = [];
        if ($empresaId === null) {
            return;
        }
        try {
            $filas = EmpresaConfiguracion::query()->where('empresa_id', $empresaId)->get();
            foreach ($filas as $f) {
                $destino = self::GRUPOS[$f->grupo][$f->clave] ?? null;
                if ($destino !== null && ! array_key_exists($destino, $this->base)) {
                    $this->base[$destino] = config($destino);
                }
            }
            $this->aplicarFilas($filas);
        } catch (Throwable $e) {
            Log::warning('No se pudo cargar la configuración de la empresa desde el control', ['empresa_id' => $empresaId, 'clase' => $e::class]);
        }
    }

    /** @param iterable<EmpresaConfiguracion> $filas */
    private function aplicarFilas(iterable $filas): void
    {
        foreach ($filas as $f) {
            $destino = self::GRUPOS[$f->grupo][$f->clave] ?? null;
            if ($destino !== null) {
                $this->poner($destino, $f->valor);
            }
        }
    }

    /** @param \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, EmpresaAzureApp>> $apps */
    private function app($apps, int $empresaId, string $proposito): ?EmpresaAzureApp
    {
        return ($apps->get($empresaId) ?? collect())->firstWhere('proposito', $proposito);
    }

    /** Un valor vacío del control no reemplaza el del .env. */
    private function poner(string $clave, mixed $valor): void
    {
        if ($valor === null || $valor === '') {
            return;
        }
        config([$clave => $valor]);
    }
}
