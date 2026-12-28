<?php

declare(strict_types=1);

namespace App\Services\Control;

use App\Models\Control\ControlAuditoria;
use App\Models\Control\EmpresaAzureApp;
use App\Models\Control\EmpresaConexion;
use App\Models\Control\EmpresaConfiguracion;
use Throwable;

/**
 * Lectura y escritura de la configuración por empresa guardada en la base de control.
 *
 * Nota: guarda una memo interna por instancia. Si el servicio se registra como singleton
 * (por ejemplo en workers de larga vida) hay que llamar olvidar() en cada petición, y
 * rotar claves de cifrado exige además SecretVault::olvidarInstancia() o reiniciar los workers.
 */
final class EmpresaConfigService
{
    /** Patrones que marcan una clave como secreta si aparecen en cualquier parte del nombre. */
    private const PATRONES_SUBCADENA = [
        'password', 'passwd', 'secret', 'token', 'clave', 'contrase', 'key', 'credential',
        'credencial', 'bearer', 'connection', 'signature', 'cookie', 'private', 'passphrase', 'authorization',
    ];

    /**
     * Patrones cortos: solo coinciden como prefijo de una palabra del nombre
     * (separada por "_", "-" o mayúsculas), para no afectar a host, item, grupo, etc.
     */
    private const PATRONES_PALABRA = [
        'pwd', 'psw', 'pass', 'sas', 'sig', 'jwt', 'otp', 'cert', 'auth', 'api', 'dsn',
        'pfx', 'p12', 'llave',
    ];

    /** @var array<string, mixed> */
    private array $memo = [];

    public function conexion(int $empresaId): ?array
    {
        return $this->recordar("conexion:$empresaId", function () use ($empresaId) {
            $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first();

            return ($c === null || $c->estado === 'inactiva') ? null : $c->aConfiguracionLaravel();
        });
    }

    public function azureApp(int $empresaId, string $proposito): ?array
    {
        return $this->recordar("azure:$empresaId:$proposito", function () use ($empresaId, $proposito) {
            $a = EmpresaAzureApp::query()
                ->where('empresa_id', $empresaId)
                ->where('proposito', $proposito)
                ->first();

            if ($a === null || !$a->activo) {
                return null;
            }

            return [
                'tenant_id' => $a->tenant_id,
                'client_id' => $a->client_id,
                'client_secret' => $a->client_secret,
                'redirect_uri' => $a->redirect_uri,
                'extra' => $a->extra,
            ];
        });
    }

    /**
     * Valor de configuración. Con empresa: primero su fila y, si no existe, la global.
     */
    public function valor(string $grupo, string $clave, ?int $empresaId = null, mixed $default = null): mixed
    {
        $k = 'valor:' . ($empresaId ?? 'global') . ":$grupo:$clave";

        if (!array_key_exists($k, $this->memo)) {
            $fila = null;

            if ($empresaId !== null) {
                $fila = EmpresaConfiguracion::query()
                    ->where('empresa_id', $empresaId)->where('grupo', $grupo)->where('clave', $clave)->first();
            }

            $fila ??= EmpresaConfiguracion::query()
                ->whereNull('empresa_id')->where('grupo', $grupo)->where('clave', $clave)->first();

            $this->memo[$k] = $fila === null ? ['hallado' => false] : ['hallado' => true, 'valor' => $fila->valor];
        }

        $r = $this->memo[$k];

        return ($r['hallado'] && $r['valor'] !== null) ? $r['valor'] : $default;
    }

    public function olvidar(): void
    {
        $this->memo = [];
    }

