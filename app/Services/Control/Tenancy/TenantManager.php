<?php

declare(strict_types=1);

namespace App\Services\Control\Tenancy;

use App\Models\Control\EmpresaConexion;
use App\Models\Control\UsuarioEmpresa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decide a qué base de datos de empresa apunta la petición y cambia la conexión por defecto.
 *
 * Todo el código existente usa la conexión por defecto, así que al activar una empresa
 * cada consulta y cada escritura de esa petición va a la base de esa empresa.
 * La empresa 1 (Medilaser) usa la base original: activarla equivale a no cambiar nada.
 * Una empresa sin conexión propia en el control sigue en la base principal, como siempre.
 *
 * Con MULTIEMPRESA apagado no se hace nada.
 */
final class TenantManager
{
    private ?int $activa = null;

    /**
     * Configuración original del proceso, tomada una sola vez antes de cualquier cambio.
     * Es estática para que una instancia nueva (otra petición en el mismo proceso) no tome
     * como "original" una configuración ya cambiada por la petición anterior.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $conexionOriginal = null;

    private static ?string $prefijoCacheOriginal = null;

    public function __construct()
    {
        $nombre = (string) config('database.default');
        self::$conexionOriginal ??= (array) config("database.connections.$nombre");
        self::$prefijoCacheOriginal ??= (string) config('cache.prefix');
    }

    /** Solo para pruebas: olvida la configuración original memorizada del proceso. */
    public static function olvidarOriginal(): void
    {
        self::$conexionOriginal = null;
        self::$prefijoCacheOriginal = null;
    }

    public function habilitado(): bool
    {
        return (bool) config('control.multiempresa', false);
    }

    public function actual(): ?int
    {
        return $this->activa;
    }

    /**
     * Empresas a las que el usuario puede entrar, según el control.
     *
     * @return list<array{id: int, nombre: string, prefijo: string, predeterminada: bool, disponible: bool}>
     */
    public function empresasDe(int $usuarioId): array
    {
        $this->incorporarAccesosNuevos($usuarioId);

        $filas = UsuarioEmpresa::query()->with('empresa.conexion')
            ->where('usuario_id', $usuarioId)->where('activo', true)->orderBy('empresa_id')->get();

        $lista = [];
        foreach ($filas as $m) {
            $e = $m->empresa;
            if ($e === null || ! $e->estado) {
                continue;
            }
            $lista[] = [
                'id' => (int) $e->id,
                'nombre' => (string) $e->nombre,
                'prefijo' => (string) $e->prefijo,
                'predeterminada' => (bool) $m->predeterminada,
                // Sin conexión propia = sigue en la base principal; con conexión, solo si está activa
                'disponible' => $e->conexion === null || $e->conexion->estado === 'activa',
            ];
        }

        return $lista;
    }

    /** @var array<int, true> usuarios ya revisados en esta petición */
    private array $revisados = [];

