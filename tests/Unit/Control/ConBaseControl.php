<?php

declare(strict_types=1);

namespace Tests\Unit\Control;

use App\Services\Control\SecretVault;
use Illuminate\Support\Facades\DB;

/**
 * Prepara la conexión 'control' en SQLite en memoria y una clave de prueba.
 */
trait ConBaseControl
{
    protected function prepararBaseControl(): void
    {
        config(['database.connections.control' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('control');
        $this->artisan('migrate', [
            '--database' => 'control',
            '--path' => 'database/migrations/control',
        ])->run();

        config(['control.enc_key' => SecretVault::generarClave(), 'control.enc_key_previous' => null]);
        // Las pruebas usan un control en memoria: no se copian accesos desde la base real
        config(['control.incorporar_accesos' => false]);
        SecretVault::olvidarInstancia();
    }

    protected function tearDown(): void
    {
        SecretVault::olvidarInstancia();
        parent::tearDown();
    }
}