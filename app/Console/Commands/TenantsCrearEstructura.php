<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Control\Empresa;
use App\Models\Control\EmpresaConexion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Crea en la base de una empresa las mismas tablas de la base principal, sin datos.
 *
 * Pensado para cPanel/GoDaddy, donde la base y su usuario se crean desde el panel: el comando
 * no ejecuta CREATE DATABASE, solo crea las tablas dentro de la base ya creada.
 *
 *  - Copia la definición exacta de cada tabla (SHOW CREATE TABLE) de la base principal.
 *  - No copia las tablas centrales (usuarios, empresas, accesos): en la base de la empresa
 *    las reemplazan las vistas de `tenants:preparar`. Tampoco la caché.
 *  - Quita las claves foráneas hacia esas tablas centrales.
 *  - Copia el registro de migraciones para que `migrate` continúe desde el mismo punto.
 *  - Simulación por defecto; nunca borra ni reemplaza tablas que ya existan.
 *
 *   php artisan tenants:crear-estructura 6            (muestra qué haría)
 *   php artisan tenants:crear-estructura 6 --aplicar
 */
class TenantsCrearEstructura extends Command
{
    protected $signature = 'tenants:crear-estructura {empresa : Id de la empresa}
        {--aplicar : Crea las tablas (sin esta opción solo muestra el plan)}
        {--confirmado : No pregunta en producción (lo usa el Administrador, que ya pidió la confirmación)}';

    protected $description = 'Crea en la base de una empresa las tablas de la base principal, sin datos';

    private const CENTRALES = ['users', 'ent_empresas', 'seg_empresa_user', 'seg_usuario_contexto', 'allowed_domains', 'seg_modulos'];

    private const EXCLUIDAS = ['cache', 'cache_locks'];

    private const CONEXION = 'tenant_destino';

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $empresaId = (int) $this->argument('empresa');

        if ($aplicar && app()->environment('production') && ! $this->option('confirmado') && ! $this->confirm('Entorno production: ¿crear las tablas en la base de la empresa?')) {
            $this->warn('Cancelado. No se cambió nada.');

            return self::FAILURE;
        }

        $empresa = Empresa::query()->find($empresaId);
        $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first();
        if ($empresa === null || $c === null) {
            $this->error('La empresa no existe o no tiene conexión registrada. Regístrela en el Administrador › Empresas › Base de datos.');

            return self::FAILURE;
        }

        $principal = (string) config('database.connections.central.database');
        if ((string) $c->base_datos === $principal) {
            $this->error('La empresa apunta a la base principal: no se crean tablas ahí.');

            return self::FAILURE;
        }

        Config::set('database.connections.' . self::CONEXION, $c->aConfiguracionLaravel());
        try {
            $destino = DB::connection(self::CONEXION);
            $destino->select('SELECT 1');
        } catch (Throwable $e) {
            $this->error('No se pudo conectar a la base de la empresa (' . $e::class . '). Revise que exista y que el usuario tenga permisos.');

            return self::FAILURE;
        }

        $origen = DB::connection('central');
        $tablasOrigen = array_map(fn ($r) => (string) $r->n, $origen->select(
            "SELECT TABLE_NAME n FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [$principal]
        ));
        $tablasOrigen = array_values(array_diff($tablasOrigen, self::CENTRALES, self::EXCLUIDAS));
        $existentes = array_map(fn ($r) => (string) $r->n, $destino->select(
            'SELECT TABLE_NAME n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        ));
        $faltan = array_values(array_diff($tablasOrigen, $existentes));

        $this->info(($aplicar ? 'APLICANDO' : 'SIMULACIÓN') . " · {$empresa->nombre} (#{$empresaId})");
        $this->line('Tablas en la base principal: ' . count($tablasOrigen) . ' · ya existen: ' . (count($tablasOrigen) - count($faltan)) . ' · por crear: ' . count($faltan));

        if (! $aplicar) {
            $this->line($faltan === [] ? 'No hay tablas por crear.' : 'Simulación terminada. Use --aplicar para crearlas.');

            return self::SUCCESS;
        }

        $creadas = 0;
        $errores = [];
        $destino->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach ($faltan as $t) {
                try {
                    $fila = (array) $origen->selectOne('SHOW CREATE TABLE `' . str_replace('`', '', $t) . '`');
                    $sql = (string) ($fila['Create Table'] ?? array_values($fila)[1] ?? '');
                    // Sin el contador de autoincremento de la base principal
                    $sql = (string) preg_replace('/\sAUTO_INCREMENT=\d+/', '', $sql);
                    $destino->statement($sql);
                    $creadas++;
                } catch (Throwable $e) {
                    $errores[] = $t . ' (' . $e::class . ')';
                }
            }

            // Claves foráneas hacia tablas centrales: pasan a ser solo índices
            $in = implode(',', array_fill(0, count(self::CENTRALES), '?'));
            $fks = $destino->select(
                "SELECT TABLE_NAME t, CONSTRAINT_NAME c FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ($in)",
                self::CENTRALES
            );
            foreach ($fks as $fk) {
                $destino->statement('ALTER TABLE `' . str_replace('`', '', (string) $fk->t) . '` DROP FOREIGN KEY `' . str_replace('`', '', (string) $fk->c) . '`');
            }
        } finally {
            $destino->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Registro de migraciones: la base nueva queda en el mismo punto que la principal
        $migraciones = 0;
        if (in_array('migrations', $faltan, true) || (int) $destino->table('migrations')->count() === 0) {
            foreach ($origen->table('migrations')->orderBy('id')->get(['migration', 'batch']) as $m) {
                $destino->table('migrations')->insert(['migration' => $m->migration, 'batch' => $m->batch]);
                $migraciones++;
            }
        }

        $this->line("Tablas creadas: {$creadas} · claves foráneas a tablas centrales quitadas: " . count($fks ?? []) . " · migraciones registradas: {$migraciones}");
        foreach ($errores as $e) {
            $this->error('No se pudo crear: ' . $e);
        }
        $this->line('Siguiente paso: php artisan tenants:preparar ' . $empresaId . ' --aplicar');

        return $errores === [] ? self::SUCCESS : self::FAILURE;
    }
}
