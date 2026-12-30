<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Fabric\GraphFabricGatewayService;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ReportQueryExecutor
{
    private const MAX_ROWS = 500;

    public function __construct(
        private ReportCatalogService $catalog,
        private GraphFabricGatewayService $gateway
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $queries
     * @param  array<string, mixed>  $parameters
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function executeAll(User $user, array $queries, array $parameters): array
    {
        $results = [];
        foreach ($queries as $index => $query) {
            $name = (string) ($query['name'] ?? ('consulta_' . ($index + 1)));
            $results[$name] = $this->execute($user, $query, $parameters);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $parameters
     * @return array<int, array<string, mixed>>
     */
    public function execute(User $user, array $query, array $parameters): array
    {
        $source = (string) ($query['source'] ?? '');
        $object = (string) ($query['object'] ?? '');
        $columns = array_values(array_filter((array) ($query['columns'] ?? [])));
        $filters = (array) ($query['filters'] ?? []);

        if ($source === '' || $object === '') {
            return [];
        }

        return match ($source) {
            'mysql' => $this->executeMysql($user, $object, $columns, $filters, $parameters),
            'fabric' => $this->executeFabric($user, (string) ($query['schema'] ?? ''), $object, $columns, $filters, $parameters),
            default => throw new InvalidArgumentException('Fuente de datos no permitida'),
        };
    }

    private function executeMysql(User $user, string $object, array $columns, array $filters, array $parameters): array
    {
        $this->catalog->assertMysqlObject($object);

        if (empty($columns)) {
            $columns = collect($this->catalog->columns($user, 'mysql', $object))->pluck('name')->all();
        }
        $this->catalog->assertMysqlColumns($object, $columns);

        $select = implode(', ', array_map(fn ($col) => '`' . $col . '`', $columns));
        $sql = "SELECT {$select} FROM `{$object}`";
        $bindings = [];
        $wheres = [];

        foreach ($filters as $filter) {
            $column = (string) ($filter['column'] ?? '');
            $parameter = (string) ($filter['parameter'] ?? '');
            if ($column === '' || $parameter === '') {
                continue;
            }
            $this->catalog->assertMysqlColumns($object, [$column]);
            if (!array_key_exists($parameter, $parameters) || $parameters[$parameter] === '' || $parameters[$parameter] === null) {
                continue;
            }
            $wheres[] = "`{$column}` = ?";
            $bindings[] = $parameters[$parameter];
        }

        if ($wheres) {
            $sql .= ' WHERE ' . implode(' AND ', $wheres);
        }
        $sql .= ' LIMIT ' . self::MAX_ROWS;

        $rows = DB::select($sql, $bindings);

        return array_map(fn ($row) => (array) $row, $rows);
    }

    private function executeFabric(
        User $user,
        string $schema,
        string $view,
        array $columns,
        array $filters,
        array $parameters
    ): array {
        $schema = strtolower(trim($schema));
        $fabricFilters = [];

        foreach ($filters as $filter) {
            $column = (string) ($filter['column'] ?? '');
            $parameter = (string) ($filter['parameter'] ?? '');
            if ($column === '' || $parameter === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_]+$/', $column)) {
                throw new InvalidArgumentException('Columna de filtro no válida');
            }
            if (!array_key_exists($parameter, $parameters) || $parameters[$parameter] === '' || $parameters[$parameter] === null) {
                continue;
            }
            $fabricFilters[$column] = $parameters[$parameter];
        }

        $result = $this->gateway->queryViewData($user, $schema, $view, [
            'columns' => $columns,
            'filters' => $fabricFilters,
            'limit' => self::MAX_ROWS,
            'offset' => 0,
            'skip_count' => true,
        ]);

        if (empty($result['success'])) {
            throw new InvalidArgumentException($result['message'] ?? 'No se pudieron consultar los datos de la vista');
        }

        $rows = $result['data'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        return array_map(function ($row) {
            return is_array($row) ? $row : (array) $row;
        }, $rows);
    }
}
