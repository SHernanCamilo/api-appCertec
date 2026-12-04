<?php

declare(strict_types=1);

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;

class CtCambioSolicitud extends Model
{
    protected $table = 'humtal_ct_cambio_solicitud';

    protected $fillable = [
        'id_cuadro',
        'id_unidad_funcional',
        'tipo',
        'fecha',
        'id_person_origen',
        'id_person_destino',
        'motivo',
        'estado',
        'respuesta_origen',
        'motivo_rechazo_origen',
        'respondido_origen_at',
        'token_origen',
        'respuesta_destino',
        'motivo_rechazo_destino',
        'respondido_destino_at',
        'token_destino',
        'email_origen',
        'email_destino',
        'enviado_at',
        'expira_at',
        'creado_por',
        'id_cambio_turno',
    ];

    protected $casts = [
        'fecha'                  => 'date',
        'respondido_origen_at'   => 'datetime',
        'respondido_destino_at'  => 'datetime',
        'enviado_at'             => 'datetime',
        'expira_at'              => 'datetime',
    ];
}
