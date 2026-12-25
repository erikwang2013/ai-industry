<?php

namespace App\Domain\Tenancy;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * PostgreSQL schema lifecycle for tenant and archive schemas.
 *
 * Schema names are never taken raw from user input: tenant schemas are derived
 * from a positive tenant id (tenant_<id>), archives from tenant id + UTC
 * timestamp (archive_<id>_YYYYMMDDTHHMMSSZ), and all identifiers are validated
 * against strict lowercase regexes before quoting. Administrative DDL runs on
 * the configured schema admin connection (database.schema_admin_connection,
 * default connection when unset). core, public, pg_* and information_schema
 * are refused by every managed-schema operation.
 */
class SchemaManager
{
    public const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{2,62}$/';

    /**
     * Columns allow two-character names so the standard appended primary key "id" is valid.
     */
    public const COLUMN_IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{1,62}$/';

    private const TENANT_SCHEMA_PATTERN = '/^tenant_[1-9][0-9]{0,18}$/';

    private const ARCHIVE_SCHEMA_PATTERN = '/^archive_[1-9][0-9]{0,18}_([0-9]{8}T[0-9]{6}Z)$/';

    private readonly ?string $adminConnection;

    public function __construct(?string $adminConnection = null)
    {
        if ($adminConnection === null) {
            $configured = config('database.schema_admin_connection');
            $adminConnection = is_string($configured) && $configured !== '' ? $configured : null;
        }

        $this->adminConnection = $adminConnection;
    }

    public static function isValidIdentifier(string $identifier): bool
    {
        return preg_match(self::IDENTIFIER_PATTERN, $identifier) === 1;
    }

    public static function assertIdentifier(string $identifier, string $label = 'identifier'): void
    {
        if (! self::isValidIdentifier($identifier)) {
            throw new InvalidArgumentException(
                "Invalid {$label} [{$identifier}]: must match ^[a-z][a-z0-9_]{{2,62}}$."
            );
        }
    }

    public static function isValidColumnIdentifier(string $identifier): bool
    {
        return preg_match(self::COLUMN_IDENTIFIER_PATTERN, $identifier) === 1;
    }

    public static function assertColumnIdentifier(string $identifier, string $label = 'column'): void
    {
        if (! self::isValidColumnIdentifier($identifier)) {
            throw new InvalidArgumentException(
                "Invalid {$label} [{$identifier}]: must match ^[a-z][a-z0-9_]{{1,62}}$."
            );
        }
    }

    public static function isTenantSchema(string $schema): bool
    {
        return preg_match(self::TENANT_SCHEMA_PATTERN, $schema) === 1;
    }

    public static function isArchiveSchema(string $schema): bool
    {
        if (preg_match(self::ARCHIVE_SCHEMA_PATTERN, $schema, $matches) !== 1) {
            return false;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $matches[1], new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format('Ymd\THis\Z') === $matches[1];
    }

    public static function assertTenantSchema(string $schema): void
    {
        if (! self::isTenantSchema($schema)) {
            throw new InvalidArgumentException("Invalid tenant schema name [{$schema}]: expected tenant_<id>.");
        }
    }

    public static function assertArchiveSchema(string $schema): void
    {
        if (! self::isArchiveSchema($schema)) {
            throw new InvalidArgumentException(
                "Invalid archive schema name [{$schema}]: expected archive_<id>_<UTC timestamp>."
            );
        }
    }

    public static function assertSafeSchema(string $schema): void
    {
        if (! self::isTenantSchema($schema) && ! self::isArchiveSchema($schema)) {
            throw new InvalidArgumentException(
                "Schema [{$schema}] is not a managed tenant or archive schema."
            );
        }
    }

    public function tenantSchema(int $tenantId): string
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $schema = 'tenant_'.$tenantId;
        self::assertTenantSchema($schema);

        return $schema;
    }

