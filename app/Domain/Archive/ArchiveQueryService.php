<?php

namespace App\Domain\Archive;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Tenancy\SchemaManager;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Read-only query and export over archived tenant schemas
 * (archive_<tenant>_<UTC>). Table/column/filter identifiers are whitelisted
 * against the live catalog, values are parameter binds, and selects run in a
 * read-only transaction. Query/export successes are audited to B12.
 */
final class ArchiveQueryService
{
    private const QUERY_KEYS = ['table', 'columns', 'filters', 'page', 'per_page', 'order_by', 'order'];

    private const EXPORT_KEYS = ['table', 'columns', 'filters', 'limit'];

    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly ConfigService $configs,
        private readonly OperationLogger $logger,
    ) {}

    public static function tenantIdFromArchive(string $archive): ?int
    {
        if (! SchemaManager::isArchiveSchema($archive)) {
            return null;
        }

        if (preg_match('/^archive_([1-9][0-9]{0,18})_/', $archive, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @return array<string, mixed>
     */
    public function listArchives(int $tenantId): array
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('archive', $tenantId);
        $bindings = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'archived')
            ->orderByDesc('id')
            ->get();
        $archives = [];
        $seen = [];

        foreach ($bindings as $binding) {
            $schema = (string) $binding->schema_name;
            $valid = SchemaManager::isArchiveSchema($schema);
            $exists = $valid && $this->schemas->schemaExists($schema);
            $config = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
            $cleanup = is_array($config['cleanup'] ?? null) ? $config['cleanup'] : [];
            $cleanedAt = is_string($cleanup['cleaned_at'] ?? null) ? $cleanup['cleaned_at'] : null;
            $days = $this->retentionDays($tenantId, $binding->pack_id);
            $archivedAt = $this->isoDate($binding->archived_at);
            $expires = $archivedAt !== null ? Carbon::parse($archivedAt)->utc()->addDays($days) : null;
            $stats = $exists ? $this->schemaStats($schema) : ['tables_count' => 0, 'size_bytes' => 0];
            $status = $exists ? 'retained' : ($cleanedAt !== null ? 'cleaned' : 'missing');

            $archives[] = [
                'tenant_id' => $tenantId,
                'archive_id' => $schema,
                'schema' => $schema,
                'binding_id' => $binding->id,
                'pack_id' => $binding->pack_id,
                'pack_version' => $binding->pack_version,
                'archived_at' => $archivedAt,
                'retention_days' => $days,
                'expires_at' => $expires?->toIso8601String(),
                'due' => $expires !== null && now()->utc()->greaterThanOrEqualTo($expires),
                'schema_exists' => $exists,
                'status' => $status,
                'orphan' => false,
                'cleaned_at' => $cleanedAt,
                'cleanup_approval_id' => is_numeric($cleanup['approval_id'] ?? null) ? (int) $cleanup['approval_id'] : null,
                'cleanup_reviewer' => is_string($cleanup['reviewer_username'] ?? null) ? $cleanup['reviewer_username'] : null,
                'cleanup_snapshot_checksum' => is_string($cleanup['snapshot_checksum'] ?? null) ? $cleanup['snapshot_checksum'] : null,
                'tables_count' => $stats['tables_count'],
                'size_bytes' => $stats['size_bytes'],
            ];
            $seen[$schema] = true;
        }

        foreach ($this->schemas->listArchiveSchemas($tenantId) as $schema) {
            if (isset($seen[$schema])) {
                continue;
            }
            $stats = $this->schemaStats($schema);
            $archives[] = [
                'tenant_id' => $tenantId,
                'archive_id' => $schema,
                'schema' => $schema,
                'binding_id' => null,
                'pack_id' => null,
                'pack_version' => null,
                'archived_at' => null,
                'retention_days' => null,
                'expires_at' => null,
                'due' => false,
                'schema_exists' => true,
                'status' => 'retained',
                'orphan' => true,
                'cleaned_at' => null,
                'cleanup_approval_id' => null,
                'cleanup_reviewer' => null,
                'cleanup_snapshot_checksum' => null,
                'tables_count' => $stats['tables_count'],
                'size_bytes' => $stats['size_bytes'],
            ];
        }

        return ['tenant_id' => $tenantId, 'count' => count($archives), 'archives' => $archives];
    }

    /**
     * @return array<string, mixed>
     */
    public function tables(int $tenantId, string $archive): array
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('archive', $tenantId);
        $this->assertReadableArchive($tenantId, $archive);
        $stats = $this->tableStats($archive);
        $columns = $this->columnsByTable($archive);
        $tables = [];

        foreach ($this->schemas->listTables($archive) as $table) {
            $tables[] = [
                'name' => $table,
                'row_count' => $stats[$table]['row_count'] ?? 0,
                'size_bytes' => $stats[$table]['size_bytes'] ?? 0,
                'columns' => $columns[$table] ?? [],
            ];
        }

        return [
            'tenant_id' => $tenantId,
            'archive_id' => $archive,
            'schema' => $archive,
            'tables' => $tables,
            'table_count' => count($tables),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function query(int $tenantId, string $archive, array $input, ?int $actorId): array
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('archive', $tenantId);
        $binding = $this->assertReadableArchive($tenantId, $archive);
        $this->assertKeys($input, self::QUERY_KEYS);
        $table = $this->resolveTable($archive, $input['table'] ?? null);
        $allColumns = $this->columnNames($archive, $table);
        $columns = $this->resolveColumns($allColumns, $input['columns'] ?? null);
        [$filterColumns, $whereSql, $binds] = $this->buildFilters($allColumns, $input['filters'] ?? null);
        $orderBy = $this->resolveOrderBy($allColumns, $input['order_by'] ?? null);
        $order = $input['order'] ?? 'asc';
        if (! in_array($order, ['asc', 'desc'], true)) {
            $this->invalid('order must be asc or desc.');
        }
        $page = $this->intInRange($input['page'] ?? 1, 1, PHP_INT_MAX, 'page');
        $perPage = $this->intInRange($input['per_page'] ?? 20, 1, 100, 'per_page');
        [$total, $rows] = $this->runReadOnly(
            $archive,
            $table,
            $columns,
            $whereSql,
            $binds,
            $orderBy,
            (string) $order,
            $perPage,
            ($page - 1) * $perPage,
            true,
        );

        $this->audit('archive.query', $tenantId, $archive, $binding, $actorId, [
            'table' => $table,
            'columns' => $columns,
            'filter_columns' => $filterColumns,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'row_count' => count($rows),
        ]);

        return [
            'tenant_id' => $tenantId,
            'archive_id' => $archive,
            'schema' => $archive,
            'table' => $table,
            'columns' => $columns,
            'filter_columns' => $filterColumns,
            'rows' => $rows,
            'row_count' => count($rows),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'pages' => $total === 0 ? 0 : (int) ceil($total / $perPage),
            ],
            'queried_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function export(int $tenantId, string $archive, array $input, ?int $actorId): array
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('archive', $tenantId);
        $binding = $this->assertReadableArchive($tenantId, $archive);
        $this->assertKeys($input, self::EXPORT_KEYS);
        $table = $this->resolveTable($archive, $input['table'] ?? null);
        $allColumns = $this->columnNames($archive, $table);
        $columns = $this->resolveColumns($allColumns, $input['columns'] ?? null);
        [$filterColumns, $whereSql, $binds] = $this->buildFilters($allColumns, $input['filters'] ?? null);
        $limit = $this->intInRange($input['limit'] ?? 1000, 1, 10000, 'limit');
        [, $rows] = $this->runReadOnly($archive, $table, $columns, $whereSql, $binds, null, 'asc', $limit, 0, false);

        $exportId = (string) Str::uuid();
        $payload = [
            'format' => 'ai-industry.archive_export.v1',
            'export_id' => $exportId,
            'created_at' => now()->toIso8601String(),
            'tenant_id' => $tenantId,
            'archive_id' => $archive,
            'schema' => $archive,
            'table' => $table,
            'columns' => $columns,
            'filter_columns' => $filterColumns,
            'row_count' => count($rows),
            'rows' => $rows,
        ];

        try {
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $this->auditFailure($tenantId, $archive, $binding, $actorId, 'encode_failed');
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_EXPORT_FAILED, 'Unable to encode archive export.', 500);
        }

        $checksum = hash('sha256', $json);
        $size = strlen($json);
        $path = 'archives/tenant_'.$tenantId.'/'.$archive.'_'.$table.'_'.$exportId.'.json';

        try {
            $disk = Storage::disk('local');
            $disk->put($path, $json);
            $stored = $disk->get($path);
        } catch (Throwable) {
            $this->auditFailure($tenantId, $archive, $binding, $actorId, 'storage_write_failed');
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_EXPORT_FAILED, 'Unable to write archive export.', 500);
        }

        if (! is_string($stored) || ! hash_equals($checksum, hash('sha256', $stored))) {
            try {
                Storage::disk('local')->delete($path);
            } catch (Throwable) {
                // Best-effort cleanup of the unverified export file.
            }
            $this->auditFailure($tenantId, $archive, $binding, $actorId, 'checksum_mismatch');
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_EXPORT_FAILED, 'Archive export checksum verification failed.', 500);
        }

        $this->audit('archive.export', $tenantId, $archive, $binding, $actorId, [
            'export_id' => $exportId,
            'table' => $table,
            'columns' => $columns,
            'filter_columns' => $filterColumns,
            'row_count' => count($rows),
            'checksum' => $checksum,
            'size_bytes' => $size,
        ]);

        return [
            'export_id' => $exportId,
            'format' => 'json',
            'tenant_id' => $tenantId,
            'archive_id' => $archive,
            'schema' => $archive,
            'table' => $table,
            'columns' => $columns,
            'filter_columns' => $filterColumns,
            'row_count' => count($rows),
            'checksum' => $checksum,
            'size_bytes' => $size,
            'storage_path' => $path,
            'filename' => basename($path),
            'exported_at' => now()->toIso8601String(),
        ];
    }

    private function assertReadableArchive(int $tenantId, string $archive): ?TenantPackBinding
    {
        if (self::tenantIdFromArchive($archive) !== $tenantId || ! SchemaManager::isArchiveSchema($archive)) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found.", 404);
        }

        if (! $this->schemas->schemaExists($archive)) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found or has been cleaned.", 404);
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('schema_name', $archive)
            ->where('binding_status', 'archived')
            ->orderByDesc('id')
            ->first();

        return $binding instanceof TenantPackBinding ? $binding : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $allowed
     */
    private function assertKeys(array $input, array $allowed): void
    {
        foreach (array_keys($input) as $key) {
            $name = (string) $key;
            if (! in_array($name, $allowed, true)) {
                $this->invalid("Request parameter [{$name}] is not supported.");
            }
        }
    }

    private function resolveTable(string $archive, mixed $table): string
    {
        if (! is_string($table) || $table === '' || ! SchemaManager::isValidIdentifier($table)) {
            $this->invalid('table must be a valid table name.');
        }

        $tables = $this->schemas->listTables($archive);
        if (! in_array($table, $tables, true)) {
            $this->invalid("Table [{$table}] is not available in archive [{$archive}].");
        }

        return $table;
    }

    /**
     * @return list<string>
     */
    private function columnNames(string $archive, string $table): array
    {
        $columns = $this->columnsByTable($archive);
        $names = array_map(static fn (array $col): string => $col['name'], $columns[$table] ?? []);

        return $names;
    }

    /**
     * @param  list<string>  $allColumns
     * @return list<string>
     */
    private function resolveColumns(array $allColumns, mixed $columns): array
    {
        if ($columns === null) {
            return $allColumns;
        }

        if (! is_array($columns) || ! array_is_list($columns) || $columns === [] || count($columns) > 100) {
            $this->invalid('columns must be a non-empty list of at most 100 column names.');
        }

        $resolved = [];
        foreach ($columns as $column) {
            if (! is_string($column) || $column === '' || ! SchemaManager::isValidColumnIdentifier($column)
                || ! in_array($column, $allColumns, true)) {
                $this->invalid('Column ['.(is_string($column) ? $column : (string) $column).'] is not available on the selected table.');
            }
            if (! in_array($column, $resolved, true)) {
                $resolved[] = $column;
            }
        }

        return $resolved;
    }

    /**
     * @param  list<string>  $allColumns
     */
    private function resolveOrderBy(array $allColumns, mixed $orderBy): ?string
    {
        if ($orderBy === null) {
            return null;
        }

        if (! is_string($orderBy) || ! SchemaManager::isValidColumnIdentifier($orderBy)
            || ! in_array($orderBy, $allColumns, true)) {
            $this->invalid('order_by must reference a column of the selected table.');
        }

        return $orderBy;
    }

    /**
     * @param  list<string>  $allColumns
     * @return array{0: list<string>, 1: string, 2: list<string|int|float>}
     */
    private function buildFilters(array $allColumns, mixed $filters): array
    {
        if ($filters === null || $filters === []) {
            return [[], '', []];
        }

        if (! is_array($filters) || array_is_list($filters) || count($filters) > 20) {
            $this->invalid('filters must be an object with at most 20 column keys.');
        }

        $clauses = [];
        $binds = [];
        $columns = [];

        foreach ($filters as $column => $value) {
            if (! is_string($column) || ! SchemaManager::isValidColumnIdentifier($column)
                || ! in_array($column, $allColumns, true)) {
                $this->invalid('Filter column ['.(is_string($column) ? $column : (string) $column).'] is not available on the selected table.');
            }
            $columns[] = $column;
            $quoted = $this->quote($column);

            if ($value === null) {
                $clauses[] = $quoted.' is null';

                continue;
            }

            if (is_array($value)) {
                if (! array_is_list($value) || count($value) > 100) {
                    $this->invalid("Filter [{$column}] list must be a list of at most 100 scalar values.");
                }
                if ($value === []) {
                    $clauses[] = '1 = 0';

                    continue;
                }
                $placeholders = [];
                foreach ($value as $item) {
                    $binds[] = $this->scalarBind($column, $item);
                    $placeholders[] = '?';
                }
                $clauses[] = $quoted.' in ('.implode(', ', $placeholders).')';

                continue;
            }

            $binds[] = $this->scalarBind($column, $value);
            $clauses[] = $quoted.' = ?';
        }

        return [$columns, implode(' and ', $clauses), $binds];
    }

    private function scalarBind(string $column, mixed $value): string|int|float
    {
        if (is_string($value)) {
            if (strlen($value) > 1000) {
                $this->invalid("Filter [{$column}] string value is too long (max 1000 chars).");
            }

            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        $this->invalid("Filter [{$column}] values must be scalar (string, number, boolean or null).");
    }

    private function intInRange(mixed $value, int $min, int $max, string $field): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (! is_int($value) || $value < $min || $value > $max) {
            $this->invalid("{$field} must be an integer between {$min} and {$max}.");
        }

        return $value;
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string|int|float>  $binds
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    private function runReadOnly(
        string $archive,
        string $table,
        array $columns,
        string $whereSql,
        array $binds,
        ?string $orderBy,
        string $order,
        int $limit,
        int $offset,
        bool $withCount,
    ): array {
        $select = implode(', ', array_map(fn (string $column): string => $this->quote($column), $columns));
        $from = $this->quote($archive).'.'.$this->quote($table);
        $where = $whereSql !== '' ? ' where '.$whereSql : '';
        $orderSql = $orderBy !== null ? ' order by '.$this->quote($orderBy).' '.$order : '';
        $countSql = 'select count(*) as c from '.$from.$where;
        $dataSql = 'select '.$select.' from '.$from.$where.$orderSql.' limit ? offset ?';

        /** @var array{0: int, 1: list<array<string, mixed>>} $result */
        $result = DB::transaction(function () use ($countSql, $dataSql, $binds, $limit, $offset, $withCount): array {
            // Roll back to a savepoint instead of resetting the GUC: PostgreSQL forbids
            // switching a read-only transaction back to read-write inside the same transaction.
            DB::statement('savepoint archive_read_only');
            DB::statement('set local transaction_read_only = on');
            try {
                $total = $withCount ? (int) (DB::selectOne($countSql, $binds)->c ?? 0) : 0;
                $rawRows = DB::select($dataSql, array_merge($binds, [$limit, $offset]));
                $rows = [];
                foreach ($rawRows as $raw) {
                    /** @var array<string, mixed> $row */
                    $row = is_object($raw) ? get_object_vars($raw) : (array) $raw;
                    $rows[] = $row;
                }

                return [$withCount ? $total : count($rows), $rows];
            } finally {
                DB::statement('rollback to savepoint archive_read_only');
                DB::statement('release savepoint archive_read_only');
            }
        });

        return $result;
    }

    /**
     * @return array<string, array{row_count: int, size_bytes: int}>
     */
    private function tableStats(string $schema): array
    {
        $stats = [];
        foreach ($this->schemas->listTables($schema) as $table) {
            $row = DB::selectOne('select count(*) as c from '.$this->quote($schema).'.'.$this->quote($table));
            $sizeRow = DB::selectOne(
                'select coalesce(pg_total_relation_size(c.oid), 0) as size from pg_catalog.pg_class c '
                .'join pg_catalog.pg_namespace n on n.oid = c.relnamespace '
                .'where n.nspname = ? and c.relname = ? and c.relkind = ?',
                [$schema, $table, 'r'],
            );
            $stats[$table] = [
                'row_count' => is_object($row) ? (int) ($row->c ?? 0) : 0,
                'size_bytes' => is_object($sizeRow) ? (int) ($sizeRow->size ?? 0) : 0,
            ];
        }

        return $stats;
    }

    /**
     * @return array{tables_count: int, size_bytes: int}
     */
    private function schemaStats(string $schema): array
    {
        $stats = $this->tableStats($schema);
        $size = 0;
        foreach ($stats as $table) {
            $size += $table['size_bytes'];
        }

        return ['tables_count' => count($stats), 'size_bytes' => $size];
    }

    /**
     * @return array<string, list<array{name: string, type: string, nullable: bool, default: string|null}>>
     */
    private function columnsByTable(string $schema): array
    {
        $rows = DB::select(
            'select table_name, column_name, data_type, is_nullable, column_default
             from information_schema.columns
             where table_schema = ? order by table_name, ordinal_position',
            [$schema],
        );
        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $table = $row->table_name ?? null;
            $name = $row->column_name ?? null;
            $type = $row->data_type ?? null;
            if (! is_string($table) || ! is_string($name) || ! is_string($type)) {
                continue;
            }
            $result[$table][] = [
                'name' => $name,
                'type' => $type,
                'nullable' => ($row->is_nullable ?? 'YES') === 'YES',
                'default' => is_string($row->column_default ?? null) ? $row->column_default : null,
            ];
        }

        return $result;
    }

    private function retentionDays(int $tenantId, ?string $packId): int
    {
        $value = $this->configs->get($tenantId, 'retention.archive_days', $packId);

        return is_int($value) && $value > 0 ? $value : 180;
    }

    private function isoDate(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->utc()->toIso8601String();
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function audit(
        string $action,
        int $tenantId,
        string $archive,
        ?TenantPackBinding $binding,
        ?int $actorId,
        array $summary,
    ): void {
        $overrides = $this->overrides($tenantId, $binding, $actorId);

        $this->logger->log(
            action: $action,
            objectType: 'archive',
            objectId: $archive,
            after: [
                'tenant_id' => $tenantId,
                'archive_schema' => $archive,
                'binding_id' => $binding?->id,
                'pack_id' => $binding?->pack_id,
                'pack_version' => $binding?->pack_version,
            ] + $summary,
            overrides: $overrides,
        );
    }

    private function auditFailure(
        int $tenantId,
        string $archive,
        ?TenantPackBinding $binding,
        ?int $actorId,
        string $reason,
    ): void {
        try {
            $this->logger->error(
                action: 'archive.export',
                objectType: 'archive',
                reason: $reason,
                objectId: $archive,
                after: ['tenant_id' => $tenantId, 'archive_schema' => $archive],
                overrides: $this->overrides($tenantId, $binding, $actorId),
            );
        } catch (Throwable) {
            // Best-effort failure audit; never mask the export error.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function overrides(int $tenantId, ?TenantPackBinding $binding, ?int $actorId): array
    {
        $overrides = ['tenant_id' => $tenantId];
        if ($binding instanceof TenantPackBinding) {
            if ($binding->pack_id !== '') {
                $overrides['pack_id'] = $binding->pack_id;
            }
            if ($binding->pack_version !== '') {
                $overrides['pack_version'] = $binding->pack_version;
            }
        }
        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        return $overrides;
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function invalid(string $message): never
    {
        throw new PackInstallException(PackInstallException::PACK_ARCHIVE_QUERY_INVALID, $message, 422, [$message]);
    }
}
