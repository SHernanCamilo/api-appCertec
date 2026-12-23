<?php

declare(strict_types=1);

namespace App\Models\Control;

/**
 * Última empresa usada por el usuario.
 */
class UsuarioContexto extends ModeloControl
{
    protected $table = 'usuario_contexto';

    protected $primaryKey = 'usuario_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['usuario_id', 'empresa_id', 'ultima_actualizacion'];

    protected $casts = ['ultima_actualizacion' => 'datetime'];
}