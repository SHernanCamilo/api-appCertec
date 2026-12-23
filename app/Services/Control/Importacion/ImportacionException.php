<?php

declare(strict_types=1);

namespace App\Services\Control\Importacion;

use RuntimeException;

/**
 * Error de importación. Sus mensajes nunca incluyen valores de configuración.
 */
final class ImportacionException extends RuntimeException
{
}