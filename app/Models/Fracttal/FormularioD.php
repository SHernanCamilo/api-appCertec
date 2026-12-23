<?php

namespace App\Models\Fracttal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FormularioD extends Model
{
    protected $table = 'glpiFrac_formulario_d';

    protected $fillable = [
        'id_formulario_c',
        'titulo_ticket',
        'desc_ticket',
        'fecha_ticket',
        'id_fiel',
        'nombre_usuario_Ticket',
        'enviado_fracttal',
        'estado',
        'solicitud_f_id',
    ];

    protected $casts = [
        'fecha_ticket' => 'datetime',
        'enviado_fracttal' => 'boolean',
        'estado' => 'integer',
    ];

    public function formularioC(): BelongsTo
    {
        return $this->belongsTo(FormularioC::class, 'id_formulario_c');
    }

    public function ultimaRespuesta(): HasOne
    {
        return $this->hasOne(RespuestaFracttal::class, 'id_formulario_c', 'id_formulario_c')->latestOfMany();
    }
}
