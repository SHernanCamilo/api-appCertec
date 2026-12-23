<?php

declare(strict_types=1);

namespace App\Models\Control;

use App\Casts\SecretoCifrado;

class EmpresaConexion extends ModeloControl
{
    protected $table = 'empresa_conexiones';

    protected $fillable = [
        'empresa_id', 'motor', 'host', 'puerto', 'base_datos', 'usuario', 'password',
        'charset', 'collation', 'estado', 'version_esquema', 'ultima_verificacion_at',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        // Datos de conexión cifrados en reposo
        'host' => SecretoCifrado::class,
        'base_datos' => SecretoCifrado::class,
        'usuario' => SecretoCifrado::class,
        'password' => SecretoCifrado::class,
        'puerto' => 'integer',
    ];

    /** Arreglo de conexión listo para config('database.connections.x'). */
    public function aConfiguracionLaravel(): array
    {
        return [
            'driver' => $this->motor,
            'host' => $this->host,
            'port' => $this->puerto,
            'database' => $this->base_datos,
            'username' => $this->usuario,
            'password' => $this->password,
            'charset' => $this->charset,
            'collation' => $this->collation,
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
        ];
    }
}