<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use App\Services\GLPI\GLPIService;
use App\Services\GLPI\GLPIComputerService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Una instancia por petición: los permisos memorizados no se comparten entre peticiones (Octane, colas)
        $this->app->scoped(\App\Services\Control\Permisos\AutorizadorPlataforma::class);
        // Empresa activa de la petición: una instancia por petición
        $this->app->scoped(\App\Services\Control\Tenancy\TenantManager::class);
        $this->app->scoped(\App\Services\Control\ConfiguracionDesdeControl::class);

        // Registrar servicios de GLPI
        $this->app->singleton(GLPIService::class, function ($app) {
            return new GLPIService();
        });

        $this->app->singleton(GLPIComputerService::class, function ($app) {
            return new GLPIComputerService($app->make(GLPIService::class));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Multiempresa: los jobs corren en la base de la empresa con la que se despacharon
        \App\Services\Control\Tenancy\TenantQueue::registrar();

        // Configuración guardada en la base de control (Microsoft, correo, Fabric). No en pruebas
        // ni al importar desde el .env: el importador necesita leer los valores originales del .env.
        $argv = $_SERVER['argv'] ?? [];
        if (! $this->app->runningUnitTests() && ! in_array('control:importar-env', is_array($argv) ? $argv : [], true)) {
            $this->app->make(\App\Services\Control\ConfiguracionDesdeControl::class)->aplicarGlobal();
        }

        // Bitacora del Cuadro de Turnos (humtal_ct_auditoria)
        \App\Models\TalentoHumano\CuadroTurnos\CtAsignacion::observe(\App\Observers\TalentoHumano\CuadroTurnosAuditObserver::class);
        \App\Models\TalentoHumano\CuadroTurnos\CtCuadro::observe(\App\Observers\TalentoHumano\CuadroTurnosAuditObserver::class);
    }
}
