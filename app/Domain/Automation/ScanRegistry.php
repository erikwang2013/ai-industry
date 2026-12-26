<?php

namespace App\Domain\Automation;

use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Tenancy\SchemaManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Schedule trigger scans: builtin names (purchase_due, task_overdue,
 * no_clock_in, delivery_due) and manifest-declared generic scans
 * {entity, filters, time_field, advance_days_expr}.
 *
 * @phpstan-type ScanConfig array{
 *     name: string,
 *     entity: string,
 *     time_field: string,
 *     filters: array<string, mixed>,
 *     advance_days_expr: mixed,
 *     threshold_key: string|null,
 *     overdue_only: bool
 * }
 * @phpstan-type ScanCandidate array{
 *     entity: string,
 *     id: int,
 *     record: array<string, mixed>,
 *     vars: array<string, mixed>
 * }
 */
final class ScanRegistry
{
    private const MAX_CANDIDATES = 500;

    /** @var array<string, ScanConfig> */
    private array $scans = [];

    public function __construct(private readonly EntitySchemaLoader $schemas)
    {
        $this->register('purchase_due', [
            'entity' => 'purchase_order',
            'time_field' => 'plan_delivery_date',
            'filters' => [],
            'advance_days_expr' => 'threshold.purchase_remind_days',
            'threshold_key' => 'threshold.purchase_remind_days',
            'overdue_only' => false,
        ]);

        $this->register('task_overdue', [
            'entity' => 'design_task',
            'time_field' => 'plan_finish',
            'filters' => [],
            'advance_days_expr' => 0,
            'threshold_key' => null,
            'overdue_only' => true,
        ]);

        // no_clock_in: open work-time rows (no clock-out) past their start time.
        $this->register('no_clock_in', [
            'entity' => 'work_time_record',
            'time_field' => 'start_time',
            'filters' => ['end_time' => null],
            'advance_days_expr' => 0,
            'threshold_key' => null,
            'overdue_only' => true,
        ]);

        $this->register('delivery_due', [
            'entity' => 'delivery_acceptance',
            'time_field' => 'delivery_date',
            'filters' => [],
            'advance_days_expr' => 'threshold.delivery_remind_days',
            'threshold_key' => 'threshold.delivery_remind_days',
            'overdue_only' => false,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function register(string $name, array $config): void
    {
        $entity = $config['entity'] ?? null;
        $timeField = $config['time_field'] ?? null;

        if (! is_string($entity) || ! SchemaManager::isValidIdentifier($entity)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Scan [{$name}] requires a valid entity.");
        }

        if (! is_string($timeField) || ! SchemaManager::isValidColumnIdentifier($timeField)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Scan [{$name}] requires a valid time_field.");
        }

        $this->scans[$name] = [
            'name' => $name,
            'entity' => $entity,
            'time_field' => $timeField,
            'filters' => is_array($config['filters'] ?? null) ? $config['filters'] : [],
            'advance_days_expr' => $config['advance_days_expr'] ?? 0,
            'threshold_key' => is_string($config['threshold_key'] ?? null) ? $config['threshold_key'] : null,
            'overdue_only' => ($config['overdue_only'] ?? false) === true,
        ];
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->scans);
    }

    /**
     * @return ScanConfig
     */
    public function resolve(mixed $scan): array
    {
        if (is_string($scan)) {
            $name = trim($scan);

            if (! isset($this->scans[$name])) {
                throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Unknown scan [{$name}].");
            }

            return $this->scans[$name];
        }

        if (! is_array($scan)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, 'Scan must be a builtin name or mapping.');
        }

        $entity = $scan['entity'] ?? null;
        $timeField = $scan['time_field'] ?? null;

        if (! is_string($entity) || ! SchemaManager::isValidIdentifier($entity)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, 'Generic scan requires a valid entity.');
        }

        if (! is_string($timeField) || ! SchemaManager::isValidColumnIdentifier($timeField)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, 'Generic scan requires a valid time_field.');
        }

        $filters = $scan['filters'] ?? [];