    /**
     * Crea o actualiza la conexión de la empresa.
     * Para cambiar la contraseña hay que enviar un valor no vacío: si "password" no viene,
     * es null o es cadena vacía se conserva la anterior.
     */
    public function guardarConexion(int $empresaId, array $datos): EmpresaConexion
    {
        $datos = array_intersect_key($datos, array_flip([
            'motor', 'host', 'puerto', 'base_datos', 'usuario', 'password',
            'charset', 'collation', 'estado', 'version_esquema',
        ]));

        if (array_key_exists('password', $datos) && ($datos['password'] === null || $datos['password'] === '')) {
            unset($datos['password']);
        }

        $c = EmpresaConexion::query()->where('empresa_id', $empresaId)->first()
            ?? new EmpresaConexion(['empresa_id' => $empresaId]);
        $c->fill($datos)->save();
        $c->refresh(); // valores reales (defaults de BD) para la auditoría
        $this->olvidar();

        // Host, base y usuario van cifrados en reposo: tampoco se copian a la auditoría
        $this->auditar('guardar_conexion', 'empresa_conexion', (int) $c->id, $empresaId, [
            'estado' => $c->estado,
        ]);

        return $c;
    }

    /**
     * Crea o actualiza la app de Azure de la empresa para un propósito.
     * Para cambiar el secreto hay que enviar un valor no vacío: si "client_secret" no viene,
     * es null o es cadena vacía se conserva el anterior.
     */
    public function guardarAzureApp(int $empresaId, string $proposito, array $datos): EmpresaAzureApp
    {
        $datos = array_intersect_key($datos, array_flip([
            'tenant_id', 'client_id', 'client_secret', 'redirect_uri', 'extra', 'activo',
        ]));

        if (array_key_exists('client_secret', $datos) && ($datos['client_secret'] === null || $datos['client_secret'] === '')) {
            unset($datos['client_secret']);
        }

        $a = EmpresaAzureApp::query()->where('empresa_id', $empresaId)->where('proposito', $proposito)->first()
            ?? new EmpresaAzureApp(['empresa_id' => $empresaId, 'proposito' => $proposito]);
        $a->fill($datos)->save();
        $a->refresh(); // valores reales (activo por defecto) para la auditoría
        $this->olvidar();

        $this->auditar('guardar_azure_app', 'empresa_azure_app', (int) $a->id, $empresaId, [
            'proposito' => $proposito,
            'activo' => $a->activo,
        ]);

        return $a;
    }

    /**
     * Copia la aplicación de Azure de una empresa a otra (mismo propósito), secreto incluido.
     * El secreto se lee y se vuelve a cifrar en el servidor: nunca sale hacia el navegador.
     */
    public function copiarAzureApp(int $desdeEmpresaId, int $haciaEmpresaId, string $proposito): EmpresaAzureApp
    {
        if ($desdeEmpresaId === $haciaEmpresaId) {
            throw new \InvalidArgumentException('Elija una empresa distinta como origen.');
        }
        $origen = EmpresaAzureApp::query()->where('empresa_id', $desdeEmpresaId)->where('proposito', $proposito)->first();
        if ($origen === null || $origen->client_id === null || $origen->client_id === '') {
            throw new \InvalidArgumentException('La empresa de origen no tiene configurada esa aplicación.');
        }

        $copia = $this->guardarAzureApp($haciaEmpresaId, $proposito, [
            'tenant_id' => $origen->tenant_id,
            'client_id' => $origen->client_id,
            'client_secret' => $origen->client_secret,
            'redirect_uri' => $origen->redirect_uri,
            'extra' => $origen->extra,
            'activo' => true,
        ]);
        $this->auditar('copiar_azure_app', 'empresa_azure_app', (int) $copia->id, $haciaEmpresaId, [
            'proposito' => $proposito,
            'desde_empresa' => $desdeEmpresaId,
        ]);

        return $copia;
    }

    /**
     * Empresas que tienen configurada una aplicación de Azure de ese propósito (origen para copiar).
     *
     * @return list<array{id: int, nombre: string}>
     */
    public function empresasConAzureApp(string $proposito, ?int $excepto = null): array
    {
        return EmpresaAzureApp::query()
            ->join('empresas as e', 'e.id', '=', 'empresa_azure_apps.empresa_id')
            ->where('empresa_azure_apps.proposito', $proposito)
            ->where('empresa_azure_apps.activo', true)
            ->whereNotNull('empresa_azure_apps.client_id')
            ->when($excepto !== null, fn ($q) => $q->where('e.id', '!=', $excepto))
            ->orderBy('e.nombre')
            ->get(['e.id', 'e.nombre'])
            ->map(fn ($r): array => ['id' => (int) $r->id, 'nombre' => (string) $r->nombre])
            ->values()->all();
    }

