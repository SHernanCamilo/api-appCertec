<?php

namespace App\Models\Fracttal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RespuestaFracttal extends Model
{
    protected $table = 'glpiFrac_respuesta_fracttals';

    protected $fillable = [
        'tipo_respuesta',
        'id_formulario_c',
        'solicitud_f_id',
        'id_status_solicitud',
        'fecha_Solicitud',
    ];

    protected $casts = [
        'tipo_respuesta' => 'integer',
        'id_status_solicitud' => 'integer',
        'fecha_Solicitud' => 'datetime',
    ];

    public function formularioC(): BelongsTo
    {
        return $this->belongsTo(FormularioC::class, 'id_formulario_c');
    }
}
