<?php

declare(strict_types=1);

namespace App\Services\Control\Importacion;

use App\Models\Control\EmpresaAzureApp;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Construye la lista de ítems a importar a la base de control a partir de la
 * configuración efectiva del entorno (config() y env()).
 *
 * Forma de cada ítem:
 *  - nombre:     nombre lógico (p. ej. "empresa1.conexion")
 *  - tipo:       conexion | azure | config
 *  - empresa_id: int, o null para configuración global
 *  - datos:      campo => valor (string; "extra" de azure es un arreglo)
 *  - secretos:   nombres de campos de "datos" que son secretos
 *  - proposito:  solo azure
 *  - grupo:      solo config
 */
class FuentesConfiguracion
{
    public const EMPRESA_MEDILASER = 1;
    public const EMPRESA_JERSALUD = 2;

    private Closure $env;

    public function __construct(?Closure $env = null)
    {
        $this->env = $env ?? static fn (string $clave): mixed => env($clave);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, omitidos: array<int, string>}
     */
    public function construir(): array
    {
        $items = [];
        $omitidos = [];

        $candidatos = [
            $this->conexionPrincipal(),
            $this->azureLogin(),
            $this->azureTenantSyncMedilaser(),
            $this->azureTenantSyncJersalud(),
            $this->azureAlmacenamiento(),
            $this->azureCorreo(),
            $this->configSmtp(),
            $this->configBuzon(),
            $this->configFileshare(),
            $this->configFabric(),
        ];

        foreach ($candidatos as [$nombre, $item]) {
            if ($item === null) {
                $omitidos[] = $nombre;
            } else {
                $items[] = $item;
            }
        }

        return ['items' => $items, 'omitidos' => $omitidos];
    }

