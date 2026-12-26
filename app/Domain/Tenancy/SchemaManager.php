<?php

namespace App\Domain\Tenancy;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * PostgreSQL schema lifecycle for tenant and archive schemas.
 *
 * Schema names are never taken raw from user input: tenant schemas are derived
 * from a positive tenant id (tenant_<id>), archives from tenant id + UTC
 * timestamp (archive_<id>_YYYYMMDDTHHMMSSZ), and all identifiers are validated
 * against strict lowercase regexes before quoting. Administrative DDL runs on
 * the configured schema admin connection (database.schema_admin_connection, the
 * env-driven "schema_admin" connection by default; empty falls back to the
 * default connection). core, public, pg_* and information_schema are refused by
 * every managed-schema operation.
 *
 * Archive read-only enforcement (design T-ENG-11) relies on role separation:
 * the admin connection logs in as the schema owner (needs CREATE on the database
 * and CREATEROLE to create/harden archive_reader), while database.schema_runtime_role
 * (a non-owner, non-SUPERUSER/BYPASSRLS role, not a member of the owner) is
 * granted DML on active tenant schemas and only USAGE+SELECT after rename. In
 * production the default application connection must authenticate as that
 * runtime role (or SET ROLE to it), which renameTenantSchema asserts; rename and
 * privilege/default-privilege rewrites run in one transaction. When no runtime
 * role is configured (local default-connection fallback), the application/owner
 * role keeps owner privileges over archived schemas, so only archive_reader is
 * read-only; production renameTenantSchema refuses to archive without a runtime
 * role and a separate admin connection.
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

    private readonly ?string $runtimeRole;

    public function __construct(?string $adminConnection = null, ?string $runtimeRole = null)
    {
        if ($adminConnection === null) {
            $configured = config('database.schema_admin_connection');
            $adminConnection = is_string($configured) && $configured !== '' ? $configured : null;
        }

        if ($runtimeRole === null) {
            $configured = config('database.schema_runtime_role');
            $runtimeRole = is_string($configured) && $configured !== '' ? $configured : null;
        }

        if ($runtimeRole !== null) {
            self::assertIdentifier($runtimeRole, 'runtime role');
        }

        $this->adminConnection = $adminConnection;
        $this->runtimeRole = $runtimeRole;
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
     * True only when a separate admin connection and a runtime role are
     * configured and verifiably separated from the owner. False in the
     * default-connection fallback, where the schema owner (the app role) can
     * still write archived tables.
     */
    public function archiveReadOnlyEnforced(): bool
    {
        if ($this->runtimeRole === null || $this->adminConnection === null) {
            return false;
        }

        try {
            $connection = $this->admin();
            $this->assertRuntimeRoleSeparate($connection, $this->runtimeRole, $this->currentUser($connection));

            if (config('app.env') === 'production') {
                $this->assertRuntimeConnectionRole($this->runtimeRole);
            }

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Creates tenant_<id> on the admin connection. Fails if the schema already
     * exists (the installer is responsible for cleaning empty leftovers first).
     * With a configured runtime role, grants active-tenant DML (tables/sequences,
     * including defaults for future owner DDL) to that role and revokes PUBLIC.
     */
    public function createTenantSchema(int $tenantId): string
    {
        $schema = $this->tenantSchema($tenantId);

        if ($this->schemaExists($schema)) {
            throw new RuntimeException("Schema [{$schema}] already exists.");
        }

        $connection = $this->admin();
        $runtimeRole = $this->runtimeRole;

        if ($runtimeRole !== null) {
            $this->assertRuntimeRoleSeparate($connection, $runtimeRole, $this->currentUser($connection));
        }

        $connection->statement('create schema '.$this->quote($schema, $connection));

        if ($runtimeRole !== null) {
            $this->grantActivePrivileges($connection, $schema, $this->schemaOwner($connection, $schema), $runtimeRole);
        }

        return $schema;
    }

    /**
     * Renames tenant_<id> to its archive schema; the target must belong to the
     * same tenant and match archive_<id>_<UTC timestamp>. With a runtime role
     * configured, runtime write privileges (and defaults) are revoked so only
     * USAGE+SELECT remain; archive_reader is granted read-only as well. The
     * rename and privilege rewrite run in one transaction. In production the
     * default connection must authenticate as the configured runtime role.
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
        $owner = $this->schemaOwner($connection, $source);
        $runtimeRole = $this->runtimeRole;
        $production = config('app.env') === 'production';

        if ($runtimeRole !== null && $this->adminConnection !== null) {
            if ($production) {
                $this->assertRuntimeConnectionRole($runtimeRole);
            }

            $this->assertRuntimeRoleSeparate($connection, $runtimeRole, $owner);
        } elseif ($production) {
            throw new RuntimeException(
                'DB_SCHEMA_RUNTIME_ROLE and a separate schema admin connection (DB_SCHEMA_ADMIN_CONNECTION / '
                .'DB_SCHEMA_ADMIN_*) must be configured in production with a non-owner runtime role so archive '
                .'schemas are read-only for the application role.'
            );
        }

        $connection->transaction(function () use ($connection, $source, $archiveSchema, $owner, $runtimeRole): void {
            $connection->statement(
                'alter schema '.$this->quote($source, $connection).' rename to '.$this->quote($archiveSchema, $connection)
            );

            if ($runtimeRole !== null) {
                $this->restrictArchivePrivileges($connection, $archiveSchema, $owner, $runtimeRole);
            }

            $this->grantReadOnly($archiveSchema);
        });

        if ($runtimeRole === null || $this->adminConnection === null) {
            Log::warning(
                "Archive schema [{$archiveSchema}] is read-only only for archive_reader; the default "
                .'schema owner/application role can still write. Configure DB_SCHEMA_ADMIN_CONNECTION and '
                .'DB_SCHEMA_RUNTIME_ROLE with a non-owner runtime role.'
            );
        }
    }

    /**
     * Design-doc §2.3 alias for renameTenantSchema().
     */
    public function renameSchema(int $tenantId, string $archiveSchema): void
    {
        $this->renameTenantSchema($tenantId, $archiveSchema);
    }

    /**
     * Reverses renameTenantSchema() during a failed switch or explicit
     * rollback: archive_<id>_<UTC> becomes tenant_<id> again, archive_reader
     * grants/defaults are removed, and the runtime role regains active DML.
     */
    public function restoreTenantSchemaFromArchive(int $tenantId, string $archiveSchema): string
    {
        $target = $this->tenantSchema($tenantId);
        self::assertArchiveSchema($archiveSchema);

        if (! str_starts_with($archiveSchema, 'archive_'.$tenantId.'_')) {
            throw new InvalidArgumentException(
                "Archive schema [{$archiveSchema}] does not belong to tenant [{$tenantId}]."
            );
        }

        if (! $this->schemaExists($archiveSchema)) {
            throw new RuntimeException("Schema [{$archiveSchema}] does not exist.");
        }

        if ($this->schemaExists($target)) {
            throw new RuntimeException("Schema [{$target}] already exists.");
        }

        $connection = $this->admin();
        $owner = $this->schemaOwner($connection, $archiveSchema);
        $runtimeRole = $this->runtimeRole;
        $production = config('app.env') === 'production';

        if ($runtimeRole !== null && $this->adminConnection !== null) {
            if ($production) {
                $this->assertRuntimeConnectionRole($runtimeRole);
            }

            $this->assertRuntimeRoleSeparate($connection, $runtimeRole, $owner);
        } elseif ($production) {
            throw new RuntimeException(
                'DB_SCHEMA_RUNTIME_ROLE and a separate schema admin connection must be configured in production '
                .'to restore archived tenant schemas.'
            );
        }

        $connection->transaction(function () use ($connection, $archiveSchema, $target, $owner, $runtimeRole): void {
            $connection->statement(
                'alter schema '.$this->quote($archiveSchema, $connection).' rename to '.$this->quote($target, $connection)
            );
            $this->revokeArchiveReader($connection, $target, $owner);

            if ($runtimeRole !== null) {
                $this->grantActivePrivileges($connection, $target, $owner, $runtimeRole);
            }
        });

        if ($runtimeRole === null || $this->adminConnection === null) {
            Log::warning(
                "Restored schema [{$target}] without a configured runtime role; archive_reader grants were revoked."
            );
        }

        return $target;
    }

    /**
     * @return list<string>
     */
    public function listArchiveSchemas(int $tenantId): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $rows = $this->admin()->select(
            'select nspname from pg_catalog.pg_namespace where nspname like ? order by nspname',
            ['archive_'.$tenantId.'_%'],
        );
        $schemas = [];

        foreach ($rows as $row) {
            $name = is_object($row) ? ($row->nspname ?? null) : null;

            if (is_string($name) && self::isArchiveSchema($name) && str_starts_with($name, 'archive_'.$tenantId.'_')) {
                $schemas[] = $name;
            }
        }

        return $schemas;
    }

    private function revokeArchiveReader(Connection $connection, string $schema, string $owner): void
    {
        $role = 'archive_reader';
        $exists = $connection->selectOne('select 1 from pg_catalog.pg_roles where rolname = ?', [$role]);
        if ($exists === null) {
            return;
        }

        $quotedSchema = $this->quote($schema, $connection);
        $quotedRole = $this->quote($role, $connection);
        $quotedOwner = $this->quote($owner, $connection);
        $connection->statement('revoke all on schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on tables from '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on sequences from '.$quotedRole
        );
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
     * role when absent) and revokes existing write privileges. An existing role
     * with unsafe attributes is altered to NOLOGIN/NOSUPERUSER/... or rejected
     * by PostgreSQL if the admin connection cannot change those attributes.
     * Default privileges for the schema owner are set to SELECT-only too.
     * Requires the schema admin role to have CREATEROLE. Idempotent.
     */
    public function grantReadOnly(string $schema, string $role = 'archive_reader'): void
    {
        self::assertSafeSchema($schema);
        self::assertIdentifier($role, 'role');

        $connection = $this->admin();

        if (! $this->schemaExists($schema)) {
            throw new RuntimeException("Schema [{$schema}] does not exist.");
        }

        $owner = $this->schemaOwner($connection, $schema);
        $quotedSchema = $this->quote($schema, $connection);
        $quotedRole = $this->quote($role, $connection);
        $quotedOwner = $this->quote($owner, $connection);

        $existing = $connection->selectOne(
            'select rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls
             from pg_catalog.pg_roles where rolname = ?',
            [$role],
        );

        if ($existing === null) {
            $connection->statement(
                'create role '.$quotedRole.' nologin nosuperuser nocreatedb nocreaterole noreplication nobypassrls'
            );
        } else {
            $hardening = [];

            foreach ([
                'rolcanlogin' => 'nologin',
                'rolsuper' => 'nosuperuser',
                'rolcreatedb' => 'nocreatedb',
                'rolcreaterole' => 'nocreaterole',
                'rolreplication' => 'noreplication',
                'rolbypassrls' => 'nobypassrls',
            ] as $attribute => $clause) {
                if ((bool) ($existing->{$attribute} ?? false)) {
                    $hardening[] = $clause;
                }
            }

            if ($hardening !== []) {
                $connection->statement('alter role '.$quotedRole.' '.implode(' ', $hardening));
            }
        }

        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('grant usage on schema '.$quotedSchema.' to '.$quotedRole);
        $connection->statement('grant select on all tables in schema '.$quotedSchema.' to '.$quotedRole);

        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on tables from '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on sequences from '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' grant select on tables to '.$quotedRole
        );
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

    private function grantActivePrivileges(Connection $connection, string $schema, string $owner, string $runtimeRole): void
    {
        $quotedSchema = $this->quote($schema, $connection);
        $quotedRole = $this->quote($runtimeRole, $connection);
        $quotedOwner = $this->quote($owner, $connection);

        $connection->statement('revoke all on schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from public');

        $connection->statement('grant usage on schema '.$quotedSchema.' to '.$quotedRole);
        $connection->statement(
            'grant select, insert, update, delete on all tables in schema '.$quotedSchema.' to '.$quotedRole
        );
        $connection->statement(
            'grant usage, select on all sequences in schema '.$quotedSchema.' to '.$quotedRole
        );

        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' grant select, insert, update, delete on tables to '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' grant usage, select on sequences to '.$quotedRole
        );
    }

    private function restrictArchivePrivileges(
        Connection $connection,
        string $schema,
        string $owner,
        string $runtimeRole,
    ): void {
        $quotedSchema = $this->quote($schema, $connection);
        $quotedRole = $this->quote($runtimeRole, $connection);
        $quotedOwner = $this->quote($owner, $connection);

        $connection->statement('revoke all on schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from public');
        $connection->statement('revoke all on schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all tables in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('revoke all on all sequences in schema '.$quotedSchema.' from '.$quotedRole);
        $connection->statement('grant usage on schema '.$quotedSchema.' to '.$quotedRole);
        $connection->statement('grant select on all tables in schema '.$quotedSchema.' to '.$quotedRole);

        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on tables from '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' revoke all on sequences from '.$quotedRole
        );
        $connection->statement(
            'alter default privileges for role '.$quotedOwner.' in schema '.$quotedSchema
            .' grant select on tables to '.$quotedRole
        );
    }

    private function assertRuntimeRoleSeparate(Connection $connection, string $runtimeRole, string $owner): void
    {
        if ($runtimeRole === $owner) {
            throw new RuntimeException(
                "Runtime role [{$runtimeRole}] must be separate from the schema admin/owner role [{$owner}] "
                .'to enforce archive read-only. Set DB_SCHEMA_ADMIN_USERNAME/PASSWORD to a separate schema owner login.'
            );
        }

        $role = $connection->selectOne(
            'select rolsuper, rolbypassrls from pg_catalog.pg_roles where rolname = ?',
            [$runtimeRole],
        );

        if ($role === null) {
            throw new RuntimeException("Runtime role [{$runtimeRole}] does not exist.");
        }

        if ((bool) ($role->rolsuper ?? false) || (bool) ($role->rolbypassrls ?? false)) {
            throw new RuntimeException(
                "Runtime role [{$runtimeRole}] must not be SUPERUSER or BYPASSRLS to enforce archive read-only."
            );
        }

        if ($this->roleIsMemberOf($connection, $runtimeRole, $owner)) {
            throw new RuntimeException(
                "Runtime role [{$runtimeRole}] must not be a member of schema admin/owner role [{$owner}] "
                .'to enforce archive read-only.'
            );
        }
    }

    private function roleIsMemberOf(Connection $connection, string $role, string $owner): bool
    {
        $row = $connection->selectOne('select pg_has_role(?, ?, ?) as is_member', [$role, $owner, 'MEMBER']);

        return is_object($row) && (bool) ($row->is_member ?? false);
    }

    private function assertRuntimeConnectionRole(string $runtimeRole): void
    {
        $actual = $this->currentUser($this->connection());

        if ($actual !== $runtimeRole) {
            throw new RuntimeException(
                "Default database connection user [{$actual}] must match DB_SCHEMA_RUNTIME_ROLE [{$runtimeRole}] "
                .'in production so the application credential cannot write archive schemas. Authenticate the app '
                .'as the non-owner runtime role (or SET ROLE to it) and set DB_SCHEMA_ADMIN_USERNAME/PASSWORD to '
                .'a separate schema owner login.'
            );
        }
    }

    private function currentUser(Connection $connection): string
    {
        $row = $connection->selectOne('select current_user as name');
        $name = is_object($row) ? ($row->name ?? null) : null;

        if (! is_string($name) || $name === '') {
            throw new RuntimeException('Unable to resolve current PostgreSQL user.');
        }

        return $name;
    }

    private function schemaOwner(Connection $connection, string $schema): string
    {
        $row = $connection->selectOne(
            'select pg_get_userbyid(n.nspowner) as owner from pg_catalog.pg_namespace n where n.nspname = ?',
            [$schema],
        );
        $owner = is_object($row) ? ($row->owner ?? null) : null;

        if (! is_string($owner) || $owner === '') {
            throw new RuntimeException("Unable to resolve owner of schema [{$schema}].");
        }

        return $owner;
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
