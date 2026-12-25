<?php

namespace App\Domain\Tenancy;

use InvalidArgumentException;

/**
 * Manifest-derived whitelist for one tenant business table.
 *
 * Every identifier is validated at construction: entity keys and table names
 * must match ^[a-z][a-z0-9_]{2,62}$; columns use the 2-63 character column
 * pattern so the standard appended "id" primary key is valid. The design §3.3
 * system columns are always appended so manifests do not have to repeat them.
 */
final class EntityDefinition
{
    /**
     * Standard columns appended by DDL generation (§3.3).
     */
    public const SYSTEM_COLUMNS = [
        'id',
        'tenant_id',
        'record_status',
        'version',
        'created_at',
        'created_by',
        'updated_at',
        'updated_by',
    ];

    /**
     * Full whitelist: manifest columns followed by any missing system columns.
     *
     * @var list<string>
     */
    public readonly array $columns;

    /**
     * @var list<string>
     */
    public readonly array $businessKeys;

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $businessKeys
     */
    public function __construct(
        public readonly string $key,
        public readonly string $table,
        array $columns,
        public readonly string $primaryKey = 'id',
        array $businessKeys = [],
    ) {
        SchemaManager::assertIdentifier($key, 'entity key');
        SchemaManager::assertIdentifier($table, 'table name');
        SchemaManager::assertColumnIdentifier($primaryKey, 'primary key');

        $provided = [];

        foreach ($columns as $column) {
            if (! is_string($column)) {
                throw new InvalidArgumentException("Column names in entity [{$key}] must be strings.");
            }

            SchemaManager::assertColumnIdentifier($column);

            if (in_array($column, $provided, true)) {
                throw new InvalidArgumentException("Duplicate column [{$column}] in entity [{$key}].");
            }

            $provided[] = $column;
        }

        $this->columns = array_values(array_unique([...$provided, ...self::SYSTEM_COLUMNS]));

        if (! in_array($primaryKey, $this->columns, true)) {
            throw new InvalidArgumentException("Primary key [{$primaryKey}] is not a column of entity [{$key}].");
        }

        $validatedBusinessKeys = [];

        foreach ($businessKeys as $businessKey) {
            if (! is_string($businessKey)) {
                throw new InvalidArgumentException("Business key names in entity [{$key}] must be strings.");
            }

            SchemaManager::assertColumnIdentifier($businessKey, 'business key');

            if (! in_array($businessKey, $this->columns, true)) {
                throw new InvalidArgumentException(
                    "Business key [{$businessKey}] is not a column of entity [{$key}]."
                );
            }

            if (in_array($businessKey, $validatedBusinessKeys, true)) {
                throw new InvalidArgumentException(
                    "Duplicate business key [{$businessKey}] in entity [{$key}]."
                );
            }

            $validatedBusinessKeys[] = $businessKey;
        }

        $this->businessKeys = $validatedBusinessKeys;
    }
}
