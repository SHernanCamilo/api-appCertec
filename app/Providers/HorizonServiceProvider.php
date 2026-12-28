<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();

        // El panel de Horizon solo lo abre quien pase la regla viewHorizon, en cualquier entorno.
        // Por defecto Horizon deja pasar a todos cuando APP_ENV=local, y producción corre con ese valor.
        Horizon::auth(function ($request) {
            return Gate::check('viewHorizon', [$request->user()]);
        });

        // Horizon enviará notificaciones cuando un job falle
        // Horizon::routeSmsNotificationsTo('...');
        // Horizon::routeMailNotificationsTo('admin@medilaser.com.co');
    }

    /**
     * Register the Horizon gate.
     *
     * This gate determines who can access Horizon in non-local environments.
     */
    protected function gate(): void
    {
        // Correos con acceso, separados por coma en HORIZON_CORREOS. Vacío: nadie entra.
        Gate::define('viewHorizon', function ($user = null) {
            $correos = (array) config('control.seguridad.horizon_correos', []);

            return $user !== null && in_array(mb_strtolower((string) $user->email), $correos, true);
        });
    }
}
