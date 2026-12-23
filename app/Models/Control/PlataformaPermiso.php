<?php

declare(strict_types=1);

namespace App\Models\Control;

class PlataformaPermiso extends ModeloControl
{
    protected $table = 'plataforma_permisos';

    protected $fillable = ['codigo', 'nombre', 'grupo', 'descripcion', 'orden'];
}