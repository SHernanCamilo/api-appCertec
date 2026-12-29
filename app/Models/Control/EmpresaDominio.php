<?php

declare(strict_types=1);

namespace App\Models\Control;

/**
 * Dominio de correo -> empresa y tenant de Microsoft (evolución de allowed_domains).
 */
class EmpresaDominio extends ModeloControl
{
    protected $table = 'empresa_dominios';

    protected $fillable = ['empresa_id', 'dominio', 'tenant_id', 'tenant_nombre', 'activo', 'permite_login', 'permite_odata', 'descripcion'];

    protected $casts = ['activo' => 'boolean', 'permite_login' => 'boolean', 'permite_odata' => 'boolean'];
}