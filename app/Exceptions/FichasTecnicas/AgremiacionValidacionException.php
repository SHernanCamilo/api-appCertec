<?php

declare(strict_types=1);

namespace App\Exceptions\FichasTecnicas;

use RuntimeException;

/**
 * Error de negocio de la validación por la agremiación, con su código HTTP.
 *
 *  - 422: la agremiación no tiene correo, la ficha no está en validación, datos inválidos.
 *  - 404: el enlace público no existe.
 *  - 410: el enlace ya se usó, venció o fue reemplazado por un reenvío.
 */
final class AgremiacionValidacionException extends RuntimeException
{
    public function __construct(string $message, public readonly int $estadoHttp = 422)
    {
        parent::__construct($message);
    }

    public static function sinCorreo(string $agremiacion): self
    {
        return new self(
            "La agremiación \"{$agremiacion}\" no tiene correo registrado. "
            .'Regístrelo en Parámetros → Agremiaciones antes de aprobar la ficha.'
        );
    }

    public static function enlaceInvalido(): self
    {
        return new self('El enlace de validación no es válido.', 404);
    }

    public static function enlaceUsado(): self
    {
        return new self('Este enlace ya fue utilizado. La decisión de la agremiación ya quedó registrada.', 410);
    }

    public static function enlaceVencido(): self
    {
        return new self(
            'Este enlace de validación venció o fue reemplazado por uno más reciente. '
            .'Solicite que le reenvíen la ficha para validarla.',
            410
        );
    }

    public static function fichaNoPendiente(): self
    {
        return new self('La ficha ya no está pendiente de validación por la agremiación.', 410);
    }
}
