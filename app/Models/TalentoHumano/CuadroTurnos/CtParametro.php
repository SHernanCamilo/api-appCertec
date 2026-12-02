<?php

declare(strict_types=1);

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;

class CtParametro extends Model
{
    protected $table = 'humtal_ct_parametros';

    protected $fillable = [
        'clave',
        'nombre',
        'descripcion',
        'grupo',
        'activo',
        'valor',
        'norma_referencia',
        'norma_url',
        'aprobado_por_normativa',
        'modificado_por',
    ];

    protected $casts = [
        'activo'                 => 'boolean',
        'aprobado_por_normativa' => 'boolean',
    ];
}
