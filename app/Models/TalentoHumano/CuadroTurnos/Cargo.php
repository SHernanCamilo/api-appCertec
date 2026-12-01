<?php

declare(strict_types=1);

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cargo laboral (config_cargo).
 *
 * El perfil de jornada es INFORMATIVO: indica qué tipo de jornada
 * se recomienda para ese cargo, pero no impone ninguna validación.
 * La validación real la hace `humtal_parametros_jornada`.
 */
final class Cargo extends Model
{
    protected $table      = 'config_cargo';
    protected $primaryKey = 'id_cargo';

    protected $fillable = [
        'nombre_cargo',
        'nivel_jerarquico',
        'id_empresa',
        'descripcion',
        'estado',
        'id_perfil_jornada',  // FK informativa — nullable
    ];

    protected $casts = [
        'nivel_jerarquico'  => 'integer',
        'estado'            => 'boolean',
        'id_perfil_jornada' => 'integer',
    ];

    // =========================================================================
    // RELACIONES
    // =========================================================================

    /**
     * Perfil de jornada de referencia — SOLO INFORMATIVO.
     * No usar para validar; usar ParametroJornada::vigenteEn().
     */
    public function perfilJornada(): BelongsTo
    {
        return $this->belongsTo(PerfilJornada::class, 'id_perfil_jornada');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(\App\Models\Empresa::class, 'id_empresa');
    }

    /** Personas que tienen este cargo. */
    public function personas(): HasMany
    {
        return $this->hasMany(
            \App\Models\Organizacion\PersonaTercero::class,
            'id_cargo',
            'id_cargo'
        );
    }

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeActivos($query)
    {
        return $query->where('estado', true);
    }

    public function scopePorEmpresa($query, int $idEmpresa)
    {
        return $query->where('id_empresa', $idEmpresa);
    }
}
