<?php

declare(strict_types=1);

namespace App\Services\Control\Tenancy;

use RuntimeException;

/** Error al resolver o activar la empresa de la petición. El mensaje es seguro para mostrar al usuario. */
final class TenantException extends RuntimeException
{
    public function __construct(string $message, public readonly string $codigo, public readonly int $estado = 403)
    {
        parent::__construct($message);
    }
}