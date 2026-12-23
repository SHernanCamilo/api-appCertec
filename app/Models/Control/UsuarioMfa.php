<?php

declare(strict_types=1);

namespace App\Models\Control;

use App\Casts\SecretoCifrado;

/**
 * Verificación en dos pasos de un usuario del panel Administrador.
 */
class UsuarioMfa extends ModeloControl
{
    protected $table = 'usuario_mfa';

    protected $primaryKey = 'usuario_id';

    public $incrementing = false;

    protected $fillable = [
        'usuario_id', 'secreto', 'confirmado_at', 'ultimo_paso', 'codigos_respaldo',
        'intentos_fallidos', 'bloqueado_hasta', 'ultimo_uso_at',
    ];

    protected $hidden = ['secreto', 'codigos_respaldo'];

    protected $casts = [
        'secreto' => SecretoCifrado::class,
        'codigos_respaldo' => 'array',
        'confirmado_at' => 'datetime',
        'bloqueado_hasta' => 'datetime',
        'ultimo_uso_at' => 'datetime',
        'ultimo_paso' => 'integer',
        'intentos_fallidos' => 'integer',
    ];

    public function confirmado(): bool
    {
        return $this->confirmado_at !== null;
    }
}
