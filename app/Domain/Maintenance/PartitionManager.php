<?php

namespace App\Domain\Maintenance;

use App\Domain\Tenancy\SchemaManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * PostgreSQL monthly RANGE partition lifecycle for append-only tables.
 *
 * Tables, partition keys and naming prefixes come from config/maintenance.php;
 * every identifier is validated against SchemaManager's strict lowercase
 * patterns before being quoted. Concurrent DDL is serialised per table with a
 * transaction-scoped advisory lock. Archived partitions are detached and
 * renamed, never dropped: retention cleanup remains a separate B16-approved
 * operation.
 *
 * @phpstan-type TableMeta array{
 *     table: string,
 *     schema: string,
 *     name: string,
 *     key: string,
 *     prefix: string,
 *     archive_prefix: string,
 *     default_partition: string,
 *     lock_key: string
 * }
 * @phpstan-type PartitionDetail array{
 *     name: string,
 *     bound: string,
 *     size_bytes: int,
 *     estimated_rows: int
 * }
 * @phpstan-type ArchiveCandidate array{
 *     partition: string,
 *     bound: string,
 *     upper_bound: string,
 *     archive_name: string,
 *     size_bytes: int,
 *     estimated_rows: int
 * }
 */
class PartitionManager
{
    private readonly string $table;

    public function __construct(?string $table = null)
    {
        $this->table = $table ?? self::defaultTable();
    }

    /**
     * @return list<string>
     */
    public static function registeredTables(): array
    {
        $registry = self::registry();

        if ($registry === []) {
            throw new RuntimeException('No partitioned tables registered in config/maintenance.php (partitions.tables).');
        }

        $names = [];

        foreach ($registry as $name => $entry) {
            if ($name === '') {
                throw new RuntimeException('Partition registry keys must be schema.table strings.');
            }

            $names[] = $name;
        }

        return $names;
    }

    public function forTable(string $table): self
    {
        return new self($table);
    }

    /**
     * Idempotently create the current month, $monthsAhead future months and
     * the default partition for this manager's table.
     *
     * @return array{table: string, created: list<string>, existing: list<string>}
     */
    public function ensurePartitions(?CarbonInterface $from = null, int $monthsAhead = 2, bool $includeDefault = true): array
    {
        if ($monthsAhead < 0) {
            throw new InvalidArgumentException('monthsAhead must be a non-negative integer.');
        }

        $connection = $this->connection();
        $meta = $this->metadata($this->table);
        $startMonth = ($from === null
            ? CarbonImmutable::now('UTC')
            : CarbonImmutable::createFromInterface($from))->utc()->startOfMonth();

        return $connection->transaction(function () use ($connection, $meta, $startMonth, $monthsAhead, $includeDefault): array {
            $this->assertPartitioned($connection, $meta);
            $this->acquireLock($connection, $meta);

            $attached = $this->attachedMap($connection, $meta);
            $created = [];
            $existing = [];

            for ($offset = 0; $offset <= $monthsAhead; $offset++) {
                $month = $startMonth->addMonthsNoOverflow($offset);
                $name = $meta['prefix'].$month->format('Y_m');
                SchemaManager::assertIdentifier($name, 'partition name');

                if (isset($attached[$name])) {
                    $existing[] = $name;

                    continue;
                }

                $this->assertRelationAbsent($connection, $meta, $name);
                $this->createRangePartition($connection, $meta, $name, $month);
                $attached[$name] = true;
                $created[] = $name;
            }

            if ($includeDefault) {
                $default = $meta['default_partition'];

                if (isset($attached[$default])) {
                    $existing[] = $default;
                } else {
                    $this->assertRelationAbsent($connection, $meta, $default);
                    $this->createDefaultPartition($connection, $meta);
                    $created[] = $default;
                }
            }

            return [
                'table' => $meta['table'],
                'created' => $created,
                'existing' => $existing,
            ];
        });
    }

    /**
     * Partition names, bounds, sizes and estimated row counts for a table.
     *
     * @return array{
     *     table: string,
     *     partitioned: bool,
     *     key: string,
     *     default_partition: string,
     *     partitions: list<array{
     *         name: string,
     *         bound: string,
     *         is_default: bool,
     *         size_bytes: int,
     *         estimated_rows: int
     *     }>,
     *     total_size_bytes: int,
     *     total_estimated_rows: int
     * }
     */
    public function status(string $table): array
    {
        $connection = $this->connection();
        $meta = $this->metadata($table);
        $this->assertPartitioned($connection, $meta);

        $partitions = [];
        $totalSize = 0;
        $totalRows = 0;

        foreach ($this->partitionDetails($connection, $meta) as $detail) {
            $totalSize += $detail['size_bytes'];
            $totalRows += $detail['estimated_rows'];

            $partitions[] = [
                'name' => $detail['name'],
                'bound' => $detail['bound'],
                'is_default' => strtoupper(trim($detail['bound'])) === 'DEFAULT',
                'size_bytes' => $detail['size_bytes'],
                'estimated_rows' => $detail['estimated_rows'],
            ];
        }

        return [
            'table' => $meta['table'],
            'partitioned' => true,
            'key' => $meta['key'],
            'default_partition' => $meta['default_partition'],
            'partitions' => $partitions,
            'total_size_bytes' => $totalSize,
            'total_estimated_rows' => $totalRows,
        ];
    }

