<?php

namespace App\Domain\Record;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Schema-qualified, tenant-scoped persistence primitives for RecordService.
 */
final class RecordStore
{
    /**
     * @return array<string, mixed>
     */
    public function findActive(EntitySchema $schema, int $id, bool $lock = false): array
    {
        return $this->requireRecord($schema, $id, true, $lock);
    }

    /**
     * @return array<string, mixed>
     */
    public function lockActive(EntitySchema $schema, int $id): array
    {
        return $this->findActive($schema, $id, true);
    }

    /**
     * @return array<string, mixed>
     */
    public function find(EntitySchema $schema, int $id): array
    {
        return $this->requireRecord($schema, $id, false, false);
    }

    /**
     * Lock a record regardless of record_status (hard-delete path).
     *
     * @return array<string, mixed>
     */
    public function lockAny(EntitySchema $schema, int $id): array
    {
        return $this->requireRecord($schema, $id, false, true);
    }

    public function deleteById(EntitySchema $schema, int $id): int
    {
        return DB::table($schema->qualifiedTable())
            ->where('tenant_id', $schema->tenantId)
            ->where($schema->primaryKey, $id)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(EntitySchema $schema, array $row): int
    {
        try {
            return (int) DB::table($schema->qualifiedTable())->insertGetId($row, $schema->primaryKey);
        } catch (QueryException $exception) {
            throw $this->translateQueryException($schema, $exception);
        }
    }

    /**
     * Optimistic update guarded by tenant_id + version (+ active status).
     *
     * @param  array<string, mixed>  $updates
     */
    public function updateOptimistic(EntitySchema $schema, int $id, int $expectedVersion, array $updates, bool $activeOnly = true): int
    {
        $query = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $schema->tenantId)
            ->where($schema->primaryKey, $id)
            ->where('version', $expectedVersion);

        if ($activeOnly) {
            $query->where('record_status', 'active');
        }

        try {
            return $query->update($updates);
        } catch (QueryException $exception) {
            throw $this->translateQueryException($schema, $exception);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireRecord(EntitySchema $schema, int $id, bool $activeOnly, bool $lock): array
    {
        $query = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $schema->tenantId)
            ->where($schema->primaryKey, $id);

        if ($activeOnly) {
            $query->where('record_status', 'active');
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $row = $query->first();

        if ($row === null) {
            throw new RecordException('NOT_FOUND', 404, "Record [{$id}] was not found for entity [{$schema->entityKey}].");
        }

        /** @var array<string, mixed> $rowArray */
        $rowArray = (array) $row;

        return $schema->normalizeRow($rowArray);
    }

    private function translateQueryException(EntitySchema $schema, QueryException $exception): Throwable
    {
        $message = $exception->getMessage();
        $sqlState = null;

        foreach (['23505', '23514', '23503', '22001'] as $candidate) {
            if ((string) $exception->getCode() === $candidate || str_contains($message, $candidate)) {
                $sqlState = $candidate;

                break;
            }
        }

        if ($sqlState === null) {
            if (str_contains($message, 'duplicate key value violates unique constraint')) {
                $sqlState = '23505';
            } elseif (str_contains($message, 'violates check constraint')) {
                $sqlState = '23514';
            } elseif (str_contains($message, 'violates foreign key constraint')) {
                $sqlState = '23503';
            } elseif (str_contains($message, 'value too long for type')) {
                $sqlState = '22001';
            }
        }

        if ($sqlState === null) {
            return $exception;
        }

        $field = $this->fieldFromConstraint($schema, $message);
        $label = $field === '__form' ? 'Value' : "Field [{$field}]";
        $text = match ($sqlState) {
            '23505' => "{$label} violates a unique constraint.",
            '23514' => "{$label} violates a database check constraint.",
            '23503' => "{$label} references an invalid record.",
            default => "{$label} is too long.",
        };

        return new RecordValidationException([$field => [$text]]);
    }

    private function fieldFromConstraint(EntitySchema $schema, string $message): string
    {
        if (preg_match('/constraint "([^"]+)"/', $message, $matches) === 1) {
            $constraint = $matches[1];
            $matched = null;

            foreach (array_keys($schema->fields) as $key) {
                if (str_contains($constraint, $key) && ($matched === null || strlen($key) > strlen($matched))) {
                    $matched = $key;
                }
            }

            if ($matched !== null) {
                return $matched;
            }
        }

        if (preg_match('/Key \(([^)]+)\)=/', $message, $matches) === 1) {
            foreach (explode(',', $matches[1]) as $part) {
                $column = trim($part, ' "');

                if (isset($schema->fields[$column])) {
                    return $column;
                }
            }
        }

        return '__form';
    }
}
