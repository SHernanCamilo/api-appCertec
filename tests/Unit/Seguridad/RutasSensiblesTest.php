<?php

declare(strict_types=1);

namespace Tests\Unit\Seguridad;

use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureMfaPlataforma;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * Pruebas de seguridad que no necesitan base de datos: revisan que las rutas sensibles
 * conserven sus middleware. Si alguien mueve una ruta fuera de su grupo, estas pruebas fallan.
 */
class RutasSensiblesTest extends TestCase
{
    /** @return list<string> */
    private function middlewareDe(string $metodo, string $uri): array
    {
        foreach (app('router')->getRoutes() as $ruta) {
            /** @var Route $ruta */
            if ($ruta->uri() === $uri && in_array($metodo, $ruta->methods(), true)) {
                return array_map('strval', $ruta->gatherMiddleware());
            }
        }
        $this->fail("No existe la ruta {$metodo} {$uri}");
    }

    private function exige(array $middleware, string $alias, string $clase): bool
    {
        foreach ($middleware as $m) {
            if ($m === $alias || str_starts_with($m, $clase)) {
                return true;
            }
        }

        return false;
    }

    /** @dataProvider rutasSoloAdministrador */
    public function test_ruta_exige_administrador(string $metodo, string $uri): void
    {
        $mw = $this->middlewareDe($metodo, $uri);
        $this->assertTrue($this->exige($mw, 'check.admin', EnsureAdminRole::class), "{$metodo} {$uri} debe exigir administrador");
    }

    /** @return array<string, array{string, string}> */
    public static function rutasSoloAdministrador(): array
    {
        return [
            'dominios: listar' => ['GET', 'api/allowed-domains'],
            'dominios: crear' => ['POST', 'api/allowed-domains'],
            'dominios: editar' => ['PUT', 'api/allowed-domains/{allowed_domain}'],
            'dominios: borrar' => ['DELETE', 'api/allowed-domains/{allowed_domain}'],
            'dominios: activar' => ['PATCH', 'api/allowed-domains/{id}/toggle-status'],
            'empresas: crear' => ['POST', 'api/empresas'],
            'empresas: editar' => ['PUT', 'api/empresas/{empresa}'],
            'empresas: borrar' => ['DELETE', 'api/empresas/{empresa}'],
            'empresas: estado' => ['PATCH', 'api/empresas/{id}/toggle-estado'],
            'microsoft: configuracion' => ['GET', 'api/auth/microsoft/check-config'],
            'microsoft: consentimiento' => ['GET', 'api/auth/microsoft/admin-consent-url'],
            'microsoft: conexion' => ['GET', 'api/auth/microsoft/test-connection'],
        ];
    }

    public function test_todas_las_rutas_del_panel_exigen_mfa_salvo_las_del_propio_mfa(): void
    {
        $sinMfa = [];
        foreach (app('router')->getRoutes() as $ruta) {
            /** @var Route $ruta */
            if (! str_starts_with($ruta->uri(), 'api/control/')) {
                continue;
            }
            if (str_starts_with($ruta->uri(), 'api/control/mfa/') || $ruta->uri() === 'api/control/yo') {
                continue;
            }
            $mw = array_map('strval', $ruta->gatherMiddleware());
            if (! $this->exige($mw, 'mfa.plataforma', EnsureMfaPlataforma::class)) {
                $sinMfa[] = implode('|', $ruta->methods()) . ' ' . $ruta->uri();
            }
        }
        $this->assertSame([], $sinMfa, 'Rutas del panel sin verificacion en dos pasos');
    }

    public function test_rutas_del_panel_exigen_autenticacion(): void
    {
        foreach (app('router')->getRoutes() as $ruta) {
            /** @var Route $ruta */
            if (! str_starts_with($ruta->uri(), 'api/control/')) {
                continue;
            }
            $mw = implode(',', array_map('strval', $ruta->gatherMiddleware()));
            $this->assertMatchesRegularExpression('/auth:api|Authenticate/', $mw, $ruta->uri() . ' debe exigir autenticacion');
        }
    }

    public function test_el_inicio_de_sesion_tiene_limite_de_intentos(): void
    {
        $this->assertContains('throttle:login', $this->middlewareDe('POST', 'api/auth/login'));
        $this->assertContains('throttle:microsoft-token', $this->middlewareDe('POST', 'api/auth/microsoft/token'));
    }

    public function test_preparar_la_base_de_una_empresa_es_solo_de_super_administradores(): void
    {
        foreach ([['GET', 'api/control/empresas/{id}/estructura'], ['POST', 'api/control/empresas/{id}/estructura/preparar']] as [$metodo, $uri]) {
            $mw = $this->middlewareDe($metodo, $uri);
            $this->assertTrue($this->exige($mw, 'superadmin.plataforma', \App\Http\Middleware\EnsureSuperAdminPlataforma::class), "{$metodo} {$uri} debe exigir super administrador");
            $this->assertTrue($this->exige($mw, 'mfa.plataforma', EnsureMfaPlataforma::class), "{$metodo} {$uri} debe exigir MFA");
        }
    }

    public function test_los_dominios_solo_se_escriben_desde_el_administrador(): void
    {
        $escrituras = [];
        foreach (app('router')->getRoutes() as $ruta) {
            /** @var Route $ruta */
            $accion = (string) $ruta->getActionName();
            $metodos = array_diff($ruta->methods(), ['GET', 'HEAD']);
            if ($metodos === [] || ! str_contains($ruta->uri(), 'dominios') && ! str_contains($ruta->uri(), 'allowed-domains')) {
                continue;
            }
            if (str_starts_with($ruta->uri(), 'api/control/')) {
                $mw = array_map('strval', $ruta->gatherMiddleware());
                $this->assertTrue($this->exige($mw, 'mfa.plataforma', EnsureMfaPlataforma::class), $ruta->uri() . ' debe exigir MFA');
                continue;
            }
            // Fuera del Administrador solo queda la API anterior, que responde 410 y exige administrador
            if (! str_contains($accion, 'AllowedDomainController')) {
                $escrituras[] = implode('|', $metodos) . ' ' . $ruta->uri();
            }
        }
        $this->assertSame([], $escrituras);
        $this->assertSame(410, app(\App\Http\Controllers\AllowedDomainController::class)->store(\Illuminate\Http\Request::create('/'))->getStatusCode());
    }

    public function test_horizon_no_se_abre_por_estar_en_entorno_local(): void
    {
        $this->app['env'] = 'local';
        $this->assertFalse(\Laravel\Horizon\Horizon::check(\Illuminate\Http\Request::create('/horizon')));
    }

    public function test_horizon_solo_para_correos_configurados(): void
    {
        config(['control.seguridad.horizon_correos' => ['admin@ejemplo.com']]);
        $permitido = new \App\Models\User(['email' => 'Admin@Ejemplo.com']);
        $otro = new \App\Models\User(['email' => 'otro@ejemplo.com']);

        $this->assertTrue(\Illuminate\Support\Facades\Gate::forUser($permitido)->check('viewHorizon'));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::forUser($otro)->check('viewHorizon'));
        $this->assertFalse(\Illuminate\Support\Facades\Gate::check('viewHorizon', [null]));
    }

    public function test_personificar_no_esta_abierto_a_cualquier_usuario(): void
    {
        $codigo = (string) file_get_contents(base_path('app/Http/Controllers/PersonificarController.php'));
        $this->assertStringNotContainsString('Permitiendo acceso temporal', $codigo);
        $this->assertStringContainsString("'org-personificar'", $codigo);
    }
}
