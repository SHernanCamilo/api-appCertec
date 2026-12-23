<?php

declare(strict_types=1);

namespace App\Casts;

use App\Services\Control\SecretVault;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Cifra al guardar y descifra al leer usando SecretVault.
 */
final class SecretoCifrado implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return SecretVault::instancia()->descifrar((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        // Siempre cifra: un valor que parezca cifrado ("v1:...") tambien es texto del usuario.
        // Un valor ya cifrado solo se escribe con setRawAttributes() o DB::table().
        return SecretVault::instancia()->cifrar((string) $value);
    }
}