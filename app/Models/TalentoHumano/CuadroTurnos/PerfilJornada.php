<?php

declare(strict_types=1);

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Perfil de jornada laboral — es INFORMATIVO.
 *
 * Define los valores de referencia (máximos legales / por sector) que se
 * pre-rellenan al crear una vigencia de jornada o al ligar un cargo.
 * No reemplaza ni sobreescribe `humtal_parametros_jornada`; esos parámetros
 * son los que usa el validador. El perfil es solo un catálogo de referencia.
 *
 * Normativa base:
 *  - Ley 2101/2021 y Ley 2466/2025 (reducción jornada y recargos)
 *  - CST Art. 161 (jornada ordinaria), Art. 162 (excepciones: salud, vigilancia)
 *  - Ley 269/1996 (doble vinculación sector salud)
 *  - Decreto 1083/2015 (empleados públicos, turno 12h + 12h descanso)
 */
final class PerfilJornada extends Model
{
    protected $table = 'humtal_perfiles_jornada';

    protected $fillable = [
        'id_empresa',
        'codigo',
        'nombre',
        'descripcion',
        'icono',
        'horas_max_dia_defecto',
        'horas_max_semana_defecto',
        'horas_extra_max_dia_defecto',
        'horas_extra_max_semana_defecto',
        'descanso_min_entre_turnos_defecto',
        'dias_descanso_min_semana_defecto',
        'activo',
    ];

    protected $casts = [
        'horas_max_dia_defecto'             => 'decimal:2',
        'horas_max_semana_defecto'          => 'decimal:2',
        'horas_extra_max_dia_defecto'       => 'decimal:2',
        'horas_extra_max_semana_defecto'    => 'decimal:2',
        'descanso_min_entre_turnos_defecto' => 'decimal:2',
        'dias_descanso_min_semana_defecto'  => 'integer',
        'activo'                            => 'boolean',
    ];

    // =========================================================================
    // RELACIONES
    // =========================================================================

    /** Cargos que usan este perfil como referencia (solo informativo). */
    public function cargos(): HasMany
    {
        return $this->hasMany(Cargo::class, 'id_perfil_jornada');
    }

    /** Parámetros de jornada vinculados a este perfil. */
    public function parametrosJornada(): HasMany
    {
        return $this->hasMany(ParametroJornada::class, 'id_perfil_jornada');
    }

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }

    public function scopeParaEmpresa($query, ?int $idEmpresa)
    {
        return $query->where(function ($q) use ($idEmpresa) {
            $q->whereNull('id_empresa');
            if ($idEmpresa !== null) {
                $q->orWhere('id_empresa', $idEmpresa);
            }
        });
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Devuelve los valores de este perfil listos para pre-rellenar el
     * formulario de ParametroJornada. Solo son defaults; el usuario puede
     * ajustarlos antes de guardar.
     */
    public function comoDefaults(): array
    {
        return [
            'horas_max_dia'                   => $this->horas_max_dia_defecto,
            'horas_max_semana'                => $this->horas_max_semana_defecto,
            'horas_extra_max_dia'             => $this->horas_extra_max_dia_defecto,
            'horas_extra_max_semana'          => $this->horas_extra_max_semana_defecto,
            'descanso_min_entre_turnos_horas' => $this->descanso_min_entre_turnos_defecto,
            'dias_descanso_min_semana'        => $this->dias_descanso_min_semana_defecto,
        ];
    }
}
