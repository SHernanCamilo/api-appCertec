<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Fabric\GraphFabricGatewayService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReportCatalogService
{
    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private const BLOCKED_TABLES = [
        'migrations',
        'failed_jobs',
        'jobs',
        'job_batches',
        'cache',
        'cache_locks',
        'sessions',
        'personal_access_tokens',
        'password_reset_tokens',
        'password_resets',
        'oauth_access_tokens',
        'oauth_auth_codes',
        'oauth_clients',
        'oauth_personal_access_clients',
        'oauth_refresh_tokens',
    ];

    private const BLOCKED_COLUMNS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'microsoft_token',
        'refresh_token',
    ];

    public function __construct(
        private GraphFabricGatewayService $gateway
    ) {}

    public function sources(): array
    {
        return [
            [
                'id' => 'mysql',
                'name' => 'Base de la aplicación',
                'description' => 'Tablas y vistas de JadeOne',
            ],
            [
                'id' => 'fabric',
                'name' => 'Inteligencia de Negocios',
                'description' => 'Vistas de Fabric permitidas para el usuario',
            ],
        ];
    }

    public function objects(User $user, string $source): array
    {
        return match ($source) {
            'mysql' => $this->mysqlObjects(),
            'fabric' => $this->fabricObjects($user),
            default => throw new InvalidArgumentException('Fuente de datos no permitida'),
        };
    }

    public function columns(User $user, string $source, string $object, ?string $schema = null): array
    {
        return match ($source) {
            'mysql' => $this->mysqlColumns($object),
            'fabric' => $this->fabricColumns($user, (string) $schema, $object),
            default => throw new InvalidArgumentException('Fuente de datos no permitida'),
        };
    }

    public function assertMysqlObject(string $object): void
    {
        $this->assertIdentifier($object);
        $allowed = collect($this->mysqlObjects())->pluck('name')->all();
        if (!in_array($object, $allowed, true)) {
            throw new InvalidArgumentException("La tabla o vista '{$object}' no está en el catálogo");
        }
    }

    public function assertMysqlColumns(string $object, array $columns): void
    {
        $allowed = collect($this->mysqlColumns($object))->pluck('name')->all();
        foreach ($columns as $column) {
            $this->assertIdentifier($column);
            if (!in_array($column, $allowed, true)) {
                throw new InvalidArgumentException("La columna '{$column}' no está permitida");
            }
        }
    }

    public function assertIdentifier(string $value): void
    {
        if (!preg_match(self::IDENTIFIER, $value)) {
            throw new InvalidArgumentException('Identificador no válido');
        }
    }

    private function mysqlObjects(): array
    {
        $database = DB::connection()->getDatabaseName();
        $rows = DB::select(
            'SELECT TABLE_NAME as name, TABLE_TYPE as type
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY TABLE_NAME',
            [$database]
        );

        $objects = [];
        foreach ($rows as $row) {
            $name = (string) $row->name;
            if ($this->isBlockedTable($name)) {
                continue;
            }
            $objects[] = [
                'name' => $name,
                'schema' => null,
                'label' => $name,
                'type' => str_contains(strtoupper((string) $row->type), 'VIEW') ? 'view' : 'table',
            ];
        }

        return $objects;
    }

    private function mysqlColumns(string $object): array
    {
        $this->assertMysqlObject($object);

        $database = DB::connection()->getDatabaseName();
        $rows = DB::select(
            'SELECT COLUMN_NAME as name, DATA_TYPE as type, IS_NULLABLE as nullable
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?
             ORDER BY ORDINAL_POSITION',
            [$database, $object]
        );

        $columns = [];
        foreach ($rows as $row) {
            $name = (string) $row->name;
            if (in_array(strtolower($name), self::BLOCKED_COLUMNS, true)) {
                continue;
            }
            $columns[] = [
                'name' => $name,
                'type' => (string) $row->type,
                'nullable' => strtoupper((string) $row->nullable) === 'YES',
            ];
        }

        return $columns;
    }

    private function fabricObjects(User $user): array
    {
        $result = $this->gateway->getViewsForUser($user);
        if (empty($result['success'])) {
            return [];
        }

        $schemas = $result['data']['schemas'] ?? [];
        $objects = [];
        foreach ($schemas as $block) {
            $schema = strtolower((string) ($block['schema'] ?? ''));
            foreach (($block['views'] ?? []) as $view) {
                $name = (string) ($view['view_name'] ?? '');
                if ($schema === '' || $name === '') {
                    continue;
                }
                $objects[] = [
                    'name' => $name,
                    'schema' => $schema,
                    'label' => strtoupper($schema) . '.' . $name,
                    'type' => 'view',
                ];
            }
        }

        return $objects;
    }

    private function fabricColumns(User $user, string $schema, string $view): array
    {
        $schema = strtolower(trim($schema));
        if ($schema === '' || !preg_match('/^[a-z]{2,4}$/', $schema)) {
            throw new InvalidArgumentException('Esquema de Fabric no válido');
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $view)) {
            throw new InvalidArgumentException('Vista de Fabric no válida');
        }

        $result = $this->gateway->getViewColumns($user, $schema, $view);
        if (empty($result['success'])) {
            throw new InvalidArgumentException($result['message'] ?? 'No se pudieron obtener las columnas');
        }

        $raw = $result['data']['columns'] ?? $result['data'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $columns = [];
        foreach ($raw as $column) {
            if (is_string($column)) {
                $columns[] = ['name' => $column, 'type' => 'string', 'nullable' => true];
                continue;
            }
            $name = (string) ($column['name'] ?? $column['column_name'] ?? '');
            if ($name === '') {
                continue;
            }
            $columns[] = [
                'name' => $name,
                'type' => (string) ($column['type'] ?? $column['data_type'] ?? 'string'),
                'nullable' => (bool) ($column['nullable'] ?? true),
            ];
        }

        return $columns;
    }

    private function isBlockedTable(string $name): bool
    {
        $lower = strtolower($name);
        if (in_array($lower, self::BLOCKED_TABLES, true)) {
            return true;
        }

        return str_starts_with($lower, 'oauth_')
            || str_starts_with($lower, 'telescope_')
            || str_starts_with($lower, 'horizon_');
    }
}