    /**
     * Detach and rename monthly partitions whose upper bound is <= $cutoff.
     * Dry-run only lists candidates. Nothing is ever dropped here.
     *
     * @return array{
     *     table: string,
     *     cutoff: string,
     *     dry_run: bool,
     *     candidates: list<ArchiveCandidate>,
     *     archived: list<ArchiveCandidate>
     * }
     */
    public function archiveBefore(CarbonInterface $cutoff, bool $dryRun = false): array
    {
        $connection = $this->connection();
        $meta = $this->metadata($this->table);
        $cutoffUtc = CarbonImmutable::createFromInterface($cutoff)->utc();

        return $connection->transaction(function () use ($connection, $meta, $cutoffUtc, $dryRun): array {
            $this->assertPartitioned($connection, $meta);
            $this->acquireLock($connection, $meta);

            $candidates = $this->archiveCandidates($connection, $meta, $cutoffUtc);
            $archived = [];

            if (! $dryRun && $candidates !== []) {
                foreach ($candidates as $candidate) {
                    if ($this->relationExists($connection, $meta['schema'], $candidate['archive_name'])) {
                        throw new RuntimeException(
                            "Archive target [{$meta['schema']}.{$candidate['archive_name']}] already exists; refusing to overwrite."
                        );
                    }
                }

                $parent = $this->quoteQualified($meta['schema'], $meta['name']);

                foreach ($candidates as $candidate) {
                    $child = $this->quoteQualified($meta['schema'], $candidate['partition']);

                    try {
                        $connection->statement("alter table {$parent} detach partition {$child}");
                        $connection->statement(
                            "alter table {$child} rename to ".$this->quoteIdent($candidate['archive_name'])
                        );
                    } catch (QueryException $exception) {
                        throw new RuntimeException(
                            "Failed to archive partition [{$meta['schema']}.{$candidate['partition']}] of [{$meta['table']}]: "
                            .$exception->getMessage(),
                            0,
                            $exception,
                        );
                    }

                    $archived[] = $candidate;
                }
            }

            return [
                'table' => $meta['table'],
                'cutoff' => $cutoffUtc->toIso8601String(),
                'dry_run' => $dryRun,
                'candidates' => $candidates,
                'archived' => $archived,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function registry(): array
    {
        $tables = config('maintenance.partitions.tables');

        if (! is_array($tables)) {
            throw new RuntimeException('config/maintenance.php must define partitions.tables.');
        }

        /** @var array<string, mixed> $tables */
        return $tables;
    }

    private static function defaultTable(): string
    {
        return self::registeredTables()[0];
    }

    /**
     * @return TableMeta
     */
    private function metadata(string $table): array
    {
        $parts = explode('.', $table);

        if (count($parts) !== 2) {
            throw new InvalidArgumentException("Partition table [{$table}] must be schema.table.");
        }

        [$schema, $name] = $parts;
        SchemaManager::assertIdentifier($schema, 'partition schema');
        SchemaManager::assertIdentifier($name, 'partition table');

        $registry = self::registry();

        if (! array_key_exists($table, $registry)) {
            throw new InvalidArgumentException(
                "Table [{$table}] is not registered in config/maintenance.php partitions.tables."
            );
        }

        $entry = $registry[$table];

        if (! is_array($entry)) {
            throw new InvalidArgumentException("Partition config for [{$table}] must be an array.");
        }

        $strategy = $entry['strategy'] ?? 'monthly';

        if ($strategy !== 'monthly') {
            throw new InvalidArgumentException(
                "Table [{$table}] has unsupported partition strategy [".(is_string($strategy) ? $strategy : gettype($strategy))
                .']; only monthly RANGE partitions are supported.'
            );
        }

        $key = $entry['key'] ?? null;

        if (! is_string($key)) {
            throw new InvalidArgumentException("Partition config for [{$table}] requires a string key column.");
        }

        SchemaManager::assertColumnIdentifier($key, 'partition key');

        $prefix = $entry['prefix'] ?? null;

        if (! is_string($prefix) || preg_match('/^[a-z][a-z0-9_]*_$/', $prefix) !== 1) {
            throw new InvalidArgumentException(
                "Partition config for [{$table}] requires prefix matching ^[a-z][a-z0-9_]*_$."
            );
        }

        $archivePrefix = $entry['archive_prefix'] ?? rtrim($prefix, '_').'_archive_';

        if (! is_string($archivePrefix) || preg_match('/^[a-z][a-z0-9_]*_$/', $archivePrefix) !== 1) {
            throw new InvalidArgumentException(
                "Partition config for [{$table}] requires archive_prefix matching ^[a-z][a-z0-9_]*_$."
            );
        }

        $defaultPartition = $entry['default_partition'] ?? rtrim($prefix, '_').'_default';

        if (! is_string($defaultPartition)) {
            throw new InvalidArgumentException("Partition config for [{$table}] default_partition must be a string.");
        }

        SchemaManager::assertIdentifier($defaultPartition, 'default partition');

        $tablePrefix = (string) $this->connection()->getTablePrefix();
        $physicalName = $tablePrefix.$name;
        SchemaManager::assertIdentifier($physicalName, 'partition table');
        $physicalPrefix = $tablePrefix.$prefix;
        $physicalArchivePrefix = $tablePrefix.$archivePrefix;
        $physicalDefault = $tablePrefix.$defaultPartition;

        if (preg_match('/^[a-z][a-z0-9_]*_$/', $physicalPrefix) !== 1
            || preg_match('/^[a-z][a-z0-9_]*_$/', $physicalArchivePrefix) !== 1) {
            throw new InvalidArgumentException("Physical partition prefixes for [{$table}] are invalid.");
        }

        SchemaManager::assertIdentifier($physicalDefault, 'default partition');

        return [
            'table' => $schema.'.'.$physicalName,
            'schema' => $schema,
            'name' => $physicalName,
            'key' => $key,
            'prefix' => $physicalPrefix,
            'archive_prefix' => $physicalArchivePrefix,
            'default_partition' => $physicalDefault,
            'lock_key' => 'maintenance:partitions:'.$table,
        ];
    }

    private function connection(): Connection
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Partition maintenance requires the PostgreSQL driver.');
        }

        return $connection;
    }

    /**
     * @param  TableMeta  $meta
     */
    private function assertPartitioned(Connection $connection, array $meta): void
    {
        $row = $connection->selectOne(<<<'SQL'
            select c.relkind,
                   pt.partstrat,
                   case when pt.partrelid is not null then pg_get_partkeydef(c.oid) end as partkeydef
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            left join pg_partitioned_table pt on pt.partrelid = c.oid
            where n.nspname = ? and c.relname = ?
        SQL, [$meta['schema'], $meta['name']]);

        if ($row === null) {
            throw new RuntimeException("Table [{$meta['table']}] does not exist.");
        }

        if ((string) $row->relkind !== 'p') {
            throw new RuntimeException("Table [{$meta['table']}] is not partitioned.");
        }

        $expected = 'RANGE ('.$meta['key'].')';

        if ((string) $row->partstrat !== 'r' || (string) ($row->partkeydef ?? '') !== $expected) {
            throw new RuntimeException(
                "Table [{$meta['table']}] must be RANGE partitioned by [{$meta['key']}]; found ["
                .(string) ($row->partkeydef ?? 'unknown').'].'
            );
        }
    }

    /**
     * @param  TableMeta  $meta
     */
    private function acquireLock(Connection $connection, array $meta): void
    {
        $connection->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$meta['lock_key']]);
    }

