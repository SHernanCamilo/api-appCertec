<?php

declare(strict_types=1);

namespace App\Models\Control;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class PlataformaRol extends ModeloControl
{
    protected $table = 'plataforma_roles';

    protected $fillable = ['nombre', 'descripcion', 'sistema', 'activo'];

    protected $casts = ['sistema' => 'boolean', 'activo' => 'boolean'];

    public function permisos(): BelongsToMany
    {
        return $this->belongsToMany(PlataformaPermiso::class, 'plataforma_rol_permisos', 'rol_id', 'permiso_id');
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(Usuario::class, 'plataforma_usuario_roles', 'rol_id', 'usuario_id');
    }
}