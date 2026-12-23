<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Http\Middleware\EnsureMfaPlataforma;
use App\Models\Control\ControlAuditoria;
use App\Models\Control\Usuario;
use App\Models\Control\UsuarioMfa;
use App\Models\User;
use App\Services\Control\EmpresaConfigService;
use App\Services\Control\Mfa\MfaException;
use App\Services\Control\Mfa\MfaService;
use App\Services\Control\Mfa\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MfaPlataformaTest extends TestCase
{
    use ConBaseControl;

    private MfaService $mfa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararBaseControl();
        config(['control.mfa.requerido' => true, 'control.mfa.max_intentos' => 5, 'control.mfa.bloqueo_minutos' => 15, 'control.mfa.vigencia_minutos' => 60]);
        $this->mfa = new MfaService(new EmpresaConfigService());
        Usuario::query()->create(['id' => 10, 'nombre' => 'Ana', 'email' => 'ana@x.co', 'password' => 'h', 'estado' => true, 'es_superadmin' => true]);
        Usuario::query()->create(['id' => 11, 'nombre' => 'Luis', 'email' => 'luis@x.co', 'password' => 'h', 'estado' => true]);
    }

    /** Enrola al usuario y devuelve el secreto y los códigos de respaldo. */
    private function enrolar(int $id): array
    {
        $ini = $this->mfa->iniciar($id, false);
        $r = $this->mfa->confirmar($id, Totp::codigo($ini['secreto'], Totp::pasoActual()));

        return [$ini['secreto'], $r['codigos_respaldo']];
    }

    public function test_totp_cumple_el_vector_del_rfc_6238(): void
    {
        $secreto = Totp::base32Codificar('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secreto);
        $this->assertSame('287082', Totp::codigo($secreto, Totp::pasoActual(59)));
        $this->assertSame('081804', Totp::codigo($secreto, Totp::pasoActual(1111111109)));
        $this->assertSame('12345678901234567890', Totp::base32Decodificar($secreto));
    }

    public function test_el_qr_lleva_emisor_cuenta_y_secreto(): void
    {
        $ini = $this->mfa->iniciar(10, false);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $ini['secreto']);
        $this->assertStringStartsWith('otpauth://totp/Jade%20One:ana%40x.co?', $ini['uri']);
        $this->assertStringContainsString('secret=' . $ini['secreto'], $ini['uri']);
        // El secreto queda cifrado en la base
        $this->assertStringStartsWith('v1:', (string) DB::connection('control')->table('usuario_mfa')->value('secreto'));
    }

    public function test_enrolar_entrega_ocho_codigos_de_respaldo_guardados_como_hash(): void
    {
        [, $codigos] = $this->enrolar(10);
        $this->assertCount(8, $codigos);
        foreach ($codigos as $c) {
            $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/', $c);
        }
        $guardado = (string) DB::connection('control')->table('usuario_mfa')->value('codigos_respaldo');
        $this->assertStringNotContainsString(str_replace('-', '', $codigos[0]), $guardado);
        $this->assertTrue($this->mfa->estado(10)['configurado']);
        $this->assertSame(1, ControlAuditoria::query()->where('accion', 'mfa_activado')->count());
    }

    public function test_no_se_puede_reemplazar_el_secreto_sin_verificarse(): void
    {
        $this->enrolar(10);
        $this->expectException(MfaException::class);
        $this->mfa->iniciar(10, false);
    }

    public function test_un_codigo_no_se_puede_reutilizar(): void
    {
        [$secreto] = $this->enrolar(10);
        $siguiente = Totp::codigo($secreto, Totp::pasoActual() + 1);
        $this->assertNotEmpty($this->mfa->verificar(10, $siguiente)['prueba']);
        try {
            $this->mfa->verificar(10, $siguiente);
            $this->fail('Debió rechazar el código reutilizado');
        } catch (MfaException $e) {
            $this->assertSame('MFA_CODIGO_INVALIDO', $e->codigo);
        }
    }

    public function test_un_codigo_de_respaldo_sirve_una_sola_vez(): void
    {
        [, $codigos] = $this->enrolar(10);
        $r = $this->mfa->verificar(10, strtolower($codigos[3]));
        $this->assertTrue($r['respaldo_usado']);
        $this->assertSame(7, $r['codigos_restantes']);
        $this->expectException(MfaException::class);
        $this->mfa->verificar(10, $codigos[3]);
    }

    public function test_cinco_fallos_bloquean_y_el_contador_no_se_revierte(): void
    {
        [$secreto] = $this->enrolar(10);
        for ($i = 1; $i <= 4; $i++) {
            try {
                $this->mfa->verificar(10, '000000');
            } catch (MfaException) {
            }
            $this->assertSame($i, UsuarioMfa::query()->find(10)->intentos_fallidos, "el intento $i queda registrado");
        }
        try {
            $this->mfa->verificar(10, '000000');
        } catch (MfaException) {
        }
        $this->assertNotNull(UsuarioMfa::query()->find(10)->bloqueado_hasta);
        try {
            // Ni el código correcto sirve durante el bloqueo
            $this->mfa->verificar(10, Totp::codigo($secreto, Totp::pasoActual() + 1));
            $this->fail('Debió estar bloqueado');
        } catch (MfaException $e) {
            $this->assertSame('MFA_BLOQUEADO', $e->codigo);
            $this->assertSame(429, $e->estado);
        }
        $this->assertSame(1, ControlAuditoria::query()->where('accion', 'mfa_bloqueado')->count());
    }

    public function test_restablecer_invalida_las_pruebas_anteriores(): void
    {
        $this->enrolar(11);
        $p = $this->mfa->emitirPrueba(11)['prueba'];
        $this->assertTrue($this->mfa->pruebaValida($p, 11));
        $this->mfa->restablecer(11, 10);
        $this->assertFalse($this->mfa->pruebaValida($p, 11), 'tras restablecer no sirve');
        $this->travel(2)->seconds();
        $this->enrolar(11);
        $this->assertFalse($this->mfa->pruebaValida($p, 11), 'tampoco tras volver a configurar');
    }

    public function test_la_prueba_es_del_usuario_y_vence(): void
    {
        $this->enrolar(10);
        $p = $this->mfa->emitirPrueba(10)['prueba'];
        $this->assertTrue($this->mfa->pruebaValida($p, 10));
        $this->assertFalse($this->mfa->pruebaValida($p, 11), 'no sirve para otro usuario');
        // Se altera un carácter del medio (uno sobrante al final del base64 no cambia los bytes)
        $medio = intdiv(strlen($p), 2);
        $alterada = substr($p, 0, $medio) . ($p[$medio] === 'A' ? 'B' : 'A') . substr($p, $medio + 1);
        $this->assertFalse($this->mfa->pruebaValida($alterada, 10), 'alterada');
        $this->assertFalse($this->mfa->pruebaValida(null, 10));
        $this->travel(61)->minutes();
        $this->assertFalse($this->mfa->pruebaValida($p, 10), 'vencida');
    }

    public function test_el_middleware_exige_la_prueba_y_falla_cerrado(): void
    {
        $mw = new EnsureMfaPlataforma($this->mfa);
        $ok = fn () => response()->json(['ok' => true]);
        $this->actingAs((new User())->forceFill(['id' => 10]), 'api');

        $sin = $mw->handle(Request::create('/api/control/resumen'), $ok);
        $this->assertSame(403, $sin->getStatusCode());
        $this->assertSame('MFA_CONFIGURAR', $sin->getData(true)['codigo']);

        $this->enrolar(10);
        $this->assertSame('MFA_REQUERIDO', $mw->handle(Request::create('/api/control/resumen'), $ok)->getData(true)['codigo']);

        $conPrueba = Request::create('/api/control/resumen');
        $conPrueba->headers->set('X-Admin-Mfa', $this->mfa->emitirPrueba(10)['prueba']);
        $this->assertSame(200, $mw->handle($conPrueba, $ok)->getStatusCode());

        $ajena = Request::create('/api/control/resumen');
        $ajena->headers->set('X-Admin-Mfa', $this->mfa->emitirPrueba(11)['prueba']);
        $this->assertSame(403, $mw->handle($ajena, $ok)->getStatusCode(), 'la prueba de otro usuario no sirve');

        config(['control.mfa.requerido' => false]);
        $this->assertSame(200, $mw->handle(Request::create('/api/control/resumen'), $ok)->getStatusCode(), 'apagado no exige');
    }

    public function test_un_super_admin_restablece_a_otro_pero_no_a_si_mismo(): void
    {
        $this->enrolar(11);
        $this->mfa->restablecer(11, 10);
        $this->assertFalse($this->mfa->estado(11)['configurado']);
        $this->expectException(MfaException::class);
        $this->mfa->restablecer(10, 10);
    }
}
