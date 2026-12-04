<?php

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;

class CtAuditoria extends Model
{
    protected $table = 'humtal_ct_auditoria';

    public $timestamps = false;

    protected $fillable = [
        'id_cuadro',
        'id_unidad_funcional',
        'id_person',
        'entidad',
        'id_entidad',
        'accion',
        'lote',
        'fecha_dato',
        'datos_antes',
        'datos_despues',
        'id_user',
        'ip',
    ];

    protected $casts = [
        'datos_antes'   => 'array',
        'datos_despues' => 'array',
        'fecha_dato'    => 'date',
        'created_at'    => 'datetime',
    ];
}
