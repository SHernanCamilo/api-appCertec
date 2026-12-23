<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Empresa;
use App\Models\Control\Usuario;
use App\Models\Control\UsuarioEmpresa;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\Tenancy\TenantException;
use App\Services\Control\Tenancy\TenantManager;
use RuntimeException;
use Tests\TestCase;

class TenantManagerTest extends TestCase
{
    use ConBaseControl;

    private TenantManager $t;

    private string $conexion;

    private string $baseOriginal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        config(['control.multiempresa' => true]);
        $this->conexion = (string) config('database.default');
        $this->baseOriginal = (string) config("database.connections.{$this->conexion}.database");
        TenantManager::olvidarOriginal();
        $this->t = new TenantManager();

        foreach ([[1, 'Principal', 'PR'], [2, 'Propia', 'PO'], [3, 'Mantenimiento', 'MA'], [4, 'Ajena', 'AJ']] as [$id, $n, $p]) {
            Empresa::query()->create(['id' => $id, 'nombre' => $n, 'prefijo' => $p, 'estado' => true]);
        }
        $svc = new EmpresaConfigService();
        $svc->guardarConexion(1, ['host' => (string) config("database.connections.{$this->conexion}.host"), 'puerto' => (int) config("database.connections.{$this->conexion}.port"), 'base_datos' => $this->baseOriginal, 'usuario' => 'u', 'estado' => 'activa']);
        $svc->guardarConexion(2, ['host' => 'otro-servidor', 'puerto' => 3306, 'base_datos' => 'base_empresa_2', 'usuario' => 'u2', 'password' => 'p2', 'estado' => 'activa']);
        $svc->guardarConexion(3, ['host' => 'otro-servidor', 'puerto' => 3306, 'base_datos' => 'base_empresa_3', 'usuario' => 'u3', 'estado' => 'mantenimiento']);

        Usuario::query()->create(['id' => 10, 'nombre' => 'Ana', 'email' => 'a@x.co', 'password' => 'h', 'estado' => true]);
        Usuario::query()->create(['id' => 11, 'nombre' => 'Sin empresas', 'email' => 'b@x.co', 'password' => 'h', 'estado' => true]);
        foreach ([[1, false], [2, true], [3, false]] as [$e, $pred]) {
            UsuarioEmpresa::query()->create(['usuario_id' => 10, 'empresa_id' => $e, 'activo' => true, 'predeterminada' => $pred]);
        }
    }

    protected function tearDown(): void
    {
        $this->t->restaurar();
        parent::tearDown();
    }

    public function test_usa_la_predeterminada_y_valida_la_solicitada(): void
    {
        $this->assertSame(2, $this->t->resolver(10));
        $this->assertSame(1, $this->t->resolver(10, 1));
        $this->assertNull($this->t->resolver(11), 'sin accesos en el control no se cambia nada');
    }

    public function test_no_deja_entrar_a_una_empresa_sin_acceso_o_en_mantenimiento(): void
    {
        foreach ([4 => 'EMPRESA_NO_PERMITIDA', 3 => 'EMPRESA_NO_DISPONIBLE', 99 => 'EMPRESA_NO_PERMITIDA'] as $empresa => $codigo) {
            try {
                $this->t->resolver(10, $empresa);
                $this->fail("Debió negar la empresa $empresa");
            } catch (TenantException $e) {
                $this->assertSame($codigo, $e->codigo);
                $this->assertSame(403, $e->estado);
            }
        }
    }

    public function test_un_acceso_suspendido_no_cuenta(): void
    {
        UsuarioEmpresa::query()->where('usuario_id', 10)->where('empresa_id', 2)->update(['activo' => false]);
        $this->expectException(TenantException::class);
        $this->t->resolver(10, 2);
    }

    public function test_activar_cambia_la_base_y_la_cache_y_restaurar_las_devuelve(): void
    {
        $prefijo = (string) config('cache.prefix');
        $this->t->activar(2);

        $this->assertSame('base_empresa_2', config("database.connections.{$this->conexion}.database"));
        $this->assertSame('otro-servidor', config("database.connections.{$this->conexion}.host"));
        $this->assertNotSame($prefijo, config('cache.prefix'), 'cada empresa tiene su propia caché');
        $this->assertSame(2, $this->t->actual());

        $this->t->restaurar();
        $this->assertSame($this->baseOriginal, config("database.connections.{$this->conexion}.database"));
        $this->assertSame($prefijo, config('cache.prefix'));
        $this->assertNull($this->t->actual());
    }

    public function test_la_empresa_principal_y_las_que_no_tienen_base_propia_no_cambian_nada(): void
    {
        $antes = config("database.connections.{$this->conexion}");
        $prefijo = (string) config('cache.prefix');

        $this->t->activar(1); // misma base que la original
        $this->assertSame($antes['database'], config("database.connections.{$this->conexion}.database"));
        $this->assertSame($prefijo, config('cache.prefix'));

        UsuarioEmpresa::query()->create(['usuario_id' => 10, 'empresa_id' => 4, 'activo' => true, 'predeterminada' => false]);
        $this->assertSame(4, $this->t->resolver(10, 4), 'sin conexión propia sigue disponible en la base principal');
        $this->t->activar(4);
        $this->assertSame($antes['database'], config("database.connections.{$this->conexion}.database"));
    }

    public function test_una_peticion_nueva_en_el_mismo_proceso_no_hereda_la_empresa_anterior(): void
    {
        $this->t->activar(2); // la petición anterior quedó en la empresa 2 sin restaurar
        $siguiente = new TenantManager();
        $this->assertNull($siguiente->actual());

        $siguiente->activar(1);
        $this->assertSame($this->baseOriginal, config("database.connections.{$this->conexion}.database"), 'la empresa 1 vuelve a la base original real');
        $siguiente->restaurar();
        $this->assertSame($this->baseOriginal, config("database.connections.{$this->conexion}.database"));
    }
    public function test_ejecutar_restaura_aunque_falle(): void
    {
        try {
            $this->t->ejecutar(2, function (): void {
                $this->assertSame('base_empresa_2', config("database.connections.{$this->conexion}.database"));
                throw new RuntimeException('falla');
            });
        } catch (RuntimeException) {
        }
        $this->assertSame($this->baseOriginal, config("database.connections.{$this->conexion}.database"));
        $this->assertNull($this->t->actual());
    }

    public function test_datos_de_sesion_piden_seleccion_solo_con_varias_empresas_disponibles(): void
    {
        $d = $this->t->datosSesion(10, true);
        $this->assertTrue($d['requiere_seleccion'], 'empresas 1 y 2 disponibles');
        $this->assertCount(3, $d['empresas_disponibles']);
        $this->assertFalse($d['empresas_disponibles'][2]['disponible'], 'la de mantenimiento se lista pero no se puede elegir');

        UsuarioEmpresa::query()->where('usuario_id', 10)->where('empresa_id', 1)->delete();
        $this->assertFalse($this->t->datosSesion(10, true)['requiere_seleccion']);

        config(['control.multiempresa' => false]);
        $this->assertSame([], $this->t->datosSesion(10, true)['empresas_disponibles'], 'con el interruptor apagado no se informa nada');
    }
}
