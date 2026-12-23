<?php

namespace App\Services\Fracttal;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

class FracttalLock
{
    public static function run(callable $callback): mixed
    {
        $lock = Cache::lock('integracion-fracttal', 600);
        if (!$lock->get()) {
            throw new RuntimeException('La integración Fracttal ya está en ejecución.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
