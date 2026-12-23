<?php

declare(strict_types=1);

namespace App\Models\Control;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Membresía: a qué empresas puede entrar un usuario.
 */
class UsuarioEmpresa extends Pivot
{
    protected $table = 'usuario_empresas';

    public $incrementing = true;

    protected $guarded = [];

    protected $casts = [
        'activo' => 'boolean',
        'predeterminada' => 'boolean',
    ];

    public function getConnectionName(): ?string
    {
        return (string) config('control.conexion', 'control');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }
}