    /**
     * @param  TableMeta  $meta
     * @return array<string, true>
     */
    private function attachedMap(Connection $connection, array $meta): array
    {
        $map = [];

        foreach ($this->partitionDetails($connection, $meta) as $detail) {
            $map[$detail['name']] = true;
        }

        return $map;
    }

    /**
     * @param  TableMeta  $meta
     * @return list<PartitionDetail>
     */
    private function partitionDetails(Connection $connection, array $meta): array
    {
        $rows = $connection->select(<<<'SQL'
            select child.relname as name,
                   pg_get_expr(child.relpartbound, child.oid) as bound,
                   pg_total_relation_size(child.oid) as size_bytes,
                   greatest(child.reltuples, 0)::bigint as estimated_rows
            from pg_inherits inh
            join pg_class parent on parent.oid = inh.inhparent
            join pg_namespace pn on pn.oid = parent.relnamespace
            join pg_class child on child.oid = inh.inhrelid
            join pg_namespace cn on cn.oid = child.relnamespace
            where pn.nspname = ? and parent.relname = ? and cn.nspname = ?
            order by child.relname
        SQL, [$meta['schema'], $meta['name'], $meta['schema']]);

        $details = [];

        foreach ($rows as $row) {
            $details[] = [
                'name' => (string) $row->name,
                'bound' => (string) $row->bound,
                'size_bytes' => (int) $row->size_bytes,
                'estimated_rows' => (int) $row->estimated_rows,
            ];
        }

        return $details;
    }