    public function guardarConfiguracion(
        ?int $empresaId,
        string $grupo,
        string $clave,
        ?string $valor,
        bool $cifrado = false
    ): EmpresaConfiguracion {
        $fila = EmpresaConfiguracion::guardar($empresaId, $grupo, $clave, $valor, $cifrado);
        $this->olvidar();

        // El nombre de la clave de configuración se audita como "item" (la sanitización omite "clave")
        $this->auditar('guardar_configuracion', 'empresa_configuracion', (int) $fila->id, $empresaId, [
            'grupo' => $grupo,
            'item' => $clave,
            'cifrado' => $cifrado,
        ]);

        return $fila;
    }

    public function auditar(string $accion, string $entidad, ?int $entidadId, ?int $empresaId, array $detalle = []): void
    {
        $userId = null;
        try {
            $id = auth()->id();
            $userId = $id === null ? null : (int) $id;
        } catch (Throwable) {
            // sin sesión o sin guard configurado
        }

        $ip = null;
        try {
            $ip = app()->bound('request') ? request()->ip() : null;
        } catch (Throwable) {
            // La IP es un dato accesorio: en consola o colas request() puede fallar,
            // y eso no debe impedir registrar la auditoría (queda null).
        }

        ControlAuditoria::query()->create([
            'user_id' => $userId,
            'accion' => $accion,
            'entidad' => $entidad,
            'entidad_id' => $entidadId,
            'empresa_id' => $empresaId,
            'detalle' => $this->sanitizar($detalle),
            'ip' => $ip,
        ]);
    }

    /**
     * Reemplaza por '[omitido]' toda clave de aspecto secreto, a cualquier profundidad,
     * y enmascara credenciales embebidas en URLs y cadenas parecidas a tokens en los valores.
     */
    private function sanitizar(array $datos): array
    {
        foreach ($datos as $k => $v) {
            if ($this->esClaveSecreta((string) $k)) {
                $datos[$k] = '[omitido]';
            } elseif (is_array($v)) {
                $datos[$k] = $this->sanitizar($v);
            } elseif (is_string($v)) {
                $datos[$k] = $this->sanitizarTexto($v);
            }
        }

        return $datos;
    }

    private function esClaveSecreta(string $clave): bool
    {
        $nombre = mb_strtolower($clave);
        foreach (self::PATRONES_SUBCADENA as $p) {
            if (str_contains($nombre, $p)) {
                return true;
            }
        }
        $palabras = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])/', $clave, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($palabras as $palabra) {
            $palabra = strtolower($palabra);
            foreach (self::PATRONES_PALABRA as $p) {
                if (str_starts_with($palabra, $p)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function sanitizarTexto(string $texto): string
    {
        // scheme://usuario:clave@host -> scheme://***:***@host
        $texto = preg_replace('#([a-z][a-z0-9+.\-]*://)[^\s/:@]+:[^\s/@]+@#i', '$1***:***@', $texto) ?? $texto;
        // password=abc; pwd=abc; token=abc; sig=abc ... -> clave=***
        $texto = preg_replace('/(password|pwd|passwd|pass|secret|sig|signature|token|key)\s*=\s*[^;&\s]+/i', '$1=***', $texto) ?? $texto;
        // Cadenas largas hex/base64 sin espacios (>= 32) parecen tokens
        return preg_replace('#(?<![A-Za-z0-9+/=_\-])[A-Za-z0-9+/=_\-]{32,}(?![A-Za-z0-9+/=_\-])#', '[omitido]', $texto) ?? $texto;
    }
    private function recordar(string $k, callable $fn): mixed
    {
        if (!array_key_exists($k, $this->memo)) {
            $this->memo[$k] = $fn();
        }

        return $this->memo[$k];
    }
}