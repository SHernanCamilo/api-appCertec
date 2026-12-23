<?php

declare(strict_types=1);

namespace App\Models\Control;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Identidad única de una persona en toda la plataforma (ids preservados de users.id).
 */
class Usuario extends ModeloControl
{
    protected $table = 'usuarios';

    public $incrementing = false;

    protected $fillable = [
        'id', 'nombre', 'email', 'tipo_identificacion', 'numero_identificacion', 'telefono', 'cargo',
        'avatar', 'microsoft_id', 'tenant_id', 'auth_type', 'password', 'email_verified_at', 'estado',
        'es_superadmin',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'estado' => 'boolean',
        'es_superadmin' => 'boolean',
        'email_verified_at' => 'datetime',
    ];

    public function membresias(): HasMany
    {
        return $this->hasMany(UsuarioEmpresa::class, 'usuario_id');
    }

    public function mfa(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(UsuarioMfa::class, 'usuario_id');
    }

    public function rolesPlataforma(): BelongsToMany
    {
        return $this->belongsToMany(PlataformaRol::class, 'plataforma_usuario_roles', 'usuario_id', 'rol_id')->withTimestamps();
    }

    public function empresas(): BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'usuario_empresas', 'usuario_id', 'empresa_id')
            ->using(UsuarioEmpresa::class)
            ->withPivot(['activo', 'predeterminada']);
    }
}