    /**
     * @param  TableMeta  $meta
     * @return list<ArchiveCandidate>
     */
    private function archiveCandidates(Connection $connection, array $meta, CarbonImmutable $cutoff): array
    {
        $prefixLength = strlen($meta['prefix']);
        $candidates = [];

        foreach ($this->partitionDetails($connection, $meta) as $detail) {
            $name = $detail['name'];

            if ($name === $meta['default_partition'] || ! str_starts_with($name, $meta['prefix'])) {
                continue;
            }

            $suffix = substr($name, $prefixLength);

            if (preg_match('/^[0-9]{4}_[0-9]{2}$/', $suffix) !== 1) {
                continue;
            }

            $monthStart = CarbonImmutable::createFromFormat('!Y_m', $suffix, 'UTC');

            if (! $monthStart instanceof CarbonImmutable || $monthStart->format('Y_m') !== $suffix) {
                throw new RuntimeException("Partition [{$meta['schema']}.{$name}] has an invalid month suffix [{$suffix}].");
            }

            $upper = $this->upperBound($detail['bound']);

            if ($upper === null) {
                continue;
            }

            if (! $upper->equalTo($monthStart->addMonthsNoOverflow(1))) {
                throw new RuntimeException(
                    "Partition [{$meta['schema']}.{$name}] bound [{$detail['bound']}] does not match month suffix [{$suffix}]."
                );
            }

            if ($upper->greaterThan($cutoff)) {
                continue;
            }

            $archiveName = $meta['archive_prefix'].$suffix;
            SchemaManager::assertIdentifier($archiveName, 'archive table name');

            $candidates[] = [
                'partition' => $name,
                'bound' => $detail['bound'],
                'upper_bound' => $upper->toIso8601String(),
                'archive_name' => $archiveName,
                'size_bytes' => $detail['size_bytes'],
                'estimated_rows' => $detail['estimated_rows'],
            ];
        }

        return $candidates;
    }

    private function upperBound(string $bound): ?CarbonImmutable
    {
        if (strtoupper(trim($bound)) === 'DEFAULT') {
            return null;
        }

        if (preg_match("/TO \('([^']+)'\)/i", $bound, $matches) !== 1) {
            throw new RuntimeException("Unsupported partition bound expression [{$bound}].");
        }

        return CarbonImmutable::parse($matches[1], 'UTC')->utc();
    }

    /**
     * @param  TableMeta  $meta
     */
    private function assertRelationAbsent(Connection $connection, array $meta, string $name): void
    {
        if ($this->relationExists($connection, $meta['schema'], $name)) {
            throw new RuntimeException(
                "Relation [{$meta['schema']}.{$name}] already exists but is not attached to [{$meta['table']}]; refusing to overwrite."
            );
        }
    }

    private function relationExists(Connection $connection, string $schema, string $name): bool
    {
        return $connection->selectOne(<<<'SQL'
            select 1 as found
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = ? and c.relname = ?
        SQL, [$schema, $name]) !== null;
    }

    /**
     * @param  TableMeta  $meta
     */
    private function createRangePartition(
        Connection $connection,
        array $meta,
        string $name,
        CarbonImmutable $monthStart,
    ): void {
        $start = $monthStart->utc()->startOfMonth();
        $end = $start->addMonthsNoOverflow(1);
        $sql = sprintf(
            'create table %s partition of %s for values from (%s) to (%s)',
            $this->quoteQualified($meta['schema'], $name),
            $this->quoteQualified($meta['schema'], $meta['name']),
            $this->literalTimestamp($start),
            $this->literalTimestamp($end),
        );

        try {
            $connection->statement($sql);
        } catch (QueryException $exception) {
            throw new RuntimeException(
                "Failed to create partition [{$meta['schema']}.{$name}] for [{$meta['table']}]: ".$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    /**
     * @param  TableMeta  $meta
     */
    private function createDefaultPartition(Connection $connection, array $meta): void
    {
        $sql = sprintf(
            'create table %s partition of %s default',
            $this->quoteQualified($meta['schema'], $meta['default_partition']),
            $this->quoteQualified($meta['schema'], $meta['name']),
        );

        try {
            $connection->statement($sql);
        } catch (QueryException $exception) {
            throw new RuntimeException(
                "Failed to create default partition [{$meta['schema']}.{$meta['default_partition']}] for [{$meta['table']}]: "
                .$exception->getMessage(),
                0,
                $exception,
            );
        }
    }

    private function literalTimestamp(CarbonImmutable $timestamp): string
    {
        return "'".$timestamp->utc()->format('Y-m-d H:i:sP')."'";
    }

    private function quoteQualified(string $schema, string $name): string
    {
        return $this->quoteIdent($schema).'.'.$this->quoteIdent($name);
    }

    private function quoteIdent(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
