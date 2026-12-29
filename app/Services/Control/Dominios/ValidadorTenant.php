<?php

declare(strict_types=1);

namespace App\Services\Control\Dominios;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Compara el tenant de la cuenta Microsoft con el tenant registrado para su dominio.
 * Así una cuenta de otra organización que use el mismo dominio no entra.
 *
 * El tenant de la cuenta (claim "tid") se lee del token que Microsoft entregó al servidor al canjear
 * el código; no viene del navegador. Modos en SEGURIDAD_VALIDAR_TENANT: no, registrar (por defecto), exigir.
 */
final class ValidadorTenant
{
    public static function tidDelToken(?string $accessToken): ?string
    {
        if ($accessToken === null || substr_count($accessToken, '.') < 2) {
            return null;
        }
        try {
            $parte = explode('.', $accessToken)[1];
            $json = base64_decode(strtr($parte, '-_', '+/') . str_repeat('=', (4 - strlen($parte) % 4) % 4), true);
            $datos = $json === false ? null : json_decode($json, true, 8);
            $tid = is_array($datos) ? ($datos['tid'] ?? null) : null;

            return is_string($tid) && $tid !== '' ? strtolower($tid) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** ¿Puede entrar? Falso solo en modo "exigir" con tenants distintos o desconocido. */
    public function permite(DominioPermitido $dominio, ?string $tidCuenta, string $email): bool
    {
        $modo = (string) config('control.seguridad.validar_tenant', 'registrar');
        $esperado = $dominio->tenant_id === null || $dominio->tenant_id === '' ? null : strtolower($dominio->tenant_id);
        if ($modo === 'no' || $esperado === null) {
            return true;
        }
        if ($tidCuenta === $esperado) {
            return true;
        }

        Log::warning('Login Microsoft: el tenant de la cuenta no coincide con el del dominio', [
            'dominio' => $dominio->domain,
            'tenant_esperado' => substr($esperado, 0, 8),
            'tenant_cuenta' => $tidCuenta === null ? 'desconocido' : substr($tidCuenta, 0, 8),
            'modo' => $modo,
            'correo' => preg_replace('/^(.).*(@.*)$/', '$1***$2', $email),
        ]);

        return $modo !== 'exigir';
    }
}
