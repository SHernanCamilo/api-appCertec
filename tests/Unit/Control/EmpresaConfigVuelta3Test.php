<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaConfiguracion;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\SecretVault;
use App\Services\Control\SecretVaultException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EmpresaConfigVuelta3Test extends TestCase
{
    use ConBaseControl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        Empresa::create(['id' => 1, 'nombre' => 'Prueba', 'prefijo' => 'PR']);
    }

    private function detalle(array $datos): array
    {
        (new EmpresaConfigService())->auditar('x', 'e', 1, null, $datos);
        return json_decode(DB::connection('control')->table('control_auditoria')->first()->detalle, true);
    }

    public function test_claves_pfx_p12_llave_credenciales_se_omiten_y_legitimas_no(): void
    {
        $secretas = ['pfx', 'PFX', 'Pfx', 'p12', 'llave', 'credenciales', 'cert_pfx'];
        $legitimas = ['host', 'base_datos', 'usuario', 'proposito', 'grupo', 'item', 'empresa_id',
            'puerto', 'estado', 'activo', 'motor'];
        $in = [];
        foreach (array_merge($secretas, $legitimas) as $k) {
            $in[$k] = 'v';
        }
        $d = $this->detalle($in);
        foreach ($secretas as $k) {
            $this->assertSame('[omitido]', $d[$k], $k);
        }
        foreach ($legitimas as $k) {
            $this->assertSame('v', $d[$k], $k);
        }
    }

    public function test_serializacion_nunca_descifra_y_acceso_explicito_si(): void
    {
        EmpresaConfiguracion::guardar(1, 'g', 'a', 'secreto-ficticio-1', true);
        EmpresaConfiguracion::guardar(1, 'g', 'b', 'visible-1', false);
        EmpresaConfiguracion::guardar(null, 'g', 'c', 'secreto-ficticio-2', true);

        config(['control.enc_key' => SecretVault::generarClave()]);
        SecretVault::olvidarInstancia();

        $todas = EmpresaConfiguracion::all();
        $json = $todas->toJson();
        $arr = $todas->toArray();
        $enc = json_encode($todas);
        foreach ([$json, $enc] as $s) {
            $this->assertStringNotContainsString('secreto-ficticio', $s);
        }
        foreach ($arr as $fila) {
            $this->assertSame($fila['cifrado'] ? '[cifrado]' : 'visible-1', $fila['valor']);
        }
        $this->assertCount(3, $arr);

        $cifrada = EmpresaConfiguracion::query()->where('clave', 'a')->first();
        $this->expectException(SecretVaultException::class);
        $cifrada->valor;
    }

    public function test_acceso_explicito_descifra_con_la_clave_correcta(): void
    {
        $f = EmpresaConfiguracion::guardar(1, 'g', 'a', 'secreto-ficticio-1', true);
        $this->assertSame('secreto-ficticio-1', $f->fresh()->valor);
    }

    public function test_asignar_valor_directo_lanza_logic_exception(): void
    {
        $f = EmpresaConfiguracion::guardar(1, 'g', 'a', 'x', false);
        $this->expectException(\LogicException::class);
        $f->valor = 'x';
    }

    public function test_guardar_crea_y_actualiza_y_create_no_escribe_valor(): void
    {
        $f = EmpresaConfiguracion::guardar(1, 'g', 'k', 'uno', false);
        $this->assertSame('uno', $f->fresh()->valor);
        EmpresaConfiguracion::guardar(1, 'g', 'k', 'dos', true);
        $this->assertSame('dos', EmpresaConfiguracion::query()->where('clave', 'k')->first()->valor);
        EmpresaConfiguracion::guardar(1, 'g', 'k', 'tres', false);
        $this->assertSame('tres', EmpresaConfiguracion::query()->where('clave', 'k')->first()->valor);
        $this->assertSame(1, EmpresaConfiguracion::count());

        $n = EmpresaConfiguracion::create(['empresa_id' => 1, 'grupo' => 'g', 'clave' => 'otra', 'valor' => 'x']);
        $this->assertNull($n->fresh()->valor);
    }

    public function test_sanitizador_enmascara_valores_con_parametros_secretos(): void
    {
        $d = $this->detalle([
            'a' => 'Password=abc123;Server=db',
            'b' => 'pwd=zzz',
            'c' => 'https://x?sig=abcdef',
            'd' => 'token=xyz',
            'e' => 'localhost',
        ]);
        $this->assertStringContainsString('***', $d['a']);
        $this->assertStringContainsString('Server=db', $d['a']);
        $this->assertStringNotContainsString('abc123', $d['a']);
        $this->assertStringNotContainsString('zzz', $d['b']);
        $this->assertStringContainsString('***', $d['b']);
        $this->assertStringNotContainsString('abcdef', $d['c']);
        $this->assertStringContainsString('***', $d['c']);
        $this->assertStringNotContainsString('xyz', $d['d']);
        $this->assertStringContainsString('***', $d['d']);
        $this->assertSame('localhost', $d['e']);
    }
}
