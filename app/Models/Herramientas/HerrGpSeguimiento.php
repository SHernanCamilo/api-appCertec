<?php

namespace App\Models\Herramientas;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HerrGpSeguimiento extends Model
{
    protected $table = 'herr_gp_seguimientos';

    protected $fillable = [
        'id_empresa',
        'id_tarea',
        'id_usuario',
        'tipo',
        'detalle',
        'proximo_en',
        'id_actividad',
    ];

    protected $casts = [
        'proximo_en' => 'date',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function tarea(): BelongsTo
    {
        return $this->belongsTo(HerrGpTarea::class, 'id_tarea');
    }
}
