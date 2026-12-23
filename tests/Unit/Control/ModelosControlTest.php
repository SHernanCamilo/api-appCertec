<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\EmpresaConfiguracion;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ModelosControlTest extends TestCase
{
    use ConBaseControl;

    private const PASS = 'pass-ficticia-XYZ';
    private const SECRETO = 'secreto-ficticio-ABC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        Empresa::create(['id' => 7, 'nombre' => 'Prueba', 'prefijo' => 'PR', 'estado' => true]);
    }

    private function crudo(string $tabla): object
    {
        return DB::connection('control')->table($tabla)->first();
    }

    private function nuevaConexion(): EmpresaConexion
    {
        return EmpresaConexion::create([
            'empresa_id' => 7, 'motor' => 'mysql', 'host' => 'h', 'puerto' => 3307,
            'base_datos' => 'bd', 'usuario' => 'u', 'password' => self::PASS,
        ]);
    }

    public function test_empresa_acepta_id_explicito(): void
    {
        $this->assertSame(7, (int) Empresa::find(7)->id);
        $this->assertTrue(Empresa::find(7)->estado);
    }

    public function test_conexion_password_cifrado_en_bd(): void
    {
        $this->nuevaConexion();
        $raw = $this->crudo('empresa_conexiones')->password;
        $this->assertNotSame(self::PASS, $raw);
        $this->assertStringStartsWith('v1:', $raw);
        $this->assertSame(self::PASS, EmpresaConexion::first()->password);
    }

    public function test_conexion_no_serializa_password_y_arma_config(): void
    {
        $c = $this->nuevaConexion();
        $this->assertStringNotContainsString(self::PASS, json_encode($c->toArray()));
        $this->assertStringNotContainsString(self::PASS, $c->toJson());
        $cfg = EmpresaConexion::first()->aConfiguracionLaravel();
        $this->assertSame('mysql', $cfg['driver']);
        $this->assertSame('h', $cfg['host']);
        $this->assertSame(3307, $cfg['port']);
        $this->assertSame('bd', $cfg['database']);
        $this->assertSame('u', $cfg['username']);
        $this->assertSame(self::PASS, $cfg['password']);
        $this->assertSame('', $cfg['prefix']);
        $this->assertTrue($cfg['strict']);
        $this->assertNull($cfg['engine']);
    }

    public function test_azure_client_secret_cifrado_y_oculto(): void
    {
        $a = EmpresaAzureApp::create([
            'empresa_id' => 7, 'proposito' => EmpresaAzureApp::PROPOSITO_LOGIN,
            'client_id' => 'cid', 'client_secret' => self::SECRETO, 'extra' => ['a' => ['b' => 1]],
        ]);
        $raw = $this->crudo('empresa_azure_apps')->client_secret;
        $this->assertNotSame(self::SECRETO, $raw);
        $this->assertStringStartsWith('v1:', $raw);
        $f = EmpresaAzureApp::first();
        $this->assertSame(self::SECRETO, $f->client_secret);
        $this->assertSame(['a' => ['b' => 1]], $f->extra);
        $this->assertStringNotContainsString(self::SECRETO, json_encode($a->toArray()));
        $this->assertStringNotContainsString(self::SECRETO, $f->toJson());
    }

    public function test_configuracion_cifrada(): void
    {
        $c = EmpresaConfiguracion::guardar(7, 'smtp', 'pw', self::SECRETO, true);
        $raw = $this->crudo('empresa_configuraciones')->valor;
        $this->assertNotSame(self::SECRETO, $raw);
        $this->assertStringStartsWith('v1:', $raw);
        $f = EmpresaConfiguracion::first();
        $this->assertSame(self::SECRETO, $f->valor);
        $this->assertSame('[cifrado]', $f->toArray()['valor']);
        $this->assertStringNotContainsString(self::SECRETO, $f->toJson());
        $this->assertStringNotContainsString(self::SECRETO, $c->toJson());
    }

    public function test_configuracion_no_cifrada_se_lee_plana(): void
    {
        EmpresaConfiguracion::guardar(7, 'g', 'k', 'visible', false);
        $this->assertSame('visible', $this->crudo('empresa_configuraciones')->valor);
        $this->assertSame('visible', EmpresaConfiguracion::first()->toArray()['valor']);
    }

    public function test_guardar_global_dos_veces_deja_una_fila(): void
    {
        EmpresaConfiguracion::guardar(null, 'g', 'k', 'uno');
        EmpresaConfiguracion::guardar(null, 'g', 'k', 'dos');
        $this->assertSame(1, EmpresaConfiguracion::count());
        $this->assertSame('dos', EmpresaConfiguracion::first()->valor);
    }

    public function test_guardar_por_empresa_actualiza_sin_duplicar(): void
    {
        EmpresaConfiguracion::guardar(7, 'g', 'k', 'uno');
        EmpresaConfiguracion::guardar(7, 'g', 'k', 'dos', true);
        $this->assertSame(1, EmpresaConfiguracion::count());
        $this->assertSame('dos', EmpresaConfiguracion::first()->valor);
    }

    public function test_valor_con_prefijo_v1_se_cifra_igual_en_password_y_client_secret(): void
    {
        EmpresaConexion::create([
            'empresa_id' => 7, 'host' => 'h', 'base_datos' => 'bd', 'usuario' => 'u', 'password' => 'v1:hola',
        ]);
        $raw = $this->crudo('empresa_conexiones')->password;
        $this->assertNotSame('v1:hola', $raw);
        $this->assertStringStartsWith('v1:', $raw);
        $this->assertSame('v1:hola', EmpresaConexion::first()->password);

        EmpresaAzureApp::create(['empresa_id' => 7, 'proposito' => 'login', 'client_secret' => 'v1:hola']);
        $raw = $this->crudo('empresa_azure_apps')->client_secret;
        $this->assertNotSame('v1:hola', $raw);
        $this->assertStringStartsWith('v1:', $raw);
        $this->assertSame('v1:hola', EmpresaAzureApp::first()->client_secret);
    }

    public function test_valor_no_es_asignable_en_masa(): void
    {
        $c = EmpresaConfiguracion::create([
            'empresa_id' => 7, 'grupo' => 'g', 'clave' => 'k', 'valor' => 'texto-plano-ficticio',
        ]);
        $this->assertNull($this->crudo('empresa_configuraciones')->valor);
        $this->assertNull($c->fresh()->valor);
    }

    public function test_configuracion_cifrada_se_enmascara_en_todas_las_serializaciones(): void
    {
        $c = EmpresaConfiguracion::guardar(7, 'smtp', 'pw', self::SECRETO, true);
        $this->assertSame('[cifrado]', $c->attributesToArray()['valor']);
        $this->assertSame('[cifrado]', $c->toArray()['valor']);
        $this->assertSame('[cifrado]', json_decode($c->toJson(), true)['valor']);
        $this->assertSame('[cifrado]', json_decode(json_encode($c), true)['valor']);
        $this->assertStringNotContainsString(self::SECRETO, $c->toJson());
        $this->assertSame(self::SECRETO, $c->valor);
    }

    public function test_indice_unico_rechaza_dos_filas_globales(): void
    {
        $fila = ['empresa_id' => null, 'grupo' => 'g', 'clave' => 'k'];
        DB::connection('control')->table('empresa_configuraciones')->insert($fila);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::connection('control')->table('empresa_configuraciones')->insert($fila);
    }

    public function test_guardar_global_repetido_deja_una_sola_fila_en_bd(): void
    {
        EmpresaConfiguracion::guardar(null, 'g', 'k', 'a');
        EmpresaConfiguracion::guardar(null, 'g', 'k', 'b');
        EmpresaConfiguracion::guardar(null, 'g', 'k', 'c', true);
        $this->assertSame(1, DB::connection('control')->table('empresa_configuraciones')->whereNull('empresa_id')->count());
    }}
