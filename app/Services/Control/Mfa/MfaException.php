<?php

declare(strict_types=1);

namespace App\Services\Control\Mfa;

use RuntimeException;

/** Error de la verificación en dos pasos. El mensaje es seguro para mostrar al usuario. */
final class MfaException extends RuntimeException
{
    public function __construct(string $message, public readonly string $codigo, public readonly int $estado = 422)
    {
        parent::__construct($message);
    }
}
