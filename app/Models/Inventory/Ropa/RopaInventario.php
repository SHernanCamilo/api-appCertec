<?php

declare(strict_types=1);

namespace App\Models\Inventory\Ropa;

use App\Models\Config\ConfigUnidadFuncional;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RopaInventario extends Model
{
    public const ESTADO_CERRADO = 1;
    public const ESTADO_BORRADOR = 2;
    public const ESTADO_CONFIRMADO = 3;

    protected $table = 'inv_ropa_inventarios';

    protected $fillable = [
        'consecutivo',
        'estado',
        'origen',
        'id_usuario',
        'id_sucursal',
        'id_sede',
        'id_unidad_funcional',
        'periodo',
        'fecha_corte',
        'comentario',
        'fecha_registro',
        'id_borrador',
    ];

    protected $hidden = [
        'cierre_unico',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $inventario) {
            $inventario->cierre_unico = $inventario->claveCierreUnico();
        });
    }

    protected $casts = [
        'consecutivo' => 'integer',
        'estado' => 'integer',
        'id_usuario' => 'integer',
        'id_sucursal' => 'integer',
        'id_sede' => 'integer',
        'id_unidad_funcional' => 'integer',
        'fecha_corte' => 'date',
        'fecha_registro' => 'datetime',
        'id_borrador' => 'integer',
    ];

    public function lineas(): HasMany
    {
        return $this->hasMany(RopaInventarioLinea::class, 'id_inventario');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class, 'id_sucursal');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'id_sede');
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(ConfigUnidadFuncional::class, 'id_unidad_funcional');
    }

    public function borrador(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id_borrador');
    }

    public function estaCerrado(): bool
    {
        return (int) $this->estado === self::ESTADO_CERRADO;
    }

    public function claveCierreUnico(): ?string
    {
        if (! $this->estaCerrado() || ! $this->id_unidad_funcional || ! $this->periodo) {
            return null;
        }

        return $this->id_unidad_funcional . '-' . $this->periodo;
    }

    public function estaAbierto(): bool
    {
        return (int) $this->estado === self::ESTADO_BORRADOR;
    }
}
