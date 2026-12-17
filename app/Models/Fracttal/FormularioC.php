<?php

namespace App\Models\Fracttal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class FormularioC extends Model
{
    protected $table = 'glpiFrac_formulario_c';

    protected $fillable = [
        'glpi_form_id',
        'glpi_ticket_id',
        'glpi_placa_activo',
        'glpi_user_id',
        'glpi_observacion',
        'integration_code',
        'glpi_origen',
    ];

    public function formularioD(): HasOne
    {
        return $this->hasOne(FormularioD::class, 'id_formulario_c');
    }

    public function respuestas(): HasMany
    {
        return $this->hasMany(RespuestaFracttal::class, 'id_formulario_c');
    }
}
