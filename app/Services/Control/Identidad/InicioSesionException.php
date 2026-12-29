<?php

declare(strict_types=1);

namespace App\Services\Control\Identidad;

use RuntimeException;

/** Inicio de sesión rechazado, con un código para la interfaz y el estado HTTP. */
final class InicioSesionException extends RuntimeException
{
    public function __construct(string $mensaje, public readonly string $codigo, public readonly int $estado = 403)
    {
        parent::__construct($mensaje);
    }
}
