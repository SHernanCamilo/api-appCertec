<?php

namespace App\Models\TalentoHumano\CuadroTurnos;

use App\Models\ConfigPersonTercero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CtCambioTurno extends Model
{
    public const TIPO_INTERCAMBIO = 'intercambio';
    public const TIPO_COBERTURA   = 'cobertura';

    protected $table = 'humtal_ct_cambio_turno';

    protected $fillable = [
        'id_cuadro',
        'id_unidad_funcional',
        'tipo',
        'fecha',
        'id_person_origen',
        'id_person_destino',
        'turno_origen_antes',
        'turno_origen_despues',
        'turno_destino_antes',
        'turno_destino_despues',
        'motivo',
        'estado',
        'lote',
        'id_user',
    ];

    protected $casts = [
        'fecha'                 => 'date:Y-m-d',
        'turno_origen_antes'    => 'array',
        'turno_origen_despues'  => 'array',
        'turno_destino_antes'   => 'array',
        'turno_destino_despues' => 'array',
    ];

    public function cuadro(): BelongsTo
    {
        return $this->belongsTo(CtCuadro::class, 'id_cuadro');
    }

    public function personaOrigen(): BelongsTo
    {
        return $this->belongsTo(ConfigPersonTercero::class, 'id_person_origen');
    }

    public function personaDestino(): BelongsTo
    {
        return $this->belongsTo(ConfigPersonTercero::class, 'id_person_destino');
    }
}
