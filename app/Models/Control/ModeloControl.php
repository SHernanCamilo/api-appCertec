<?php

declare(strict_types=1);

namespace App\Models\Control;

use Illuminate\Database\Eloquent\Model;

/**
 * Base de los modelos que viven en la base de control.
 */
abstract class ModeloControl extends Model
{
    public function getConnectionName(): ?string
    {
        return (string) config('control.conexion', 'control');
    }
}