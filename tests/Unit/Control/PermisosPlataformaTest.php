<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Http\Middleware\EnsurePermisoPlataforma;
use App\Models\Control\Empresa;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\PlataformaRol;
use App\Models\Control\Usuario;
use App\Models\User;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\Permisos\AutorizadorPlataforma;
use App\Services\Control\Permisos\CatalogoPermisos;
use App\Services\Control\PanelControlService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class PermisosPlataformaTest extends TestCase
{
    use ConBaseControl;

    private PanelControlService $panel;

    private AutorizadorPlataforma $aut;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        $this->aut = new AutorizadorPlataforma();
        $this->panel = new PanelControlService(new EmpresaConfigService(), $this->aut);
        Empresa::query()->create(['id' => 1, 'nombre' => 'Alfa', 'prefijo' => 'AL', 'estado' => true]);
        $this->usuario(10, true);   // super administrador
        $this->usuario(11, false);  // usuario común
        $this->usuario(12, false);  // gestor
    }

    private function usuario(int $id, bool $super): void
    {
        Usuario::query()->create(['id' => $id, 'nombre' => "U$id", 'email' => "u$id@x.co", 'password' => 'h', 'estado' => true, 'es_superadmin' => $super]);
    }

    private function rolId(string $nombre): int
    {
        return (int) PlataformaRol::query()->where('nombre', $nombre)->value('id');
    }

    public function test_la_migracion_siembra_catalogo_y_roles_de_sistema(): void
    {
        $this->assertSame(count(CatalogoPermisos::codigos()), DB::connection('control')->table('plataforma_permisos')->count());
        $roles = $this->panel->roles();
        $this->assertCount(4, $roles);
        $this->assertTrue(collect($roles)->every(fn (array $r): bool => $r['sistema']));
        $super = collect($roles)->firstWhere('nombre', CatalogoPermisos::SUPERADMIN);
        $this->assertCount(count(CatalogoPermisos::codigos()), $super['permisos']);
    }

    public function test_el_superadmin_tiene_todo_y_el_comun_nada(): void
    {
        $this->assertSame(count(CatalogoPermisos::codigos()), count($this->aut->permisosDe(10)));
        $this->assertSame([], $this->aut->permisosDe(11));
    }

    public function test_un_auditor_consulta_pero_no_edita(): void
    {
        $this->panel->asignarRoles(11, [$this->rolId('Auditor')], 10);
        $this->aut->olvidar();

        $this->assertTrue($this->aut->puede(11, 'admin.auditoria.ver'));
        $this->assertTrue($this->aut->puede(11, 'admin.empresas.ver'));
        $this->assertFalse($this->aut->puede(11, 'admin.empresas.editar'));
        $this->assertFalse($this->aut->puede(11, 'admin.conexiones.editar'));
    }

    public function test_un_rol_inactivo_o_un_usuario_inactivo_no_otorgan_permisos(): void
    {
        $this->panel->asignarRoles(11, [$this->rolId('Auditor')], 10);
        PlataformaRol::query()->where('nombre', 'Auditor')->update(['activo' => false]);
        $this->aut->olvidar();
        $this->assertSame([], $this->aut->permisosDe(11));

        PlataformaRol::query()->where('nombre', 'Auditor')->update(['activo' => true]);
        Usuario::query()->whereKey(11)->update(['estado' => false]);
        $this->aut->olvidar();
        $this->assertSame([], $this->aut->permisosDe(11));
    }

    public function test_no_se_puede_escalar_privilegios(): void
    {
        // El gestor puede asignar roles, pero solo con permisos que ya tiene
        $rol = $this->panel->crearRol(['nombre' => 'Delegado', 'descripcion' => null, 'permisos' => ['admin.accesos.ver', 'admin.accesos.editar', 'admin.roles.ver', 'admin.roles.editar']], 10);
        $this->panel->asignarRoles(12, [$rol['id']], 10);
        $this->aut->olvidar();

        try {
            $this->panel->crearRol(['nombre' => 'Ambicioso', 'descripcion' => null, 'permisos' => ['admin.conexiones.editar']], 12);
            $this->fail('Debió negar permisos que no tiene');
        } catch (AuthorizationException) {
            $this->assertSame(0, PlataformaRol::query()->where('nombre', 'Ambicioso')->count());
        }
        $this->expectException(AuthorizationException::class);
        $this->panel->asignarRoles(11, [$this->rolId('Administrador de empresas')], 12);
    }

    public function test_solo_un_superadmin_asigna_el_rol_de_super_administrador(): void
    {
        $rol = $this->panel->crearRol(['nombre' => 'Delegado', 'descripcion' => null, 'permisos' => ['admin.roles.ver', 'admin.roles.editar']], 10);
        $this->panel->asignarRoles(12, [$rol['id']], 10);
        $this->aut->olvidar();

        $this->expectException(AuthorizationException::class);
        $this->panel->asignarRoles(11, [$this->rolId(CatalogoPermisos::SUPERADMIN)], 12);
    }

    public function test_los_roles_de_sistema_no_se_editan_ni_se_borran_y_un_rol_en_uso_tampoco(): void
    {
        $sistema = $this->rolId('Auditor');
        try {
            $this->panel->actualizarRol($sistema, ['nombre' => 'X', 'permisos' => []], 10);
            $this->fail();
        } catch (InvalidArgumentException) {
        }
        try {
            $this->panel->eliminarRol($sistema);
            $this->fail();
        } catch (InvalidArgumentException) {
        }
        $r = $this->panel->crearRol(['nombre' => 'Propio', 'descripcion' => null, 'permisos' => ['admin.resumen.ver']], 10);
        $this->panel->asignarRoles(11, [$r['id']], 10);
        $this->expectException(InvalidArgumentException::class);
        $this->panel->eliminarRol($r['id']);
    }

    public function test_el_middleware_exige_el_permiso_indicado(): void
    {
        $this->panel->asignarRoles(11, [$this->rolId('Auditor')], 10);
        $mw = new EnsurePermisoPlataforma($this->aut);
        $ok = fn () => response()->json(['ok' => true]);
        $req = Request::create('/api/control/x', 'GET');

        $this->actingAs((new User())->forceFill(['id' => 11]), 'api');
        $this->assertSame(200, $mw->handle($req, $ok, 'admin.auditoria.ver')->getStatusCode());
        $this->assertSame(403, $mw->handle($req, $ok, 'admin.empresas.editar')->getStatusCode());
        $this->assertSame(200, $mw->handle($req, $ok, 'admin.empresas.editar', 'admin.auditoria.ver')->getStatusCode(), 'basta con uno');
    }

    public function test_quien_solo_consulta_no_ve_host_base_usuario_ni_ids_de_azure(): void
    {
        (new EmpresaConfigService())->guardarConexion(1, ['host' => 'srv-secreto.interno', 'puerto' => 3306, 'base_datos' => 'bd_secreta', 'usuario' => 'usr_secreto', 'password' => 'clave']);
        (new EmpresaConfigService())->guardarAzureApp(1, 'login', ['tenant_id' => 'tenant-secreto', 'client_id' => 'client-secreto', 'client_secret' => 's']);
        $this->panel->asignarRoles(11, [$this->rolId('Auditor')], 10);
        $this->aut->olvidar();

        $json = json_encode([$this->panel->detalle(1, 11), $this->panel->empresas(11)]);
        foreach (['srv-secreto', 'bd_secreta', 'usr_secreto', 'tenant-secreto', 'client-secreto'] as $dato) {
            $this->assertStringNotContainsString($dato, $json);
        }
        $this->assertStringNotContainsString('bd_secreta', json_encode($this->panel->detalle(1)), 'sin actor, se oculta');
        // El super administrador sí los ve
        $this->assertSame('bd_secreta', $this->panel->detalle(1, 10)['conexion']['base_datos']);
        $this->assertSame('client-secreto', $this->panel->detalle(1, 10)['azure_apps'][0]['client_id']);
    }

    public function test_quien_asigna_roles_no_puede_quitar_los_que_exceden_su_alcance(): void
    {
        $delegado = $this->panel->crearRol(['nombre' => 'Delegado', 'descripcion' => null, 'permisos' => ['admin.roles.ver', 'admin.roles.editar']], 10);
        $this->panel->asignarRoles(12, [$delegado['id']], 10);
        $this->panel->asignarRoles(11, [$this->rolId(CatalogoPermisos::SUPERADMIN), $this->rolId('Auditor')], 10);
        $this->aut->olvidar();

        // El delegado intenta dejar al usuario 11 sin roles: el de super administrador (fuera de su alcance) se conserva
        $r = $this->panel->asignarRoles(11, [], 12);
        $nombres = array_column($r['roles'], 'nombre');
        $this->assertContains(CatalogoPermisos::SUPERADMIN, $nombres);
    }
    public function test_los_datos_de_conexion_y_azure_se_guardan_cifrados(): void
    {
        (new EmpresaConfigService())->guardarConexion(1, ['host' => 'srv-secreto.interno', 'puerto' => 3306, 'base_datos' => 'bd_secreta', 'usuario' => 'usr_secreto', 'password' => 'clave']);
        (new EmpresaConfigService())->guardarAzureApp(1, 'login', ['tenant_id' => 'tenant-secreto', 'client_id' => 'client-secreto', 'client_secret' => 's']);

        $con = DB::connection('control')->table('empresa_conexiones')->first();
        $az = DB::connection('control')->table('empresa_azure_apps')->first();
        foreach ([$con->host, $con->base_datos, $con->usuario, $con->password, $az->tenant_id, $az->client_id, $az->client_secret] as $crudo) {
            $this->assertStringStartsWith('v1:', $crudo);
        }
        $this->assertStringNotContainsString('srv-secreto', json_encode($con));
        // La aplicación sigue leyendo los valores originales
        $c = EmpresaConexion::query()->first();
        $this->assertSame('bd_secreta', $c->base_datos);
        $this->assertSame('bd_secreta', $c->aConfiguracionLaravel()['database']);
        $this->assertSame('client-secreto', EmpresaAzureApp::query()->first()->client_id);
        // Y la auditoría no copia esos datos
        $this->assertStringNotContainsString('bd_secreta', json_encode(DB::connection('control')->table('control_auditoria')->get()));
    }
}
