<?php

namespace App\Models\TalentoHumano\CuadroTurnos;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class ParametroJornada extends Model
{
    protected $table = 'humtal_parametros_jornada';

    protected $fillable = [
        'id_empresa',
        'id_perfil_jornada',
        'horas_max_dia',
        'horas_max_semana',
        'horas_max_mes',
        'horas_extra_max_dia',
        'horas_extra_max_semana',
        'descanso_min_entre_turnos_horas',
        'dias_descanso_min_semana',
        'jornada_diurna_inicio',
        'jornada_diurna_fin',
        'jornada_nocturna_inicio',
        'jornada_nocturna_fin',
        'vigente_desde',
        'vigente_hasta',
        'activo',
        'observacion',
    ];

    protected $casts = [
        'horas_max_dia'                   => 'decimal:2',
        'horas_max_semana'                => 'decimal:2',
        'horas_max_mes'                   => 'decimal:2',
        'horas_extra_max_dia'             => 'decimal:2',
        'horas_extra_max_semana'          => 'decimal:2',
        'descanso_min_entre_turnos_horas' => 'decimal:2',
        'dias_descanso_min_semana'        => 'integer',
        'vigente_desde'                   => 'date',
        'vigente_hasta'                   => 'date',
        'activo'                          => 'boolean',
    ];

    // =========================================================================
    // SCOPES
    // =========================================================================

    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }

    public function scopePorEmpresa($query, ?int $idEmpresa)
    {
        return $query->where('id_empresa', $idEmpresa);
    }

    // =========================================================================
    // RELACIONES
    // =========================================================================

    public function empresa()
    {
        return $this->belongsTo(\App\Models\Empresa::class, 'id_empresa');
    }

    /**
     * Perfil de jornada de referencia (INFORMATIVO).
     * El perfil indica el tipo de jornada que originó estos parámetros,
     * pero los valores reales son los campos del propio registro.
     */
    public function perfil()
    {
        return $this->belongsTo(PerfilJornada::class, 'id_perfil_jornada');
    }

    // =========================================================================
    // VIGENCIA
    // =========================================================================

    /**
     * Parametro de jornada vigente en una fecha.
     *
     * Orden de busqueda: primero el de la empresa indicada; si no tiene, el general
     * (id_empresa NULL). Si tampoco existe, devuelve los valores legales de Colombia
     * para esa fecha (no se guarda en BD).
     */
    public static function vigenteEn($fecha = null, ?int $idEmpresa = null): self
    {
        $fecha = $fecha ? Carbon::parse($fecha)->toDateString() : now()->toDateString();

        $base = fn () => self::query()
            ->where('activo', true)
            ->where('vigente_desde', '<=', $fecha)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha))
            ->orderByDesc('vigente_desde');

        $parametro = null;

        if ($idEmpresa !== null) {
            $parametro = $base()->where('id_empresa', $idEmpresa)->first();
        }

        $parametro ??= $base()->whereNull('id_empresa')->first();

        return $parametro ?? self::valoresLegales($fecha);
    }

    /**
     * Parametro vigente hoy.
     */
    public static function vigente(?int $idEmpresa = null): self
    {
        return self::vigenteEn(now(), $idEmpresa);
    }

    /**
     * Valores legales de Colombia segun la fecha (Ley 2101 de 2021 y Ley 2466 de 2025).
     * Son solo un respaldo cuando la empresa no tiene parametros cargados.
     */
    public static function valoresLegales(string $fecha): self
    {
        $f = Carbon::parse($fecha);

        // Jornada semanal maxima: 47h (jul-2023), 46h (jul-2024), 44h (jul-2025), 42h (15-jul-2026).
        $semana = match (true) {
            $f->gte('2026-07-15') => 42,
            $f->gte('2025-07-15') => 44,
            $f->gte('2024-07-15') => 46,
            $f->gte('2023-07-15') => 47,
            default               => 48,
        };

        // Trabajo nocturno: desde las 19:00 a partir del 25-dic-2025 (antes 21:00).
        $nocturnoInicio = $f->gte('2025-12-25') ? '19:00' : '21:00';

        return new self([
            'horas_max_dia'                   => 8,
            'horas_max_semana'                => $semana,
            'horas_max_mes'                   => round($semana * 4.33),
            'horas_extra_max_dia'             => 2,
            'horas_extra_max_semana'          => 12,
            'descanso_min_entre_turnos_horas' => 8,
            'dias_descanso_min_semana'        => 1,
            'jornada_diurna_inicio'           => '06:00',
            'jornada_diurna_fin'              => $nocturnoInicio,
            'jornada_nocturna_inicio'         => $nocturnoInicio,
            'jornada_nocturna_fin'            => '06:00',
            'vigente_desde'                   => '2020-01-01',
        ]);
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /**
     * Inicio de la jornada nocturna en minutos del dia.
     */
    public function getNocturnoInicioMinutos(): int
    {
        return $this->horaAMinutos($this->jornada_nocturna_inicio ?? '19:00');
    }

    /**
     * Fin de la jornada nocturna en minutos del dia.
     */
    public function getNocturnoFinMinutos(): int
    {
        return $this->horaAMinutos($this->jornada_nocturna_fin ?? '06:00');
    }

    private function horaAMinutos(string $hora): int
    {
        $parts = explode(':', $hora);

        return ((int) $parts[0]) * 60 + ((int) ($parts[1] ?? 0));
    }
}
