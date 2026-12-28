<?php

declare(strict_types=1);

namespace App\Services\Control\Tenancy;

use App\Jobs\Control\PrepararBaseEmpresaJob;
use App\Models\Control\Empresa;
use App\Models\Control\EmpresaConexion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Estado y preparación de la base de datos propia de una empresa, desde el Administrador.
 *
 * La preparación ejecuta, en orden, los comandos de consola que ya existen:
 *   tenants:crear-estructura {empresa} --aplicar   (tablas de la base principal, sin datos)
 *   tenants:preparar {empresa} --aplicar           (vistas centrales y catálogo de seguridad)
 * Los dos son idempotentes: crean lo que falta y no borran ni reemplazan nada.
 */
final class EstructuraEmpresa
{
    /** Tablas que en la base de la empresa son vistas hacia la base principal (ver tenants:preparar). */
    public const VISTAS_CENTRALES = ['users', 'ent_empresas', 'seg_empresa_user', 'seg_usuario_contexto', 'allowed_domains', 'seg_modulos'];

    /** Tablas de la base principal que no se copian (ver tenants:crear-estructura). */
    private const EXCLUIDAS = ['cache', 'cache_locks'];

    private const CONEXION = 'tenant_estructura';

    private const MINUTOS_REGISTRO = 1440;

    public static function claveTrabajo(int $empresaId): string
    {
        return "control:estructura:{$empresaId}";
    }

    /** @return array<string, mixed> */
    public function estado(int $empresaId): array
    {
        [$empresa, $c] = $this->empresaConConexion($empresaId);
        $principal = (string) config('database.connections.central.database');
        $base = [
            'empresa_id' => $empresa->id,
            'base_datos' => $c->base_datos,
            'estado_conexion' => $c->estado,
            'es_principal' => (string) $c->base_datos === $principal,
            'mismo_servidor' => $this->mismoServidor((string) $c->host),
            'trabajo' => $this->trabajo($empresaId),
        ];
        if ($base['es_principal']) {
            return $base + ['conecta' => true, 'lista' => true];
        }

        try {
            $destino = $this->conectar($c);
            $tablas = $this->listar($destino, 'BASE TABLE');
            $vistas = $this->listar($destino, 'VIEW');
        } catch (Throwable $e) {
            return $base + ['conecta' => false, 'lista' => false, 'error' => 'No se pudo conectar a la base de la empresa.'];
        }

        $origen = DB::connection('central');
        $tablasPrincipal = array_values(array_diff(
            $this->listar($origen, 'BASE TABLE'),
            self::VISTAS_CENTRALES,
            self::EXCLUIDAS
        ));
        $faltanTablas = array_values(array_diff($tablasPrincipal, $tablas));
        $faltanVistas = array_values(array_diff(self::VISTAS_CENTRALES, $vistas));

        $migracionesEmpresa = in_array('migrations', $tablas, true) ? (int) $destino->table('migrations')->count() : 0;
        $pendientes = 0;
        if ($migracionesEmpresa > 0) {
            $registradas = $destino->table('migrations')->pluck('migration')->all();
            $pendientes = $origen->table('migrations')->whereNotIn('migration', $registradas)->count();
        }

        // Super administradores de la plataforma y cuántos tienen ya el rol administrador en la base de la empresa
        $supers = \App\Models\Control\Usuario::query()->where('es_superadmin', true)->where('estado', true)->pluck('id')->all();
        $conRol = in_array('seg_rol_user', $tablas, true) && $supers !== []
            ? (int) $destino->table('seg_rol_user as ru')->join('seg_roles_custom as r', 'r.id', '=', 'ru.rol_id')
                ->where('r.es_admin', 1)->whereIn('ru.user_id', $supers)->distinct()->count('ru.user_id')
            : 0;

        return $base + [
            'conecta' => true,
            'superadmins' => count($supers),
            'superadmins_con_rol' => $conRol,
            'tablas' => count($tablas),
            'vistas' => count($vistas),
            'tablas_principal' => count($tablasPrincipal),
            'faltan_tablas' => count($faltanTablas),
            'faltan_vistas' => $faltanVistas,
            'migraciones_registradas' => $migracionesEmpresa,
            'migraciones_pendientes' => $pendientes,
            // Lista: tablas y vistas completas y todos los super administradores con rol en la empresa
            'lista' => $faltanTablas === [] && $faltanVistas === [] && $conRol >= count($supers),
        ];
    }

