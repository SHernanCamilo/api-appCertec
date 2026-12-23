<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaConexion;
use App\Services\Control\EmpresaConfigService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmpresaConfigServiceTest extends TestCase
{
    use ConBaseControl;

    private const PASS = 'pass-ficticia-QWE';
    private const SECRETO = 'secreto-ficticio-RTY';
    private const VALOR = 'valor-ficticio-UIO';

    private EmpresaConfigService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        Empresa::create(['id' => 3, 'nombre' => 'Prueba', 'prefijo' => 'PR']);
        $this->svc = new EmpresaConfigService();
    }

    private function conexion(array $extra = []): void
    {
        $this->svc->guardarConexion(3, $extra + [
            'host' => 'h', 'base_datos' => 'bd', 'usuario' => 'u', 'password' => self::PASS,
        ]);
    }

    public function test_conexion_devuelve_arreglo_descifrado(): void
    {
        $this->conexion();
        $c = $this->svc->conexion(3);
        $this->assertSame(self::PASS, $c['password']);
        $this->assertSame('bd', $c['database']);
        $this->assertNull($this->svc->conexion(99));
    }

    public function test_conexion_inactiva_devuelve_null(): void
    {
        $this->conexion(['estado' => 'inactiva']);
        $this->assertNull($this->svc->conexion(3));
    }

    public function test_guardar_conexion_sin_password_conserva_el_anterior(): void
    {
        $this->conexion();
        $this->svc->guardarConexion(3, ['host' => 'otro']);
        $this->assertSame(self::PASS, $this->svc->conexion(3)['password']);
        $this->assertSame('otro', $this->svc->conexion(3)['host']);
        $this->assertSame(1, EmpresaConexion::count());
    }

    public function test_azure_app_y_activo_false(): void
    {
        $this->svc->guardarAzureApp(3, 'login', [
            'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => self::SECRETO,
            'redirect_uri' => 'https://x/cb', 'extra' => ['k' => 1],
        ]);
        $a = $this->svc->azureApp(3, 'login');
        $this->assertSame(self::SECRETO, $a['client_secret']);
        $this->assertSame('t', $a['tenant_id']);
        $this->assertSame(['k' => 1], $a['extra']);
        $this->assertNull($this->svc->azureApp(3, 'correo'));

        $this->svc->guardarAzureApp(3, 'login', ['activo' => false]);
        $this->assertNull($this->svc->azureApp(3, 'login'));
    }

    public function test_valor_global_empresa_y_default(): void
    {
        $this->svc->guardarConfiguracion(null, 'g', 'k', 'global');
        $this->svc->guardarConfiguracion(3, 'g', 'k', self::VALOR, true);
        $this->assertSame('global', $this->svc->valor('g', 'k'));
        $this->assertSame(self::VALOR, $this->svc->valor('g', 'k', 3));
        $this->assertSame('global', $this->svc->valor('g', 'k', 99));
        $this->assertSame('def', $this->svc->valor('g', 'no', 3, 'def'));
    }

    public function test_memoizacion_y_olvidar(): void
    {
        $this->svc->guardarConfiguracion(null, 'g', 'k', 'a');
        $this->assertSame('a', $this->svc->valor('g', 'k'));
        // Cambio directo en BD: la memo lo oculta hasta olvidar()
        DB::connection('control')->table('empresa_configuraciones')->update(['valor' => 'b']);
        $this->assertSame('a', $this->svc->valor('g', 'k'));
        $this->svc->olvidar();
        $this->assertSame('b', $this->svc->valor('g', 'k'));
    }

    public function test_escribir_invalida_memoizacion(): void
    {
        $this->svc->guardarConfiguracion(null, 'g', 'k', 'a');
        $this->svc->valor('g', 'k');
        $this->svc->guardarConfiguracion(null, 'g', 'k', 'c');
        $this->assertSame('c', $this->svc->valor('g', 'k'));
    }

    public function test_auditar_sanitiza_a_cualquier_profundidad(): void
    {
        $this->svc->auditar('x', 'e', 1, 3, [
            'host' => 'h',
            'Password' => 'p1',
            'anidado' => ['ClientSecret' => 's1', 'ok' => 'visible', 'hondo' => ['api_token' => 't1', 'MiKey' => 'k1']],
        ]);
        $f = DB::connection('control')->table('control_auditoria')->first();
        $d = json_decode($f->detalle, true);
        $this->assertSame('h', $d['host']);
        $this->assertSame('[omitido]', $d['Password']);
        $this->assertSame('[omitido]', $d['anidado']['ClientSecret']);
        $this->assertSame('visible', $d['anidado']['ok']);
        $this->assertSame('[omitido]', $d['anidado']['hondo']['api_token']);
        $this->assertSame('[omitido]', $d['anidado']['hondo']['MiKey']);
        $this->assertNull($f->user_id);
    }

    public function test_ningun_secreto_en_auditoria(): void
    {
        $this->conexion();
        $this->svc->guardarAzureApp(3, 'login', ['client_id' => 'c', 'client_secret' => self::SECRETO]);
        $this->svc->guardarConfiguracion(3, 'g', 'k', self::VALOR, true);

        $filas = DB::connection('control')->table('control_auditoria')->get();
        $this->assertCount(3, $filas);
        $todo = json_encode($filas->all());
        foreach ([self::PASS, self::SECRETO, self::VALOR] as $s) {
            $this->assertStringNotContainsString($s, $todo);
        }
    }

    public function test_password_null_o_vacio_conserva_el_anterior_y_valor_nuevo_reemplaza(): void
    {
        $this->conexion();
        foreach ([null, ''] as $vacio) {
            $this->svc->guardarConexion(3, ['password' => $vacio, 'host' => 'x']);
            $this->assertSame(self::PASS, $this->svc->conexion(3)['password']);
        }
        $this->svc->guardarConexion(3, ['password' => 'nueva-ficticia-1']);
        $this->assertSame('nueva-ficticia-1', $this->svc->conexion(3)['password']);
    }

    public function test_client_secret_null_o_vacio_conserva_el_anterior_y_valor_nuevo_reemplaza(): void
    {
        $this->svc->guardarAzureApp(3, 'login', ['client_secret' => self::SECRETO]);
        foreach ([null, ''] as $vacio) {
            $this->svc->guardarAzureApp(3, 'login', ['client_secret' => $vacio, 'client_id' => 'c']);
            $this->assertSame(self::SECRETO, $this->svc->azureApp(3, 'login')['client_secret']);
        }
        $this->svc->guardarAzureApp(3, 'login', ['client_secret' => 'nuevo-ficticio-2']);
        $this->assertSame('nuevo-ficticio-2', $this->svc->azureApp(3, 'login')['client_secret']);
    }

    public function test_sanitizador_omite_claves_secretas_y_conserva_las_legitimas(): void
    {
        $secretas = ['Pwd', 'contraseña', 'Authorization', 'connection_string', 'sas_url', 'jwt', 'cookie',
            'private_key', 'apiToken', 'psw', 'passphrase', 'dsn', 'otp', 'cert_pfx', 'signature', 'bearer'];
        $legitimas = ['host', 'base_datos', 'usuario', 'proposito', 'grupo', 'item', 'empresa_id', 'estado', 'activo'];
        $detalle = [];
        foreach ($secretas as $k) {
            $detalle[$k] = 'valor-x';
        }
        foreach ($legitimas as $k) {
            $detalle[$k] = 'visible';
        }
        $this->svc->auditar('x', 'e', 1, 3, ['nivel' => $detalle]);
        $d = json_decode(DB::connection('control')->table('control_auditoria')->first()->detalle, true)['nivel'];
        foreach ($secretas as $k) {
            $this->assertSame('[omitido]', $d[$k], $k);
        }
        foreach ($legitimas as $k) {
            $this->assertSame('visible', $d[$k], $k);
        }
    }

    public function test_sanitizador_enmascara_urls_con_credenciales_y_tokens_largos(): void
    {
        $token = str_repeat('aB3dE6gH', 5);
        $this->svc->auditar('x', 'e', 1, 3, [
            'url' => 'mysql://usuario:clave-ficticia@db.local:3306/bd',
            'nota' => "token $token fin",
            'corto' => 'texto normal',
        ]);
        $d = json_decode(DB::connection('control')->table('control_auditoria')->first()->detalle, true);
        $this->assertSame('mysql://***:***@db.local:3306/bd', $d['url']);
        $this->assertSame('token [omitido] fin', $d['nota']);
        $this->assertSame('texto normal', $d['corto']);
    }}
