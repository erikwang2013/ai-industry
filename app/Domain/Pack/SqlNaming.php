<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Identifier quoting, schema-name validation and 63-byte name fitting for DDL.
 *
 * Tenant schemas must match SchemaManager's tenant_<id> rule; preview schemas
 * use the internal preview_<tenant>_<token> pattern (design 01 §3.2). Every
 * identifier is quoted with doubled double quotes and names longer than
 * PostgreSQL's 63-byte limit are truncated with a deterministic hash suffix.
 */
final class SqlNaming
{
    public const MAX_BYTES = 63;

    private const PREVIEW_SCHEMA_PATTERN = '/^preview_[1-9][0-9]{0,18}_[a-z0-9]{4,32}$/';

    private const PREVIEW_TOKEN_PATTERN = '/^[a-z0-9]{4,32}$/';

    public static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    public static function tablePrefix(?string $connection = null): string
    {
        return (string) DB::connection($connection)->getTablePrefix();
    }

    public static function physicalTable(string $table, ?string $connection = null): string
    {
        return self::tablePrefix($connection).$table;
    }

    /**
     * Returns the physical table name and rejects logical names that overflow the 63-byte limit once prefixed.
     */
    public static function assertTableFits(string $table, ?string $connection = null): string
    {
        $prefix = self::tablePrefix($connection);
        $physical = $prefix.$table;

        if (strlen($physical) > self::MAX_BYTES) {
            throw new InvalidArgumentException(
                "Table name [{$table}] with prefix [{$prefix}] exceeds PostgreSQL's ".self::MAX_BYTES.'-byte identifier limit.'
            );
        }

        return $physical;
    }

    public static function assertSchemaName(string $schema): void
    {
        if (! SchemaManager::isTenantSchema($schema) && ! self::isPreviewSchema($schema)) {
            throw new InvalidArgumentException(
                "Invalid DDL schema [{$schema}]: expected tenant_<id> or preview_<id>_<token>."
            );
        }
    }

    public static function isPreviewSchema(string $schema): bool
    {
        return preg_match(self::PREVIEW_SCHEMA_PATTERN, $schema) === 1;
    }

    public static function previewSchemaName(int $tenantId, ?string $token = null): string
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $token ??= bin2hex(random_bytes(4));

        if (preg_match(self::PREVIEW_TOKEN_PATTERN, $token) !== 1) {
            throw new InvalidArgumentException(
                'Preview schema token must be 4-32 lowercase alphanumeric characters.'
            );
        }

        return "preview_{$tenantId}_{$token}";
    }

    /**
     * Fits a name into PostgreSQL's 63-byte identifier limit with a deterministic suffix.
     */
    public static function fit(string $name): string
    {
        if (strlen($name) <= self::MAX_BYTES) {
            return $name;
        }

        return substr($name, 0, self::MAX_BYTES - 9).'_'.substr(hash('sha256', $name), 0, 8);
    }
}
