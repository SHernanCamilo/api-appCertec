<?php

declare(strict_types=1);

use App\Services\Control\SecretVault;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cifra los datos de conexión y de las apps de Azure en reposo (host, base, usuario, tenant, client id).
 * Amplía las columnas (el texto cifrado es más largo) y cifra las filas existentes.
 * Solo se cifran los valores que aún no llevan el prefijo "v1:".
 */
return new class extends Migration
{
    protected $connection = 'control';

    private const COLUMNAS = [
        'empresa_conexiones' => ['host', 'base_datos', 'usuario'],
        'empresa_azure_apps' => ['tenant_id', 'client_id'],
    ];

    public function up(): void
    {
        $con = DB::connection('control');
        if (in_array($con->getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::COLUMNAS as $tabla => $columnas) {
                foreach ($columnas as $c) {
                    $con->statement("ALTER TABLE `$tabla` MODIFY `$c` TEXT NULL");
                }
            }
        }

        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($con->table($tabla)->get() as $fila) {
                $cambios = [];
                foreach ($columnas as $c) {
                    $valor = $fila->{$c};
                    if ($valor !== null && $valor !== '' && ! str_starts_with((string) $valor, 'v1:')) {
                        // El vault se crea solo si hay algo que cifrar (en bases vacías no hace falta la llave)
                        $cambios[$c] = SecretVault::instancia()->cifrar((string) $valor);
                    }
                }
                if ($cambios !== []) {
                    $con->table($tabla)->where('id', $fila->id)->update($cambios);
                }
            }
        }
    }

    public function down(): void
    {
        $con = DB::connection('control');
        foreach (self::COLUMNAS as $tabla => $columnas) {
            foreach ($con->table($tabla)->get() as $fila) {
                $cambios = [];
                foreach ($columnas as $c) {
                    $valor = $fila->{$c};
                    if ($valor !== null && str_starts_with((string) $valor, 'v1:')) {
                        $cambios[$c] = SecretVault::instancia()->descifrar((string) $valor);
                    }
                }
                if ($cambios !== []) {
                    $con->table($tabla)->where('id', $fila->id)->update($cambios);
                }
            }
        }
        // Las columnas se dejan en TEXT: reducirlas podría truncar datos.
    }
};