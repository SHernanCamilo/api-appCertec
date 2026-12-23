<?php

declare(strict_types=1);

namespace App\Services\Control;

use RuntimeException;

/**
 * Error del almacén de secretos. Los mensajes nunca incluyen claves ni textos.
 */
final class SecretVaultException extends RuntimeException
{
}