    /**
     * Los usuarios y empresas que se asignan desde Organización > Usuarios quedan en seg_empresa_user
     * de la base principal. Aquí se copian al control los que falten (usuario y acceso), para que
     * ningún usuario nuevo quede fuera de la multiempresa. No quita nada: un acceso suspendido
     * o retirado desde el Administrador no se vuelve a crear porque se respeta la fila del control.
     */
    private function incorporarAccesosNuevos(int $usuarioId): void
    {
        if (isset($this->revisados[$usuarioId]) || ! config('control.incorporar_accesos', true)) {
            return;
        }
        $this->revisados[$usuarioId] = true;

        try {
            $principal = DB::connection('central');
            $enPrincipal = $principal->table('seg_empresa_user')->where('user_id', $usuarioId)
                ->distinct()->pluck('empresa_id')->map(fn ($i) => (int) $i)->all();
            if ($enPrincipal === []) {
                return;
            }
            $enControl = UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->pluck('empresa_id')->map(fn ($i) => (int) $i)->all();
            $existentes = \App\Models\Control\Empresa::query()->whereIn('id', $enPrincipal)->pluck('id')->map(fn ($i) => (int) $i)->all();
            $faltan = array_values(array_intersect(array_diff($enPrincipal, $enControl), $existentes));
            if ($faltan === []) {
                return;
            }

            if (! \App\Models\Control\Usuario::query()->whereKey($usuarioId)->exists()) {
                $u = $principal->table('users')->where('id', $usuarioId)->first();
                if ($u === null) {
                    return;
                }
                \App\Models\Control\Usuario::query()->create([
                    'id' => $usuarioId, 'nombre' => (string) $u->name, 'email' => mb_strtolower(trim((string) $u->email)),
                    'tipo_identificacion' => $u->tipo_identificacion, 'numero_identificacion' => $u->numero_identificacion,
                    'telefono' => $u->telefono, 'cargo' => $u->cargo, 'avatar' => $u->avatar, 'microsoft_id' => $u->microsoft_id,
                    'tenant_id' => $u->tenant_id, 'auth_type' => (string) $u->auth_type, 'password' => (string) $u->password,
                    'estado' => (bool) $u->estado, 'es_superadmin' => false,
                ]);
            }
            $tienePredeterminada = UsuarioEmpresa::query()->where('usuario_id', $usuarioId)->where('predeterminada', true)->exists();
            foreach ($faltan as $i => $empresaId) {
                UsuarioEmpresa::query()->create([
                    'usuario_id' => $usuarioId, 'empresa_id' => $empresaId, 'activo' => true,
                    'predeterminada' => ! $tienePredeterminada && $i === 0,
                ]);
            }
        } catch (Throwable $e) {
            // No impide entrar: el usuario sigue con los accesos que ya tenía en el control
            \Illuminate\Support\Facades\Log::warning('No se pudieron incorporar accesos nuevos al control', ['user_id' => $usuarioId, 'clase' => $e::class]);
        }
    }

    /**
     * Empresa a usar para el usuario. `null` = no hay nada que cambiar (usuario sin accesos en el control).
     * Con `$solicitada` se valida el acceso; sin ella se toma la predeterminada.
     *
     * @throws TenantException
     */
    public function resolver(int $usuarioId, ?int $solicitada = null): ?int
    {
        try {
            $empresas = $this->empresasDe($usuarioId);
        } catch (Throwable $e) {
            throw new TenantException('No se pudo verificar la empresa. Intenta de nuevo en unos minutos.', 'CONTROL_NO_DISPONIBLE', 503);
        }

        if ($solicitada !== null) {
            foreach ($empresas as $e) {
                if ($e['id'] === $solicitada) {
                    if (! $e['disponible']) {
                        throw new TenantException('La base de datos de esa empresa no está disponible por ahora.', 'EMPRESA_NO_DISPONIBLE', 403);
                    }

                    return $solicitada;
                }
            }
            throw new TenantException('No tienes acceso a esa empresa.', 'EMPRESA_NO_PERMITIDA', 403);
        }

        if ($empresas === []) {
            return null;
        }
        $disponibles = array_values(array_filter($empresas, fn (array $e): bool => $e['disponible']));
        if ($disponibles === []) {
            throw new TenantException('Ninguna de tus empresas está disponible por ahora.', 'EMPRESA_NO_DISPONIBLE', 403);
        }
        foreach ($disponibles as $e) {
            if ($e['predeterminada']) {
                return $e['id'];
            }
        }

        return $disponibles[0]['id'];
    }

