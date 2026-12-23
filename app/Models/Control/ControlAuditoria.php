<?php

declare(strict_types=1);

namespace App\Models\Control;

class ControlAuditoria extends ModeloControl
{
    public const UPDATED_AT = null;

    protected $table = 'control_auditoria';

    protected $fillable = ['user_id', 'accion', 'entidad', 'entidad_id', 'empresa_id', 'detalle', 'ip'];

    protected $casts = [
        'detalle' => 'array',
    ];
}