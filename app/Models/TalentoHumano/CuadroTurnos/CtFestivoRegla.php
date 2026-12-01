<?php

namespace App\Models\TalentoHumano\CuadroTurnos;

use Illuminate\Database\Eloquent\Model;

class CtFestivoRegla extends Model
{
    protected $table = 'humtal_ct_festivo_regla';

    protected $fillable = [
        'pais',
        'nombre',
        'base',
        'mes',
        'dia',
        'dias_desde_pascua',
        'traslada_lunes',
        'vigente_desde_anio',
        'vigente_hasta_anio',
        'activo',
    ];

    protected $casts = [
        'mes'                => 'integer',
        'dia'                => 'integer',
        'dias_desde_pascua'  => 'integer',
        'traslada_lunes'     => 'boolean',
        'vigente_desde_anio' => 'integer',
        'vigente_hasta_anio' => 'integer',
        'activo'             => 'boolean',
    ];

    public function scopeActivas($query)
    {
        return $query->where('activo', true);
    }

    public function scopeVigentesEnAnio($query, int $anio)
    {
        return $query->where('vigente_desde_anio', '<=', $anio)
            ->where(fn ($q) => $q->whereNull('vigente_hasta_anio')->orWhere('vigente_hasta_anio', '>=', $anio));
    }
}