    /**
     * Filas de la tabla ent_empresas de la conexión por defecto (origen).
     *
     * @return array<int, array<string, mixed>>
     */
    public function empresasOrigen(): array
    {
        return DB::table('ent_empresas')
            ->orderBy('id')
            ->get(['id', 'nombre', 'prefijo', 'nit', 'estado'])
            ->map(static fn ($fila): array => (array) $fila)
            ->all();
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function conexionPrincipal(): array
    {
        $nombre = 'empresa1.conexion';
        $default = (string) config('database.default');
        $c = config("database.connections.{$default}");
        if (!is_array($c)) {
            return [$nombre, null];
        }

        $datos = $this->limpiar([
            'motor' => $c['driver'] ?? null,
            'host' => $c['host'] ?? null,
            'puerto' => $c['port'] ?? null,
            'base_datos' => $c['database'] ?? null,
            'usuario' => $c['username'] ?? null,
            'password' => $c['password'] ?? null,
            'charset' => $c['charset'] ?? null,
            'collation' => $c['collation'] ?? null,
        ]);

        foreach (['host', 'base_datos', 'usuario'] as $minimo) {
            if (!isset($datos[$minimo])) {
                return [$nombre, null];
            }
        }

        return [$nombre, [
            'nombre' => $nombre,
            'tipo' => 'conexion',
            'empresa_id' => self::EMPRESA_MEDILASER,
            'datos' => $datos,
            'secretos' => ['password'],
        ]];
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function azureLogin(): array
    {
        $m = (array) config('services.microsoft', []);

        return $this->azure(
            'empresa1.azure.login',
            self::EMPRESA_MEDILASER,
            EmpresaAzureApp::PROPOSITO_LOGIN,
            [
                'tenant_id' => $m['tenant'] ?? null,
                'client_id' => $m['client_id'] ?? null,
                'client_secret' => $m['client_secret'] ?? null,
                'redirect_uri' => $m['redirect'] ?? null,
            ],
            ['mobile_redirect' => $m['mobile_redirect'] ?? null],
            ['client_id']
        );
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function azureTenantSyncMedilaser(): array
    {
        $m = (array) config('services.microsoft', []);

        return $this->azure(
            'empresa1.azure.tenant_sync',
            self::EMPRESA_MEDILASER,
            EmpresaAzureApp::PROPOSITO_TENANT_SYNC,
            [
                'tenant_id' => $m['medilaser_tenant_id'] ?? null,
                'client_id' => $m['client_id'] ?? null,
                'client_secret' => $m['client_secret'] ?? null,
            ],
            [],
            ['tenant_id', 'client_id']
        );
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function azureTenantSyncJersalud(): array
    {
        $m = (array) config('services.microsoft', []);

        // Misma lógica de respaldo que MicrosoftGraphTenantService::jersaludConfig()
        return $this->azure(
            'empresa2.azure.tenant_sync',
            self::EMPRESA_JERSALUD,
            EmpresaAzureApp::PROPOSITO_TENANT_SYNC,
            [
                'tenant_id' => $m['jersalud_tenant_id'] ?? null,
                'client_id' => ($m['jersalud_client_id'] ?? null) ?: ($m['client_id'] ?? null),
                'client_secret' => ($m['jersalud_client_secret'] ?? null) ?: ($m['client_secret'] ?? null),
            ],
            [],
            ['tenant_id', 'client_id']
        );
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function azureAlmacenamiento(): array
    {
        // En config/services.php este bloque se llama "microsoft_graph"
        $g = (array) config('services.microsoft_graph', []);

        return $this->azure(
            'empresa1.azure.almacenamiento',
            self::EMPRESA_MEDILASER,
            EmpresaAzureApp::PROPOSITO_ALMACENAMIENTO,
            [
                'tenant_id' => $g['tenant_id'] ?? null,
                'client_id' => $g['client_id'] ?? null,
                'client_secret' => $g['client_secret'] ?? null,
            ],
            [
                'drive_id' => $g['drive_id'] ?? null,
                'site_id' => $g['site_id'] ?? null,
                'base_path' => $g['base_path'] ?? null,
            ],
            ['tenant_id', 'client_id']
        );
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function azureCorreo(): array
    {
        return $this->azure(
            'empresa1.azure.correo',
            self::EMPRESA_MEDILASER,
            EmpresaAzureApp::PROPOSITO_CORREO,
            [
                'tenant_id' => $this->env('EMAIL_AZURE_TENANT_ID'),
                'client_id' => $this->env('EMAIL_AZURE_CLIENT_ID'),
                'client_secret' => $this->env('EMAIL_AZURE_CLIENT_SECRET'),
            ],
            [],
            ['tenant_id', 'client_id']
        );
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function configSmtp(): array
    {
        $s = (array) config('mail.mailers.smtp', []);
        $f = (array) config('mail.from', []);

        return $this->grupo('smtp', [
            'host' => $s['host'] ?? null,
            'port' => $s['port'] ?? null,
            'username' => $s['username'] ?? null,
            'encryption' => $s['encryption'] ?? null,
            'password' => $s['password'] ?? null,
            'from_address' => $f['address'] ?? null,
            'from_name' => $f['name'] ?? null,
        ], ['password']);
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function configBuzon(): array
    {
        return $this->grupo('microsoft_buzon', [
            'usuario' => $this->env('MICROSOFT_EMAIL'),
            'password' => $this->env('MICROSOFT_PASSWORD'),
            'usar_graph' => $this->env('USE_MICROSOFT_GRAPH'),
        ], ['password']);
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function configFileshare(): array
    {
        return $this->grupo('azure_fileshare', [
            'mode' => $this->env('AZURE_FILESHARE_MODE'),
            'mount_path' => $this->env('AZURE_FILESHARE_MOUNT_PATH'),
            'account' => $this->env('AZURE_FILESHARE_ACCOUNT'),
            'share' => $this->env('AZURE_FILESHARE_SHARE'),
            'smb_user' => $this->env('AZURE_FILESHARE_SMB_USER'),
            'smb_pass' => $this->env('AZURE_FILESHARE_SMB_PASS'),
        ], ['smb_pass']);
    }

    /** @return array{0: string, 1: ?array<string, mixed>} */
    private function configFabric(): array
    {
        return $this->grupo('fabric', [
            'url' => config('fabric.url'),
            'token_admin' => config('fabric.token_admin'),
            'api_key' => config('fabric.api_key'),
            'timeout' => config('fabric.timeout'),
            'catalog_timeout' => config('fabric.catalog_timeout'),
            'export_timeout' => config('fabric.export_timeout'),
        ], ['token_admin', 'api_key']);
    }

    /**
     * @param array<string, mixed> $datos
     * @param array<string, mixed> $extra
     * @param array<int, string>   $minimos campos de $datos que deben venir con valor
     * @return array{0: string, 1: ?array<string, mixed>}
     */
    private function azure(
        string $nombre,
        int $empresaId,
        string $proposito,
        array $datos,
        array $extra,
        array $minimos
    ): array {
        $datos = $this->limpiar($datos);
        foreach ($minimos as $campo) {
            if (!isset($datos[$campo])) {
                return [$nombre, null];
            }
        }
        $extra = $this->limpiar($extra);
        if ($extra !== []) {
            $datos['extra'] = $extra;
        }

        return [$nombre, [
            'nombre' => $nombre,
            'tipo' => 'azure',
            'empresa_id' => $empresaId,
            'proposito' => $proposito,
            'datos' => $datos,
            'secretos' => ['client_secret'],
        ]];
    }

    /**
     * @param array<string, mixed> $claves
     * @param array<int, string>   $secretos
     * @return array{0: string, 1: ?array<string, mixed>}
     */
    private function grupo(string $grupo, array $claves, array $secretos): array
    {
        $nombre = "global.{$grupo}";
        $datos = $this->limpiar($claves);
        if ($datos === []) {
            return [$nombre, null];
        }

        return [$nombre, [
            'nombre' => $nombre,
            'tipo' => 'config',
            'empresa_id' => null,
            'grupo' => $grupo,
            'datos' => $datos,
            'secretos' => array_values(array_intersect($secretos, array_keys($datos))),
        ]];
    }

    /**
     * Convierte a string y descarta vacíos/null.
     *
     * @param array<string, mixed> $valores
     * @return array<string, string>
     */
    private function limpiar(array $valores): array
    {
        $salida = [];
        foreach ($valores as $clave => $valor) {
            if ($valor === null || $valor === '' || is_array($valor)) {
                continue;
            }
            $salida[$clave] = is_bool($valor) ? ($valor ? 'true' : 'false') : (string) $valor;
        }

        return $salida;
    }

    private function env(string $clave): mixed
    {
        return ($this->env)($clave);
    }
}