<?php

declare(strict_types=1);

namespace App\Models\Accounting\FichasTecnicas;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Validación de una ficha por la agremiación mediante enlace público.
 *
 * Solo se persiste el hash sha256 del token; el token en claro viaja
 * únicamente en el correo. Una ficha tiene a lo sumo un enlace activo
 * (sin usar y sin vencer): emitir uno nuevo invalida los anteriores.
 *
 * @property int                             $id
 * @property int                             $id_ficha
 * @property int                             $id_agremiacion
 * @property string                          $correo_destino
 * @property string                          $token_hash
 * @property \Illuminate\Support\Carbon      $expira_en
 * @property \Illuminate\Support\Carbon|null $usado_en
 * @property string|null                     $decision        aceptada|rechazada
 * @property string|null                     $nombre_validador
 * @property string|null                     $documento_validador
 * @property string|null                     $observacion
 * @property string|null                     $ip
 * @property string|null                     $user_agent
 * @property int|null                        $enviado_por
 * @property int                             $reenvios
 */
class FichValidacionAgremiacion extends Model
{
    public const DECISION_ACEPTADA  = 'aceptada';
    public const DECISION_RECHAZADA = 'rechazada';

    public const ESTADO_PENDIENTE = 'pendiente';
    public const ESTADO_USADO     = 'usado';
    public const ESTADO_EXPIRADO  = 'expirado';

    protected $table = 'fich_validaciones_agremiacion';

    protected $fillable = [
        'id_ficha',
        'id_agremiacion',
        'correo_destino',
        'token_hash',
        'expira_en',
        'usado_en',
        'decision',
        'nombre_validador',
        'documento_validador',
        'observacion',
        'ip',
        'user_agent',
        'enviado_por',
        'reenvios',
    ];

    /** El hash nunca se serializa hacia la API. */
    protected $hidden = ['token_hash', 'ip', 'user_agent'];

    protected $casts = [
        'expira_en' => 'datetime',
        'usado_en'  => 'datetime',
        'reenvios'  => 'integer',
    ];

    public function ficha(): BelongsTo
    {
        return $this->belongsTo(FichFicha::class, 'id_ficha');
    }

    public function agremiacion(): BelongsTo
    {
        return $this->belongsTo(FichAgremiacion::class, 'id_agremiacion');
    }

    public static function hashDe(string $token): string
    {
        return hash('sha256', $token);
    }

    /** pendiente | usado | expirado (un enlace invalidado por un reenvío figura como expirado). */
    public function estadoEnlace(): string
    {
        if ($this->usado_en !== null) {
            return self::ESTADO_USADO;
        }

        return $this->expira_en->isPast() ? self::ESTADO_EXPIRADO : self::ESTADO_PENDIENTE;
    }

    public function estaVigente(): bool
    {
        return $this->estadoEnlace() === self::ESTADO_PENDIENTE;
    }

    /** Enlaces sin usar y sin vencer. */
    public function scopeActivas(Builder $query): Builder
    {
        return $query->whereNull('usado_en')->where('expira_en', '>', now());
    }
}
