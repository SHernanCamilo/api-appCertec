<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Services\Control\Importacion\FuentesConfiguracion;
use Tests\TestCase;

class FuentesConfiguracionTest extends TestCase
{
    private function fuentes(array $env = []): FuentesConfiguracion
    {
        return new FuentesConfiguracion(static fn (string $k): mixed => $env[$k] ?? null);
    }

    /** @return array<string, array<string, mixed>> */
    private function porNombre(array $r): array
    {
        $salida = [];
        foreach ($r['items'] as $item) {
            $salida[$item['nombre']] = $item;
        }

        return $salida;
    }

    private function limpiarConfig(): void
    {
        config([
            'database.default' => 'x',
            'database.connections.x' => [],
            'services.microsoft' => [],
            'services.microsoft_graph' => [],
            'mail.mailers.smtp' => [],
            'mail.from' => [],
            'fabric' => [],
        ]);
    }

    public function test_jersalud_usa_el_client_por_defecto_si_no_tiene_propio(): void
    {
        $this->limpiarConfig();
        config(['services.microsoft' => [
            'client_id' => 'cid-def', 'client_secret' => 'sec-def',
            'jersalud_tenant_id' => 'tenant-j', 'jersalud_client_id' => '', 'jersalud_client_secret' => null,
        ]]);

        $item = $this->porNombre($this->fuentes()->construir())['empresa2.azure.tenant_sync'];

        $this->assertSame(2, $item['empresa_id']);
        $this->assertSame('tenant-j', $item['datos']['tenant_id']);
        $this->assertSame('cid-def', $item['datos']['client_id']);
        $this->assertSame('sec-def', $item['datos']['client_secret']);
        $this->assertSame(['client_secret'], $item['secretos']);
    }

    public function test_jersalud_usa_su_propio_client_si_existe(): void
    {
        $this->limpiarConfig();
        config(['services.microsoft' => [
            'client_id' => 'cid-def', 'client_secret' => 'sec-def',
            'jersalud_tenant_id' => 'tenant-j', 'jersalud_client_id' => 'cid-j', 'jersalud_client_secret' => 'sec-j',
        ]]);

        $item = $this->porNombre($this->fuentes()->construir())['empresa2.azure.tenant_sync'];

        $this->assertSame('cid-j', $item['datos']['client_id']);
        $this->assertSame('sec-j', $item['datos']['client_secret']);
    }

    public function test_omite_items_sin_datos_minimos(): void
    {
        $this->limpiarConfig();
        config(['services.microsoft' => ['client_id' => 'cid', 'client_secret' => 's']]);

        $r = $this->fuentes()->construir();
        $nombres = array_keys($this->porNombre($r));

        $this->assertContains('empresa1.azure.login', $nombres);
        $this->assertNotContains('empresa2.azure.tenant_sync', $nombres); // sin jersalud_tenant_id
        $this->assertNotContains('empresa1.azure.tenant_sync', $nombres); // sin medilaser_tenant_id
        $this->assertNotContains('empresa1.conexion', $nombres);
        $this->assertNotContains('global.smtp', $nombres);
        $this->assertContains('empresa1.conexion', $r['omitidos']);
        $this->assertContains('empresa2.azure.tenant_sync', $r['omitidos']);
    }

    public function test_conexion_login_extra_y_grupos_con_valores_convertidos(): void
    {
        $this->limpiarConfig();
        config([
            'database.connections.x' => [
                'driver' => 'mysql', 'host' => 'h', 'port' => 3306, 'database' => 'bd',
                'username' => 'u', 'password' => 'p', 'charset' => 'utf8mb4', 'collation' => '',
            ],
            'services.microsoft' => [
                'client_id' => 'c', 'client_secret' => 's', 'redirect' => 'http://r', 'tenant' => 'common',
                'mobile_redirect' => 'app://auth',
            ],
            'fabric' => ['url' => 'http://f', 'token_admin' => 't', 'api_key' => '', 'timeout' => 185],
        ]);
        $env = ['USE_MICROSOFT_GRAPH' => false, 'MICROSOFT_PASSWORD' => 'pw'];

        $items = $this->porNombre($this->fuentes($env)->construir());

        $con = $items['empresa1.conexion'];
        $this->assertSame('3306', $con['datos']['puerto']);
        $this->assertArrayNotHasKey('collation', $con['datos']); // vacío se omite
        $this->assertSame(['password'], $con['secretos']);

        $login = $items['empresa1.azure.login'];
        $this->assertSame('http://r', $login['datos']['redirect_uri']);
        $this->assertSame(['mobile_redirect' => 'app://auth'], $login['datos']['extra']);

        $this->assertSame('false', $items['global.microsoft_buzon']['datos']['usar_graph']);
        $this->assertSame(['password'], $items['global.microsoft_buzon']['secretos']);

        $fabric = $items['global.fabric'];
        $this->assertSame('185', $fabric['datos']['timeout']);
        $this->assertArrayNotHasKey('api_key', $fabric['datos']);
        $this->assertSame(['token_admin'], $fabric['secretos']);
        $this->assertNull($fabric['empresa_id']);
    }
}