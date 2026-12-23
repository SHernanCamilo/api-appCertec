<?php

declare(strict_types=1);

namespace App\Models\Inventory\Ropa;

use App\Models\Config\ConfigUnidadFuncional;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RopaMovimiento extends Model
{
    protected $table = 'inv_ropa_movimientos';

    protected $fillable = [
        'tipo',
        'id_prenda',
        'id_unidad_funcional',
        'id_sucursal',
        'id_sede',
        'cantidad',
        'fecha',
        'observacion',
        'id_usuario',
    ];

    protected $casts = [
        'id_prenda' => 'integer',
        'id_unidad_funcional' => 'integer',
        'id_sucursal' => 'integer',
        'id_sede' => 'integer',
        'cantidad' => 'integer',
        'fecha' => 'date',
        'id_usuario' => 'integer',
    ];

    public function prenda(): BelongsTo
    {
        return $this->belongsTo(RopaPrenda::class, 'id_prenda');
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(ConfigUnidadFuncional::class, 'id_unidad_funcional');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'id_sede');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }
}
