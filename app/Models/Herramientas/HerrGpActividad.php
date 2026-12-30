<?php

namespace App\Models\Herramientas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HerrGpActividad extends Model
{
    protected $table = 'herr_gp_actividades';

    protected $fillable = [
        'id_empresa',
        'id_proyecto',
        'id_tarea',
        'id_usuario',
        'tipo',
        'titulo',
        'detalle',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(HerrGpTarea::class, 'id_tarea');
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(HerrGpProyecto::class, 'id_proyecto');
    }
}
