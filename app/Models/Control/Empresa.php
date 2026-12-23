<?php

declare(strict_types=1);

namespace App\Models\Control;

use Illuminate\Database\Eloquent\Relations\HasOne;

class Empresa extends ModeloControl
{
    protected $table = 'empresas';

    public $incrementing = true;

    protected $fillable = ['id', 'nombre', 'prefijo', 'nit', 'estado'];

    protected $casts = [
        'estado' => 'boolean',
    ];

    public function conexion(): HasOne
    {
        return $this->hasOne(EmpresaConexion::class, 'empresa_id');
    }
}
