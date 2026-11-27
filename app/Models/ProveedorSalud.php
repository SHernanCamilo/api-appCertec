<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProveedorSalud extends Model
{
    protected $table = 'org_proveedores_salud';

    protected $fillable = [
        'codigo_reps',
        'nombre',
        'departamento',
        'municipio',
    ];
}
