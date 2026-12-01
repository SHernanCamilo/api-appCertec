<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Modelo ConfigPersonTercero — tabla config_person_tercero.
 *
 * Representa personas naturales y jurídicas (empleados, terceros, proveedores).
 * El campo id_perfil_jornada es obligatorio para quienes participan en el
 * cuadro de turnos: define si aplican reglas de jornada Asistencial,
 * Administrativo, etc.
 */
class ConfigPersonTercero extends Model
{
    use HasFactory;

    protected $table = 'config_person_tercero';

    protected $fillable = [
        'id_empresa',
        'id_cargo',
        'id_perfil_jornada',
        'numero_identificacion',
        'nombre',
        'email',
        'tipo_identificacion',
        'unidad',
        'direccion',
        'telefono',
        'contrato',
        'fecha_inicio_contrato',
        'fecha_fin_contrato',
        'estado',
        'caso_glpi',
        'usuario_crea_id',
        'usuario_actualiza_id',
        'id_user',
    ];

    protected $casts = [
        'estado'                => 'boolean',
        'fecha_inicio_contrato' => 'date',
        'fecha_fin_contrato'    => 'date',
        'created_at'            => 'datetime',
        'updated_at'            => 'datetime',
        'id_perfil_jornada'     => 'integer',
    ];

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeActivos($query)
    {
        return $query->where('estado', true);
    }

    public function scopePorIdentificacion($query, string $numero)
    {
        return $query->where('numero_identificacion', $numero);
    }

    public function scopeBuscarPorNombre($query, string $nombre)
    {
        return $query->where('nombre', 'like', "%{$nombre}%");
    }

    public function scopeConPerfil($query)
    {
        return $query->whereNotNull('id_perfil_jornada');
    }

    public function scopeConPerfilCodigo($query, string $codigo)
    {
        return $query->whereHas('perfilJornada', fn ($q) => $q->where('codigo', $codigo));
    }

    // =========================================================================
    // RELACIONES
    // =========================================================================

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'id_empresa');
    }

    public function cargoRelacion(): BelongsTo
    {
        return $this->belongsTo(Cargo::class, 'id_cargo', 'id_cargo');
    }

    /**
     * Perfil de jornada — define las reglas de horas para el cuadro de turnos.
     * Obligatorio para empleados que participan en cuadro de turnos.
     */
    public function perfilJornada(): BelongsTo
    {
        return $this->belongsTo(
            \App\Models\TalentoHumano\CuadroTurnos\PerfilJornada::class,
            'id_perfil_jornada'
        );
    }
}
