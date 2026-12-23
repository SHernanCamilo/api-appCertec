<?php

declare(strict_types=1);

namespace App\Models\Control;

use App\Services\Control\SecretVault;
use Illuminate\Database\QueryException;

class EmpresaConfiguracion extends ModeloControl
{
    protected $table = 'empresa_configuraciones';

    protected $fillable = ['empresa_id', 'grupo', 'clave', 'cifrado'];
    // "valor" no es asignable en masa: el unico camino de escritura es guardar(), que cifra.

    // "valor" nunca se serializa por la ruta normal (el accesor descifraria): ver attributesToArray().
    protected $hidden = ['valor'];

    protected $casts = [
        'cifrado' => 'boolean',
    ];

    /** Bloquea la escritura directa en claro; el unico camino es guardar(). */
    public function setValorAttribute(mixed $valor): void
    {
        throw new \LogicException('Use EmpresaConfiguracion::guardar() para escribir valores.');
    }

    /** Ruta interna de escritura: el valor ya viene en formato de almacenamiento. */
    private function asignarValorAlmacenado(?string $almacenado): void
    {
        $this->attributes['valor'] = $almacenado;
    }

    /** Devuelve el valor descifrado cuando la fila está marcada como cifrada. */
    public function getValorAttribute(?string $valor): ?string
    {
        if ($valor === null || !$this->cifrado) {
            return $valor;
        }

        return SecretVault::instancia()->descifrar($valor);
    }

    /**
     * Crea o actualiza sin duplicar filas (tambien las globales, empresa_id NULL).
     * Unico camino para escribir "valor". Corre en transaccion y, si una carrera provoca
     * una clave duplicada, relee la fila ya existente y reintenta una vez.
     */
    public static function guardar(
        ?int $empresaId,
        string $grupo,
        string $clave,
        ?string $valor,
        bool $cifrado = false
    ): self {
        $almacenar = ($cifrado && $valor !== null) ? SecretVault::instancia()->cifrar($valor) : $valor;
        $intento = 0;
        while (true) {
            try {
                return (new static())->getConnection()->transaction(
                    static function () use ($empresaId, $grupo, $clave, $almacenar, $cifrado): self {
                        $consulta = static::query()->where('grupo', $grupo)->where('clave', $clave);
                        $empresaId === null
                            ? $consulta->whereNull('empresa_id')
                            : $consulta->where('empresa_id', $empresaId);
                        $fila = $consulta->first()
                            ?? new static(['empresa_id' => $empresaId, 'grupo' => $grupo, 'clave' => $clave]);
                        $fila->cifrado = $cifrado;
                        // El valor ya esta en formato de almacenamiento
                        $fila->asignarValorAlmacenado($almacenar);
                        $fila->save();
                        return $fila;
                    }
                );
            } catch (QueryException $e) {
                if ($intento++ >= 1 || !self::esClaveDuplicada($e)) {
                    throw $e;
                }
            }
        }
    }

    private static function esClaveDuplicada(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driver = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' && in_array($driver, [1062, 19], true);
    }

    /** El valor cifrado nunca se serializa (toArray, toJson y jsonSerialize pasan por aqui). */
    public function attributesToArray(): array
    {
        $datos = parent::attributesToArray(); // "valor" esta oculto: no se descifra
        if (array_key_exists('valor', $this->attributes)) {
            $datos['valor'] = $this->cifrado ? '[cifrado]' : $this->attributes['valor'];
        }

        return $datos;
    }
}