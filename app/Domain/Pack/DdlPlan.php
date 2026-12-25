<?php

namespace App\Domain\Pack;

/**
 * Planned DDL statements and preview summary for one target schema.
 *
 * Tables report total persisted columns (manifest fields plus appended system
 * columns), secondary index count (manifest indexes, reference auto-indexes and
 * the record_status index) and unique constraint count (field unique + unique_keys).
 */
final class DdlPlan
{
    /**
     * @param  list<string>  $statements
     * @param  list<array{name: string, columns: int, indexes: int, unique: int}>  $tables
     */
    public function __construct(
        public readonly string $schema,
        public readonly array $statements,
        public readonly array $tables,
    ) {}

    /**
     * Payload for preview_report.ddl (design 01 §3.2).
     *
     * @return array{schema: string, tables: list<array{name: string, columns: int, indexes: int, unique: int}>}
     */
    public function summary(): array
    {
        return [
            'schema' => $this->schema,
            'tables' => $this->tables,
        ];
    }
}