        if (! is_array($filters) || (array_is_list($filters) && $filters !== [])) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, 'Generic scan filters must be a mapping.');
        }

        return [
            'name' => 'generic',
            'entity' => $entity,
            'time_field' => $timeField,
            'filters' => $filters,
            'advance_days_expr' => $scan['advance_days_expr'] ?? 0,
            'threshold_key' => is_string($scan['threshold_key'] ?? null) ? $scan['threshold_key'] : null,
            'overdue_only' => ($scan['overdue_only'] ?? false) === true,
        ];
    }

    /**
     * @param  ScanConfig  $config
     * @param  array<string, mixed>  $thresholds
     * @return list<ScanCandidate>
     */
    public function candidates(int $tenantId, array $config, array $thresholds, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $schema = $this->schemas->load($tenantId, $config['entity']);
        $timeField = $config['time_field'];

        if (! $schema->hasColumn($timeField)) {
            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Scan time_field [{$config['entity']}.{$timeField}] does not exist.");
        }

        $isDate = $schema->fieldType($timeField) === 'date';
        $advanceDays = $this->advanceDays($config['advance_days_expr'], $thresholds);
        $query = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where('record_status', 'active');

        $this->applyFilters($query, $schema, $config['filters']);

        if ($isDate) {
            $today = $now->startOfDay();

            if ($config['overdue_only']) {
                $query->where($timeField, '<', $today->toDateString());
            } else {
                $query->where($timeField, '<=', $today->addDays($advanceDays)->toDateString());
            }
        } elseif ($config['overdue_only']) {
            $query->where($timeField, '<', $now);
        } else {
            $query->where($timeField, '<=', $now->addDays($advanceDays));
        }

        // shortcut: caps one scan run at 500 candidates, upgrade to cursor paging for larger batches.
        $rows = $query
            ->orderBy($timeField)
            ->orderBy($schema->primaryKey)
            ->limit(self::MAX_CANDIDATES)
            ->get();

        $candidates = [];

        foreach ($rows as $row) {
            $record = $schema->normalizeRow((array) $row);
            $rawTime = $record[$timeField] ?? null;
            $dueInDays = $this->dueInDays($rawTime, $now, $isDate);
            $vars = ['scan' => $config['name'], 'time_field' => $timeField];

            if ($dueInDays !== null) {
                $vars['due_in_days'] = $dueInDays;
            }

            $candidates[] = [
                'entity' => $config['entity'],
                'id' => (int) ($record[$schema->primaryKey] ?? $record['id'] ?? 0),
                'record' => $record,
                'vars' => $vars,
            ];
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, EntitySchema $schema, array $filters): void
    {
        foreach ($filters as $field => $value) {
            if (! SchemaManager::isValidColumnIdentifier($field) || ! $schema->hasColumn($field)) {
                throw AutomationException::failed(AutomationException::INVALID_DEFINITION, 'Scan filter references an unknown column.');
            }

            if ($value === null) {
                $query->whereNull($field);

                continue;
            }

            if (! is_array($value)) {
                $query->where($field, '=', $value);

                continue;
            }

            if (array_is_list($value)) {
                $query->whereIn($field, $value);

                continue;
            }

            foreach ($value as $operator => $operand) {
                switch ($operator) {
                    case 'in':
                    case 'not_in':
                        if (! is_array($operand)) {
                            throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Scan filter [{$operator}] requires a list.");
                        }

                        $operator === 'in' ? $query->whereIn($field, $operand) : $query->whereNotIn($field, $operand);

                        break;
                    case 'ne':
                    case '!=':
                        $query->where($field, '!=', $operand);

                        break;
                    case 'gt':
                        $query->where($field, '>', $operand);

                        break;
                    case 'gte':
                    case '>=':
                        $query->where($field, '>=', $operand);

                        break;
                    case 'lt':
                        $query->where($field, '<', $operand);

                        break;
                    case 'lte':
                    case '<=':
                        $query->where($field, '<=', $operand);

                        break;
                    default:
                        throw AutomationException::failed(AutomationException::INVALID_DEFINITION, "Unsupported scan filter operator [{$operator}].");
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $thresholds
     */
    private function advanceDays(mixed $expr, array $thresholds): int
    {
        if (is_int($expr) || is_float($expr)) {
            return max(0, (int) $expr);
        }

        if (! is_string($expr)) {
            return 0;
        }

        $trimmed = trim($expr);

        if (preg_match('/^-?[0-9]+$/', $trimmed) === 1) {
            return max(0, (int) $trimmed);
        }

        $key = str_starts_with($trimmed, 'threshold.') ? substr($trimmed, strlen('threshold.')) : $trimmed;
        $value = $thresholds[$key] ?? null;

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
            return max(0, (int) $value);
        }

        return 0;
    }

    private function dueInDays(mixed $rawTime, CarbonImmutable $now, bool $isDate): ?int
    {
        if (! is_string($rawTime) || trim($rawTime) === '') {
            return null;
        }

        try {
            $due = CarbonImmutable::parse($rawTime, $isDate ? $now->getTimezone() : null);
        } catch (Throwable) {
            return null;
        }

        if ($isDate) {
            return (int) round($now->startOfDay()->diffInDays($due->startOfDay(), false));
        }

        return (int) floor($now->diffInDays($due, false));
    }
}
