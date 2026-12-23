<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Services\Control\SecretVault;
use App\Services\Control\SecretVaultException;
use Tests\TestCase;

class SecretVaultTest extends TestCase
{
    public function test_ida_y_vuelta(): void
    {
        $v = new SecretVault(SecretVault::generarClave());
        foreach (['', 'abc123', 'contraseña ñandú ✓ 日本'] as $t) {
            $this->assertSame($t, $v->descifrar($v->cifrar($t)));
        }
    }

    public function test_cifrado_distinto_sin_texto_plano_y_con_prefijo(): void
    {
        $v = new SecretVault(SecretVault::generarClave());
        $a = $v->cifrar('ficticio-123');
        $b = $v->cifrar('ficticio-123');
        $this->assertNotSame($a, $b);
        $this->assertStringNotContainsString('ficticio-123', $a);
        $this->assertStringStartsWith('v1:', $a);
        $this->assertTrue($v->estaCifrado($a));
        $this->assertFalse($v->estaCifrado('plano'));
    }

    public function test_manipular_payload_falla(): void
    {
        $v = new SecretVault(SecretVault::generarClave());
        $c = $v->cifrar('ficticio');
        $i = strlen($c) - 6;
        $c[$i] = $c[$i] === 'A' ? 'B' : 'A';
        $this->expectException(SecretVaultException::class);
        $v->descifrar($c);
    }

    public function test_clave_equivocada_falla_sin_filtrar_texto(): void
    {
        $c = (new SecretVault(SecretVault::generarClave()))->cifrar('texto-secreto-ficticio');
        try {
            (new SecretVault(SecretVault::generarClave()))->descifrar($c);
            $this->fail('Debió fallar');
        } catch (SecretVaultException $e) {
            $this->assertStringNotContainsString('texto-secreto-ficticio', $e->getMessage());
            $this->assertStringNotContainsString($c, $e->getMessage());
        }
    }

    public function test_descifra_con_clave_previa_tras_rotar(): void
    {
        $vieja = SecretVault::generarClave();
        $c = (new SecretVault($vieja))->cifrar('rotado');
        $nueva = new SecretVault(SecretVault::generarClave(), $vieja);
        $this->assertSame('rotado', $nueva->descifrar($c));
    }

    public function test_sin_prefijo_falla(): void
    {
        $this->expectException(SecretVaultException::class);
        (new SecretVault(SecretVault::generarClave()))->descifrar('plano');
    }

    public function test_clave_invalida_no_se_filtra_en_el_mensaje(): void
    {
        foreach (['base64:corta', 'sin-formato-ficticio', 'base64:' . base64_encode('x')] as $mala) {
            try {
                new SecretVault($mala);
                $this->fail('Debió fallar');
            } catch (SecretVaultException $e) {
                $this->assertStringNotContainsString($mala, $e->getMessage());
            }
        }
    }

    public function test_clave_previa_invalida_falla(): void
    {
        $this->expectException(SecretVaultException::class);
        new SecretVault(SecretVault::generarClave(), 'invalida');
    }

    public function test_clave_ausente_menciona_variable(): void
    {
        config(['control.enc_key' => null]);
        SecretVault::olvidarInstancia();
        try {
            SecretVault::desdeConfig();
            $this->fail('Debió fallar');
        } catch (SecretVaultException $e) {
            $this->assertStringContainsString('CONTROL_ENC_KEY', $e->getMessage());
        }
    }

    public function test_instancia_memoizada_y_olvidable(): void
    {
        config(['control.enc_key' => SecretVault::generarClave()]);
        SecretVault::olvidarInstancia();
        $a = SecretVault::instancia();
        $this->assertSame($a, SecretVault::instancia());
        SecretVault::olvidarInstancia();
        $this->assertNotSame($a, SecretVault::instancia());
        SecretVault::olvidarInstancia();
    }

    public function test_payload_adulterado_siempre_lanza_excepcion(): void
    {
        $v = new SecretVault(SecretVault::generarClave());
        $c = $v->cifrar('ficticio-adversarial');
        $casos = ['', 'v1:', 'v2:' . substr($c, 3), 'V1:' . substr($c, 3), substr($c, 1), 'x' . $c];
        foreach ([3, 4, 10, intdiv(strlen($c), 2), strlen($c) - 10, strlen($c) - 20] as $largo) {
            $casos[] = substr($c, 0, $largo);
        }
        foreach ([3, 20, intdiv(strlen($c), 2), strlen($c) - 12] as $pos) {
            $m = $c;
            $m[$pos] = $m[$pos] === 'A' ? 'B' : 'A';
            $casos[] = $m;
        }
        foreach ($casos as $i => $caso) {
            try {
                $v->descifrar($caso);
                $this->fail("El caso $i no debió descifrar");
            } catch (SecretVaultException $e) {
                $this->assertStringNotContainsString('ficticio-adversarial', $e->getMessage());
                $this->assertStringNotContainsString(substr($c, 3, 12), $e->getMessage());
            }
        }
    }

    public function test_clave_previa_descifra_pero_nunca_cifra(): void
    {
        $k0 = SecretVault::generarClave();
        $k1 = SecretVault::generarClave();
        $c = (new SecretVault($k0, $k1))->cifrar('con-actual-k0');
        $this->assertSame('con-actual-k0', (new SecretVault($k0))->descifrar($c));
        $this->expectException(SecretVaultException::class);
        (new SecretVault($k1))->descifrar($c);
    }}