    public function archiveSchemaName(int $tenantId, ?DateTimeInterface $at = null): string
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $utc = $at === null
            ? new DateTimeImmutable('now', new DateTimeZone('UTC'))
            : DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));

        $schema = 'archive_'.$tenantId.'_'.$utc->format('Ymd\THis\Z');
        self::assertArchiveSchema($schema);

        return $schema;
    }

    public function schemaExists(string $schema): bool
    {
        if (! self::isTenantSchema($schema) && ! self::isArchiveSchema($schema)) {
            self::assertIdentifier($schema, 'schema');
        }

        return $this->admin()->selectOne(
            'select 1 from pg_catalog.pg_namespace where nspname = ?',
            [$schema],
        ) !== null;
    }

    /**
     * Creates tenant_<id> on the admin connection. Fails if the schema already
     * exists (the installer is responsible for cleaning empty leftovers first).
     */
    public function createTenantSchema(int $tenantId): string
    {
        $schema = $this->tenantSchema($tenantId);

        if ($this->schemaExists($schema)) {
            throw new RuntimeException("Schema [{$schema}] already exists.");
        }

        $connection = $this->admin();
        $connection->statement('create schema '.$this->quote($schema, $connection));

        return $schema;
    }

    /**
     * Renames tenant_<id> to its archive schema; the target must belong to the
     * same tenant and match archive_<id>_<UTC timestamp>.
     */
    public function renameTenantSchema(int $tenantId, string $archiveSchema): void
    {
        $source = $this->tenantSchema($tenantId);
        self::assertArchiveSchema($archiveSchema);

        if (! str_starts_with($archiveSchema, 'archive_'.$tenantId.'_')) {
            throw new InvalidArgumentException(
                "Archive schema [{$archiveSchema}] does not belong to tenant [{$tenantId}]."
            );
        }

        if (! $this->schemaExists($source)) {
            throw new RuntimeException("Schema [{$source}] does not exist.");
        }

        if ($this->schemaExists($archiveSchema)) {
            throw new RuntimeException("Schema [{$archiveSchema}] already exists.");
        }

        $connection = $this->admin();
        $connection->statement(
            'alter schema '.$this->quote($source, $connection).' rename to '.$this->quote($archiveSchema, $connection)
        );
    }

    /**
     * Design-doc §2.3 alias for renameTenantSchema().
     */
    public function renameSchema(int $tenantId, string $archiveSchema): void
    {
        $this->renameTenantSchema($tenantId, $archiveSchema);
    }

    /**
     * Idempotent drop restricted to managed tenant/archive schemas.
     */
    public function dropSchema(string $schema, bool $cascade = false): void
    {
        self::assertSafeSchema($schema);
        $connection = $this->admin();
        $connection->statement(
            'drop schema if exists '.$this->quote($schema, $connection).($cascade ? ' cascade' : ' restrict')
        );
    }

    /**
     * Tenant/archive search path: "<schema>", public (core is intentionally
     * excluded so missing tenant tables never fall back to shared core tables;
     * core tables are schema-qualified by models).
     */
    public function setSearchPath(string $schema, ?string $connection = null): void
    {
        self::assertSafeSchema($schema);
        $db = $this->connection($connection);
        $this->applySearchPath($db, $this->searchPathValue($db, $schema));
    }

    public function currentSearchPath(?string $connection = null): string
    {
        return $this->searchPathOf($this->connection($connection));
    }

    /**
     * Temporarily switches search_path for the callback and restores the
     * previous value in finally, including when the callback throws.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function runInSchema(string $schema, callable $callback, ?string $connection = null): mixed
    {
        self::assertSafeSchema($schema);
        $db = $this->connection($connection);
        $previous = $this->searchPathOf($db);

        $this->applySearchPath($db, $this->searchPathValue($db, $schema));

        try {
            return $callback();
        } finally {
            $this->applySearchPath($db, $previous);
        }
    }

    /**
     * Grants USAGE + SELECT only to the archive_reader role (creating a NOLOGIN
     * role when absent) and revokes existing write privileges. Idempotent.
     */
    public function grantReadOnly(string $schema, string $role = 'archive_reader'): void
    {
        self::assertSafeSchema($schema);
        self::assertIdentifier($role, 'role');

        $connection = $this->admin();

        if (! $this->schemaExists($schema)) {
            throw new RuntimeException("Schema [{$schema}] does not exist.");
        }

        $quotedSchema = $this->quote($schema, $connection);
        $quotedRole = $this->quote($role, $connection);

        $exists = $connection->selectOne('select 1 from pg_catalog.pg_roles where rolname = ?', [$role]);

        if ($exists === null) {
            $connection->statement(
                'create role '.$quotedRole.' nologin nosuperuser nocreatedb nocreaterole noreplication nobypassrls'
            );
        }

        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('grant usage on schema '.$quotedSchema.' to '.$quotedRole);
        $connection->statement('grant select on all tables in schema '.$quotedSchema.' to '.$quotedRole);
    }

    /**
     * @return list<string>
     */
    public function listTables(string $schema): array
    {
        if (! self::isTenantSchema($schema) && ! self::isArchiveSchema($schema)) {
            self::assertIdentifier($schema, 'schema');
        }

        $rows = $this->admin()->select(
            'select tablename from pg_catalog.pg_tables where schemaname = ? order by tablename',
            [$schema],
        );

        $tables = [];

        foreach ($rows as $row) {
            $name = is_object($row) ? ($row->tablename ?? null) : null;

            if (is_string($name)) {
                $tables[] = $name;
            }
        }

        return $tables;
    }

    private function admin(): Connection
    {
        return DB::connection($this->adminConnection);
    }

    private function connection(?string $connection = null): Connection
    {
        return DB::connection($connection);
    }

    private function quote(string $identifier, Connection $connection): string
    {
        return (string) $connection->getQueryGrammar()->wrap($identifier);
    }

    private function searchPathValue(Connection $connection, string $schema): string
    {
        return $this->quote($schema, $connection).', public';
    }

    private function applySearchPath(Connection $connection, string $value): void
    {
        $connection->selectOne('select set_config(?, ?, false)', ['search_path', $value]);
    }

    private function searchPathOf(Connection $connection): string
    {
        $row = $connection->selectOne("select current_setting('search_path') as search_path");
        $value = is_object($row) ? ($row->search_path ?? null) : null;

        if (! is_string($value)) {
            throw new RuntimeException('Unable to read PostgreSQL search_path.');
        }

        return $value;
    }
}
