<?php

namespace App\Models\Herramientas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class HerrGpTarea extends Model
{
    protected $table = 'herr_gp_tareas';

    protected $fillable = [
        'id_empresa',
        'id_proyecto',
        'id_tarea_padre',
        'codigo',
        'titulo',
        'descripcion',
        'estado',
        'prioridad',
        'id_asignado',
        'id_creador',
        'fecha_inicio',
        'fecha_vencimiento',
        'estimacion_horas',
        'progreso',
        'completada_en',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_vencimiento' => 'date',
        'estimacion_horas' => 'float',
        'progreso' => 'integer',
        'completada_en' => 'datetime',
    ];

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(HerrGpProyecto::class, 'id_proyecto');
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_tarea_padre');
    }

    public function subtareas(): HasMany
    {
        return $this->hasMany(self::class, 'id_tarea_padre');
    }

    public function actividades(): HasMany
    {
        return $this->hasMany(HerrGpActividad::class, 'id_tarea');
    }

    public function seguimientos(): HasMany
    {
        return $this->hasMany(HerrGpSeguimiento::class, 'id_tarea');
    }

    /** El último seguimiento fija la fecha del próximo; sin fecha, no hay compromiso pendiente. */
    public function ultimoSeguimiento(): HasOne
    {
        return $this->hasOne(HerrGpSeguimiento::class, 'id_tarea')->latestOfMany();
    }

    /** Personas a cargo, en el orden en que se agregaron. id_asignado guarda la primera. */
    public function responsables(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'herr_gp_tarea_responsables', 'id_tarea', 'id_usuario')
            ->orderBy('herr_gp_tarea_responsables.id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_creador');
    }
}