    /** @throws TenantException */
    public function activar(int $empresaId): void
    {
        if ($this->activa === $empresaId) {
            return;
        }
        $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first();
        if ($c !== null && $c->estado !== 'activa') {
            throw new TenantException('La base de datos de esa empresa no está disponible por ahora.', 'EMPRESA_NO_DISPONIBLE', 403);
        }

        $nombre = (string) config('database.default');

        if ($c === null) {
            // Empresa todavía alojada en la base principal: misma conexión, pero su propia caché
            // (los permisos y el menú cacheados por usuario dependen de la empresa)
            $this->aplicarConexion($nombre, self::$conexionOriginal, self::$prefijoCacheOriginal . 'e' . $empresaId . '_');
            $this->activa = $empresaId;
            app(\App\Services\Control\ConfiguracionDesdeControl::class)->aplicarEmpresa($empresaId);

            return;
        }
        $destino = $c->aConfiguracionLaravel();
        $o = self::$conexionOriginal;
        $mismaBase = (string) ($o['host'] ?? '') === (string) $destino['host']
            && (string) ($o['port'] ?? '') === (string) $destino['port']
            && (string) ($o['database'] ?? '') === (string) $destino['database'];

        $nueva = $mismaBase ? $o : array_merge($o, [
            'host' => $destino['host'], 'port' => $destino['port'], 'database' => $destino['database'],
            'username' => $destino['username'], 'password' => $destino['password'],
        ]);
        $this->aplicarConexion($nombre, $nueva, $mismaBase ? (string) self::$prefijoCacheOriginal : self::$prefijoCacheOriginal . 'e' . $empresaId . '_');
        $this->activa = $empresaId;
        app(\App\Services\Control\ConfiguracionDesdeControl::class)->aplicarEmpresa($empresaId);
    }

    /**
     * Cambia la conexión y el prefijo de caché solo si son distintos de los actuales.
     * Reiniciar la conexión sin necesidad cortaría una transacción abierta y gastaría una reconexión.
     *
     * @param array<string, mixed> $conexion
     */
    private function aplicarConexion(string $nombre, array $conexion, string $prefijo): void
    {
        if (config("database.connections.$nombre") != $conexion) {
            config(["database.connections.$nombre" => $conexion]);
            DB::purge($nombre);
        }
        // La caché de cada empresa va separada; la empresa original conserva su prefijo (no se pierde lo ya guardado)
        if ((string) config('cache.prefix') !== $prefijo) {
            config(['cache.prefix' => $prefijo]);
            Cache::forgetDriver();
        }
    }

    /**
     * Datos de empresa para la respuesta de login, de /auth/me y del cambio de empresa.
     *
     * @return array{empresa_actual: array<string, mixed>|null, empresas_disponibles: list<array<string, mixed>>, requiere_seleccion: bool}
     */
    public function datosSesion(int $usuarioId, bool $pedirSeleccion = false): array
    {
        if (! $this->habilitado()) {
            return ['empresa_actual' => null, 'empresas_disponibles' => [], 'requiere_seleccion' => false];
        }
        try {
            $empresas = $this->empresasDe($usuarioId);
        } catch (Throwable) {
            $empresas = [];
        }
        $actual = null;
        foreach ($empresas as $e) {
            if ($e['id'] === $this->activa) {
                $actual = $e;
            }
        }
        $disponibles = array_values(array_filter($empresas, fn (array $e): bool => $e['disponible']));

        return [
            'empresa_actual' => $actual,
            'empresas_disponibles' => $empresas,
            'requiere_seleccion' => $pedirSeleccion && count($disponibles) > 1,
        ];
    }

    /** Vuelve a la base original (colas, pruebas, o código que corre varias empresas en un mismo proceso). */
    public function restaurar(): void
    {
        if (self::$conexionOriginal === null) {
            return;
        }
        $this->activa = null;
        $this->aplicarConexion((string) config('database.default'), self::$conexionOriginal, (string) self::$prefijoCacheOriginal);
        app(\App\Services\Control\ConfiguracionDesdeControl::class)->aplicarEmpresa(null);
    }

    /** Ejecuta `$fn` dentro de la empresa y deja todo como estaba. */
    public function ejecutar(int $empresaId, callable $fn): mixed
    {
        $previa = $this->activa;
        $this->activar($empresaId);
        try {
            return $fn();
        } finally {
            $previa === null ? $this->restaurar() : $this->activar($previa);
        }
    }
}