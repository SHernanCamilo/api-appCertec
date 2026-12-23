<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Http\Middleware\EnsureSuperAdminPlataforma;
use App\Models\Control\ControlAuditoria;
use App\Models\Control\Empresa;
use App\Models\Control\Usuario;
use App\Models\Control\UsuarioEmpresa;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\PanelControlService;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tests\TestCase;

class PanelControlServiceTest extends TestCase
{
    use ConBaseControl;

    private PanelControlService $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        $this->panel = new PanelControlService(new EmpresaConfigService());
        foreach ([[1, 'Alfa', 'AL'], [2, 'Beta', 'BE'], [3, 'Gamma', 'GA']] as [$id, $n, $p]) {
            Empresa::query()->create(['id' => $id, 'nombre' => $n, 'prefijo' => $p, 'estado' => true]);
        }
        $this->usuario(10, 'ana@x.co', true);
        $this->usuario(11, 'luis@x.co', false);
    }

    private function usuario(int $id, string $email, bool $super): Usuario
    {
        return Usuario::query()->create([
            'id' => $id, 'nombre' => "U$id", 'email' => $email, 'password' => 'hash', 'estado' => true, 'es_superadmin' => $super,
        ]);
    }

    public function test_un_usuario_puede_pertenecer_a_varias_empresas_sin_duplicarse(): void
    {
        $this->panel->otorgarAcceso(11, 1, true, true, 10);
        $r = $this->panel->otorgarAcceso(11, 2, true, false, 10);

        $this->assertCount(2, $r['empresas']);
        $this->assertSame(1, Usuario::query()->where('email', 'luis@x.co')->count());
        $this->assertSame(1, $this->panel->resumen()['usuarios_multiempresa']);
    }

    public function test_siempre_hay_una_sola_empresa_predeterminada(): void
    {
        $this->panel->otorgarAcceso(11, 1, true, true, 10);
        $this->panel->otorgarAcceso(11, 2, true, true, 10);
        $this->assertSame(1, UsuarioEmpresa::query()->where('usuario_id', 11)->where('predeterminada', true)->count());

        $r = $this->panel->revocarAcceso(11, 2); // se revoca la predeterminada
        $this->assertCount(1, $r['empresas']);
        $this->assertTrue($r['empresas'][0]['predeterminada']);
    }

    public function test_no_se_otorga_acceso_a_empresa_inexistente(): void
    {
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->panel->otorgarAcceso(11, 99, true, false, 10);
    }

    public function test_no_se_puede_quitar_el_ultimo_superadmin_ni_a_si_mismo(): void
    {
        try {
            $this->panel->definirSuperadmin(10, false, 10);
            $this->fail('Debió rechazar quitarse a sí mismo');
        } catch (InvalidArgumentException) {
            $this->assertTrue(Usuario::query()->find(10)->es_superadmin);
        }
        $this->usuario(12, 'otro@x.co', true);
        $this->panel->definirSuperadmin(12, false, 10); // hay otro (10) activo: permitido
        $this->assertFalse(Usuario::query()->find(12)->es_superadmin);
        $this->expectException(InvalidArgumentException::class);
        $this->panel->definirSuperadmin(10, false, 99); // 10 es el único que queda
    }

    public function test_el_detalle_nunca_devuelve_secretos_y_la_auditoria_tampoco(): void
    {
        $svc = new EmpresaConfigService();
        $svc->guardarConexion(1, ['host' => 'localhost', 'puerto' => 3306, 'base_datos' => 'bd1', 'usuario' => 'u', 'password' => 'CLAVE-SECRETA-123']);
        $svc->guardarAzureApp(1, 'login', ['tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 'SECRETO-AZURE-456']);
        $svc->guardarConfiguracion(1, 'smtp', 'password', 'SMTP-789', true);

        $json = json_encode([$this->panel->detalle(1), $this->panel->empresas(), $this->panel->configuraciones(1)]);
        $auditoria = json_encode(ControlAuditoria::query()->get()->toArray());

        foreach (['CLAVE-SECRETA-123', 'SECRETO-AZURE-456', 'SMTP-789'] as $secreto) {
            $this->assertStringNotContainsString($secreto, $json);
            $this->assertStringNotContainsString($secreto, $auditoria);
        }
        $d = $this->panel->detalle(1);
        $this->assertTrue($d['conexion']['tiene_password']);
        $this->assertTrue($d['azure_apps'][0]['tiene_secreto']);
    }

    public function test_probar_conexion_fallida_no_expone_el_mensaje_del_driver(): void
    {
        (new EmpresaConfigService())->guardarConexion(2, [
            'host' => '203.0.113.1', 'puerto' => 1, 'base_datos' => 'noexiste', 'usuario' => 'usuario_secreto', 'password' => 'x',
        ]);
        $r = $this->panel->probarConexion(2);

        $this->assertFalse($r['ok']);
        $this->assertStringNotContainsString('usuario_secreto', json_encode($r));
        $this->assertStringNotContainsString('203.0.113.1', json_encode($r));
        $this->assertNull(config('database.connections.__probe_2'), 'no deja credenciales en la configuración');
    }

    public function test_busqueda_de_usuarios_filtra_y_pagina(): void
    {
        $this->panel->otorgarAcceso(11, 1, true, true, 10);
        $this->panel->otorgarAcceso(11, 2, true, false, 10);

        $this->assertSame(1, $this->panel->usuarios(['q' => 'luis'])->total());
        $this->assertSame(1, $this->panel->usuarios(['solo_multiempresa' => true])->total());
        $this->assertSame(1, $this->panel->usuarios(['solo_superadmin' => true])->total());
        $this->assertSame(0, $this->panel->usuarios(['q' => '%'])->total(), 'el comodín % se escapa');
    }

    public function test_otorgar_sin_indicar_predeterminada_conserva_la_actual(): void
    {
        $this->panel->otorgarAcceso(11, 2, true, true, 10);
        $this->panel->otorgarAcceso(11, 1, true, false, 10);
        $r = $this->panel->otorgarAcceso(11, 2, true, null, 10); // solo reconfirma el acceso

        $pred = array_values(array_filter($r['empresas'], fn (array $e): bool => $e['predeterminada']));
        $this->assertCount(1, $pred);
        $this->assertSame(2, $pred[0]['empresa_id']);
    }

    public function test_suspender_la_predeterminada_traslada_la_marca_a_otra_activa(): void
    {
        $this->panel->otorgarAcceso(11, 1, true, true, 10);
        $this->panel->otorgarAcceso(11, 2, true, false, 10);
        $r = $this->panel->otorgarAcceso(11, 1, false, null, 10);

        $activas = array_values(array_filter($r['empresas'], fn (array $e): bool => $e['activo']));
        $this->assertCount(1, $activas);
        $this->assertSame(2, $activas[0]['empresa_id']);
        $this->assertTrue($activas[0]['predeterminada']);
    }

    public function test_revocar_un_acceso_inexistente_falla_y_no_audita(): void
    {
        $antes = ControlAuditoria::query()->count();
        try {
            $this->panel->revocarAcceso(11, 3);
            $this->fail('Debió fallar');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame($antes, ControlAuditoria::query()->count());
        }
    }

    public function test_multiempresa_ignora_accesos_suspendidos(): void
    {
        $this->panel->otorgarAcceso(11, 1, true, true, 10);
        $this->panel->otorgarAcceso(11, 2, false, null, 10);

        $this->assertSame(0, $this->panel->usuarios(['solo_multiempresa' => true])->total());
        $this->assertSame(0, $this->panel->resumen()['usuarios_multiempresa']);
    }
    public function test_middleware_niega_a_quien_no_es_superadmin_y_falla_cerrado(): void
    {
        $mw = new EnsureSuperAdminPlataforma();
        $siguiente = fn () => response()->json(['ok' => true]);
        $req = Request::create('/api/control/resumen', 'GET');

        $this->actingAs((new \App\Models\User())->forceFill(['id' => 11]), 'api');
        $this->assertSame(403, $mw->handle($req, $siguiente)->getStatusCode());

        $this->actingAs((new \App\Models\User())->forceFill(['id' => 10]), 'api');
        $this->assertSame(200, $mw->handle($req, $siguiente)->getStatusCode());

        Usuario::query()->whereKey(10)->update(['estado' => false]);
        $this->assertSame(403, $mw->handle($req, $siguiente)->getStatusCode(), 'inactivo no entra');

        \Illuminate\Support\Facades\Schema::connection('control')->drop('usuario_empresas');
        \Illuminate\Support\Facades\Schema::connection('control')->drop('usuario_contexto');
        \Illuminate\Support\Facades\Schema::connection('control')->drop('usuarios');
        $this->assertSame(403, $mw->handle($req, $siguiente)->getStatusCode(), 'si el control falla, se niega');
    }
}