    /**
     * Pone en marcha la preparación. Con la cola activa se ejecuta en segundo plano;
     * con CONTROL_ESTRUCTURA_EN_COLA=false se ejecuta dentro de la petición.
     *
     * @return array<string, mixed>
     */
    public function solicitar(int $empresaId, int $actorId): array
    {
        [, $c] = $this->empresaConConexion($empresaId);
        if ((string) $c->base_datos === (string) config('database.connections.central.database')) {
            throw new InvalidArgumentException('Esta empresa usa la base principal: no hay nada que preparar.');
        }
        if ($c->estado === 'inactiva') {
            throw new InvalidArgumentException('La conexión está inactiva. Cámbiela a Mantenimiento para prepararla.');
        }
        if (! $this->mismoServidor((string) $c->host)) {
            throw new InvalidArgumentException('La base de la empresa está en otro servidor. Las vistas centrales exigen el mismo servidor que la base principal.');
        }
        $actual = $this->trabajo($empresaId);
        if ($actual !== null && in_array($actual['estado'], ['en_cola', 'ejecutando'], true)) {
            throw new InvalidArgumentException('Ya hay una preparación en curso para esta empresa.');
        }

        $this->registrar($empresaId, ['estado' => 'en_cola', 'solicitado_por' => $actorId, 'solicitado_at' => now()->toIso8601String()]);

        if ((bool) config('control.estructura_en_cola', true)) {
            PrepararBaseEmpresaJob::dispatch($empresaId, $actorId);
        } else {
            @set_time_limit(0);
            (new PrepararBaseEmpresaJob($empresaId, $actorId))->handle(app(\App\Services\Control\EmpresaConfigService::class));
        }

        return $this->trabajo($empresaId) ?? [];
    }

    /** @return array<string, mixed>|null */
    public function trabajo(int $empresaId): ?array
    {
        $v = Cache::store($this->almacen())->get(self::claveTrabajo($empresaId));

        return is_array($v) ? $v : null;
    }

    /** @param array<string, mixed> $datos */
    public function registrar(int $empresaId, array $datos): void
    {
        $previo = $this->trabajo($empresaId) ?? [];
        Cache::store($this->almacen())->put(self::claveTrabajo($empresaId), array_merge($previo, $datos), now()->addMinutes(self::MINUTOS_REGISTRO));
    }

    /** @return array{0: Empresa, 1: EmpresaConexion} */
    private function empresaConConexion(int $empresaId): array
    {
        $empresa = Empresa::query()->findOrFail($empresaId);
        $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first();
        if ($c === null) {
            throw new InvalidArgumentException('Registre y guarde primero la conexión de la base de datos.');
        }

        return [$empresa, $c];
    }

    private function conectar(EmpresaConexion $c): \Illuminate\Database\Connection
    {
        Config::set('database.connections.' . self::CONEXION, $c->aConfiguracionLaravel());
        DB::purge(self::CONEXION);
        $con = DB::connection(self::CONEXION);
        $con->select('SELECT 1');

        return $con;
    }

    /** @return list<string> */
    private function listar(\Illuminate\Database\Connection $con, string $tipo): array
    {
        return array_map(
            static fn ($r): string => (string) $r->n,
            $con->select('SELECT TABLE_NAME n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$tipo])
        );
    }

    private function mismoServidor(string $host): bool
    {
        $n = static fn (string $h): string => strtolower(str_replace('localhost', '127.0.0.1', trim($h)));

        return $n($host) === $n((string) config('database.connections.central.host'));
    }

    /** Almacén de caché por defecto: el trabajo en cola lleva la misma empresa activa que la petición que lo lanzó. */
    private function almacen(): ?string
    {
        return null;
    }
}
