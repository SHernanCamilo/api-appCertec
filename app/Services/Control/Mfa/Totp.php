<?php

declare(strict_types=1);

namespace App\Services\Control\Mfa;

/**
 * Códigos de un solo uso por tiempo (TOTP, RFC 6238) compatibles con Microsoft Authenticator,
 * Google Authenticator, Authy y similares: SHA-1, 6 dígitos, pasos de 30 segundos.
 */
final class Totp
{
    private const ALFABETO = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public const PERIODO = 30;

    public const DIGITOS = 6;

    /** Secreto aleatorio de 160 bits en Base32. */
    public static function generarSecreto(): string
    {
        return self::base32Codificar(random_bytes(20));
    }

    /** Paso de tiempo actual (número de periodos de 30 s desde 1970). */
    public static function pasoActual(?int $ahora = null): int
    {
        return intdiv($ahora ?? time(), self::PERIODO);
    }

    public static function codigo(string $secreto, int $paso): string
    {
        $clave = self::base32Decodificar($secreto);
        $hash = hash_hmac('sha1', pack('N*', 0, $paso), $clave, true);
        $offset = ord($hash[19]) & 0x0F;
        $valor = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($valor % (10 ** self::DIGITOS)), self::DIGITOS, '0', STR_PAD_LEFT);
    }

    /**
     * Devuelve el paso en el que coincide el código, o null.
     * Acepta un paso de desfase (±30 s) por diferencias de reloj, y rechaza pasos
     * iguales o anteriores a `$ultimoPaso` para que un código no se pueda reutilizar.
     */
    public static function verificar(string $secreto, string $codigo, ?int $ultimoPaso = null, int $ventana = 1, ?int $ahora = null): ?int
    {
        $codigo = preg_replace('/\s+/', '', $codigo) ?? '';
        if (! preg_match('/^\d{' . self::DIGITOS . '}$/', $codigo)) {
            return null;
        }
        $actual = self::pasoActual($ahora);
        for ($d = -$ventana; $d <= $ventana; $d++) {
            $paso = $actual + $d;
            if ($ultimoPaso !== null && $paso <= $ultimoPaso) {
                continue;
            }
            if (hash_equals(self::codigo($secreto, $paso), $codigo)) {
                return $paso;
            }
        }

        return null;
    }

    /** URI otpauth:// que se muestra como código QR. */
    public static function uri(string $emisor, string $cuenta, string $secreto): string
    {
        $etiqueta = rawurlencode($emisor) . ':' . rawurlencode($cuenta);

        return 'otpauth://totp/' . $etiqueta . '?' . http_build_query([
            'secret' => $secreto,
            'issuer' => $emisor,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITOS,
            'period' => self::PERIODO,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function base32Codificar(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $salida = '';
        foreach (str_split($bits, 5) as $grupo) {
            $salida .= self::ALFABETO[bindec(str_pad($grupo, 5, '0'))];
        }

        return $salida;
    }

    public static function base32Decodificar(string $texto): string
    {
        $texto = strtoupper(preg_replace('/[\s=]+/', '', $texto) ?? '');
        $bits = '';
        foreach (str_split($texto) as $c) {
            $i = strpos(self::ALFABETO, $c);
            if ($i === false) {
                continue;
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $salida = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $salida .= chr(bindec($byte));
            }
        }

        return $salida;
    }
}
