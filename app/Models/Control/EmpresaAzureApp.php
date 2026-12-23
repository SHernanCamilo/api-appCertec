<?php

declare(strict_types=1);

namespace App\Models\Control;

use App\Casts\SecretoCifrado;

class EmpresaAzureApp extends ModeloControl
{
    public const PROPOSITO_LOGIN = 'login';
    public const PROPOSITO_TENANT_SYNC = 'tenant_sync';
    public const PROPOSITO_ALMACENAMIENTO = 'almacenamiento';
    public const PROPOSITO_CORREO = 'correo';

    protected $table = 'empresa_azure_apps';

    protected $fillable = [
        'empresa_id', 'proposito', 'tenant_id', 'client_id', 'client_secret',
        'redirect_uri', 'extra', 'activo',
    ];

    protected $hidden = ['client_secret'];

    protected $casts = [
        'tenant_id' => SecretoCifrado::class,
        'client_id' => SecretoCifrado::class,
        'client_secret' => SecretoCifrado::class,
        'extra' => 'array',
        'activo' => 'boolean',
    ];
}