<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\ControlAuditoria;
use App\Models\Control\Empresa;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\EmpresaConfiguracion;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\Importacion\FuentesConfiguracion;
use App\Services\Control\Importacion\ImportacionException;
use App\Services\Control\Importacion\ImportadorConfiguracion;
use App\Services\Control\SecretVault;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class ImportarEnvTest extends TestCase
{
    use ConBaseControl;

    private const HOST = 'host-ficticio.interno.test';
    private const USUARIO = 'usuario-ficticio-xk';
    private const BASE = 'base-ficticia-zz';
    private const PASS_BD = 'pass-bd-ficticia-111';
    private const SECRETO_AZ = 'secreto-azure-ficticio-222';
    private const PASS_SMTP = 'pass-smtp-ficticia-333';
    private const SMTP_HOST = 'smtp-ficticio.interno.test';

    private const TODOS = [
        self::HOST, self::USUARIO, self::BASE, self::PASS_BD, self::SECRETO_AZ, self::PASS_SMTP, self::SMTP_HOST,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
    }

    private function items(): array
    {
        return [
            [
                'nombre' => 'empresa1.conexion', 'tipo' => 'conexion', 'empresa_id' => 1,
                'datos' => [
                    'motor' => 'mysql', 'host' => self::HOST, 'puerto' => '3307', 'base_datos' => self::BASE,
                    'usuario' => self::USUARIO, 'password' => self::PASS_BD,
                ],
                'secretos' => ['password'],
            ],
            [
                'nombre' => 'empresa1.azure.login', 'tipo' => 'azure', 'empresa_id' => 1, 'proposito' => 'login',
                'datos' => [
                    'tenant_id' => 'common', 'client_id' => 'cid-1', 'client_secret' => self::SECRETO_AZ,
                    'extra' => ['mobile_redirect' => 'app://auth'],
                ],
                'secretos' => ['client_secret'],
            ],
            [
                'nombre' => 'global.smtp', 'tipo' => 'config', 'empresa_id' => null, 'grupo' => 'smtp',
                'datos' => ['host' => self::SMTP_HOST, 'port' => '587', 'password' => self::PASS_SMTP],
                'secretos' => ['password'],
            ],
        ];
    }

    private function empresas(string $nombre1 = 'Clinica Medilaser S.A.S.'): array
    {
        return [
            ['id' => 1, 'nombre' => $nombre1, 'prefijo' => 'ML', 'nit' => '900', 'estado' => 1],
            ['id' => 2, 'nombre' => 'JERSALUD SAS', 'prefijo' => 'JS', 'nit' => null, 'estado' => 1],
        ];
    }

    private function filasControl(): int
    {
        return Empresa::query()->count() + EmpresaConexion::query()->count()
            + EmpresaAzureApp::query()->count() + EmpresaConfiguracion::query()->count();
    }

    private function sinValores(string $texto): void
    {
        foreach (self::TODOS as $valor) {
            $this->assertStringNotContainsString($valor, $texto);
        }
    }

    private function sinSecretos(string $texto): void
    {
        foreach ([self::PASS_BD, self::SECRETO_AZ, self::PASS_SMTP] as $secreto) {
            $this->assertStringNotContainsString($secreto, $texto);
        }
    }

    private function auditoriaCompleta(): string
    {
        return json_encode(DB::connection('control')->table('control_auditoria')->get()->all()) ?: '';
    }

    public function test_simulacion_no_escribe_nada(): void
    {
        $r = (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), false, false);

        $this->assertSame(0, $this->filasControl());
        $this->assertSame(0, ControlAuditoria::query()->count());
        $this->assertFalse($r['aplicado']);
        $this->assertSame(3, $r['resumen']['nuevos']);
        $this->sinValores(json_encode($r) ?: '');
    }

    public function test_aplicar_escribe_cifrado_y_verifica(): void
    {
        $r = (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), true, false);

        $this->assertSame($r['verificacion']['total'], $r['verificacion']['coinciden']);
        $this->assertGreaterThan(0, $r['verificacion']['total']);
        $this->assertEqualsCanonicalizing([1, 2], Empresa::query()->pluck('id')->all());

        $crudo = DB::connection('control')->table('empresa_conexiones')->value('password');
        $this->assertNotSame(self::PASS_BD, $crudo);
        $this->assertTrue(SecretVault::instancia()->estaCifrado($crudo));
        $crudoAz = DB::connection('control')->table('empresa_azure_apps')->value('client_secret');
        $this->assertNotSame(self::SECRETO_AZ, $crudoAz);
        $fila = DB::connection('control')->table('empresa_configuraciones')->where('clave', 'password')->first();
        $this->assertNotSame(self::PASS_SMTP, $fila->valor);
        $this->assertEquals(1, $fila->cifrado);

        // Se leen de vuelta correctamente
        $this->assertSame(self::PASS_BD, EmpresaConexion::query()->first()->password);
        $this->assertSame(['mobile_redirect' => 'app://auth'], EmpresaAzureApp::query()->first()->extra);
    }

    public function test_segunda_aplicacion_es_igual_y_no_cambia_nada(): void
    {
        $imp = new ImportadorConfiguracion();
        $imp->importar($this->items(), $this->empresas(), true, false);
        $antes = DB::connection('control')->table('empresa_configuraciones')->get()->all();

        $r = $imp->importar($this->items(), $this->empresas(), true, false);

        $this->assertSame(0, $r['resumen']['nuevos']);
        $this->assertSame(3, $r['resumen']['iguales']);
        $this->assertSame(0, $r['resumen']['diferentes']);
        $this->assertEquals($antes, DB::connection('control')->table('empresa_configuraciones')->get()->all());
    }

    public function test_diferente_solo_se_sobrescribe_con_la_opcion(): void
    {
        $imp = new ImportadorConfiguracion();
        $imp->importar($this->items(), $this->empresas(), true, false);
        EmpresaConexion::query()->first()->update(['password' => 'otra-clave-en-control']);

        $r = $imp->importar($this->items(), $this->empresas(), true, false);
        $this->assertSame(1, $r['resumen']['diferentes']);
        $this->assertSame('otra-clave-en-control', EmpresaConexion::query()->first()->password);

        $r = $imp->importar($this->items(), $this->empresas(), true, true);
        $this->assertSame(1, $r['resumen']['diferentes']);
        $this->assertSame(self::PASS_BD, EmpresaConexion::query()->first()->password);
        $this->assertSame($r['verificacion']['total'], $r['verificacion']['coinciden']);
    }

    public function test_nombre_inesperado_aborta_sin_escribir(): void
    {
        try {
            (new ImportadorConfiguracion())->importar($this->items(), $this->empresas('Otra Empresa'), true, false);
            $this->fail('Debía abortar');
        } catch (ImportacionException $e) {
            $this->sinValores($e->getMessage());
        }
        $this->assertSame(0, $this->filasControl());
    }

    public function test_empresa_2_sin_jersalud_aborta(): void
    {
        $items = $this->items();
        $items[] = [
            'nombre' => 'empresa2.azure.tenant_sync', 'tipo' => 'azure', 'empresa_id' => 2,
            'proposito' => 'tenant_sync', 'datos' => ['tenant_id' => 't', 'client_id' => 'c'], 'secretos' => ['client_secret'],
        ];
        $empresas = $this->empresas();
        $empresas[1]['nombre'] = 'Cualquiera';

        $this->expectException(ImportacionException::class);
        try {
            (new ImportadorConfiguracion())->importar($items, $empresas, true, false);
        } finally {
            $this->assertSame(0, $this->filasControl());
        }
    }

    public function test_resultado_sin_valores_y_auditoria_sin_secretos(): void
    {
        $r = (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), true, false);

        $this->sinValores(json_encode($r) ?: '');
        $this->sinSecretos($this->auditoriaCompleta());

        // Las filas guardar_* del servicio pueden existir; el resumen es único
        $this->assertSame(1, ControlAuditoria::query()->where('accion', 'importar_env')->count());
        $detalle = ControlAuditoria::query()->where('accion', 'importar_env')->first()->detalle;
        $this->assertSame(3, $detalle['nuevos']);
        $this->assertContains('empresa1.conexion', $detalle['items']);
        $this->sinValores(json_encode($detalle) ?: '');
    }

    public function test_el_importador_no_elimina_auditoria_previa(): void
    {
        (new EmpresaConfigService())->auditar('previa_test', 'prueba', null, null, ['marca' => 'x']);
        $previa = ControlAuditoria::query()->where('accion', 'previa_test')->first();
        $this->assertNotNull($previa);
        $id = $previa->id;

        (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), true, false);
        (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), true, true);

        $despues = ControlAuditoria::query()->find($id);
        $this->assertNotNull($despues);
        $this->assertSame('previa_test', $despues->accion);
        $this->assertSame(2, ControlAuditoria::query()->where('accion', 'importar_env')->count());
    }

    public function test_si_la_verificacion_falla_se_deshace_todo(): void
    {
        // Simula que al releer el valor es distinto: tras guardar, otro valor cifrado pisa la fila
        EmpresaConfiguracion::saved(static function (EmpresaConfiguracion $m): void {
            DB::connection('control')->table('empresa_configuraciones')->where('id', $m->id)
                ->update(['valor' => SecretVault::instancia()->cifrar('valor-distinto'), 'cifrado' => 1]);
        });

        try {
            (new ImportadorConfiguracion())->importar($this->items(), $this->empresas(), true, false);
            $this->fail('La verificación debía fallar');
        } catch (ImportacionException $e) {
            $this->assertStringContainsString('verificación', $e->getMessage());
            $this->sinValores($e->getMessage());
        } finally {
            EmpresaConfiguracion::flushEventListeners();
        }

        $this->assertSame(0, $this->filasControl());
        $this->assertSame(0, ControlAuditoria::query()->count());
    }

    public function test_comando_simulacion_y_aplicar_no_imprimen_valores(): void
    {
        $this->app->instance(FuentesConfiguracion::class, $this->fuentesFicticias());

        $this->assertSame(0, $this->ejecutar([]));
        $salida = $this->salida;
        $this->assertStringContainsString('SIMULACIÓN', $salida);
        $this->assertStringContainsString('secreto (' . mb_strlen(self::PASS_BD) . ' caracteres)', $salida);
        $this->sinValores($salida);
        $this->assertSame(0, $this->filasControl());

        $this->assertSame(0, $this->ejecutar(['--aplicar' => true]));
        $salida = $this->salida;
        $this->assertStringContainsString('Verificación: ', $salida);
        $this->assertStringContainsString('Resumen: nuevos 3', $salida);
        $this->sinValores($salida);
        $this->sinSecretos($this->auditoriaCompleta());
        $this->assertSame(1, ControlAuditoria::query()->where('accion', 'importar_env')->count());
        $this->assertGreaterThan(0, $this->filasControl());
    }

    public function test_comando_rechaza_aplicar_en_produccion_sin_forzar(): void
    {
        $this->app->instance(FuentesConfiguracion::class, $this->fuentesFicticias());
        $this->app->detectEnvironment(static fn (): string => 'production');

        $this->assertSame(1, $this->ejecutar(['--aplicar' => true]));
        $this->assertStringContainsString('--forzar-produccion', $this->salida);
        $this->assertSame(0, $this->filasControl());

        $this->assertSame(0, $this->ejecutar(['--aplicar' => true, '--forzar-produccion' => true]));
        $this->assertGreaterThan(0, $this->filasControl());
    }

    private string $salida = '';

    private function ejecutar(array $opciones): int
    {
        // $this->artisan() (usado al preparar la base) deja enlazado un OutputStyle simulado
        unset($this->app[OutputStyle::class]);
        $buffer = new BufferedOutput();
        $codigo = Artisan::call('control:importar-env', $opciones, $buffer);
        $this->salida = $buffer->fetch();

        return $codigo;
    }

    private function fuentesFicticias(): FuentesConfiguracion
    {
        $items = $this->items();
        $empresas = $this->empresas();

        return new class ($items, $empresas) extends FuentesConfiguracion {
            public function __construct(private array $items, private array $empresas)
            {
                parent::__construct();
            }

            public function construir(): array
            {
                return ['items' => $this->items, 'omitidos' => []];
            }

            public function empresasOrigen(): array
            {
                return $this->empresas;
            }
        };
    }
}