<?php

namespace App\Models\Herramientas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HerrGpProyecto extends Model
{
    protected $table = 'herr_gp_proyectos';

    protected $fillable = [
        'id_empresa',
        'codigo',
        'nombre',
        'descripcion',
        'estado',
        'id_responsable',
        'fecha_inicio',
        'fecha_fin',
        'color',
        'id_creador',
    ];

    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
    ];

    public function tareas(): HasMany
    {
        return $this->hasMany(HerrGpTarea::class, 'id_proyecto');
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_responsable');
    }
}
