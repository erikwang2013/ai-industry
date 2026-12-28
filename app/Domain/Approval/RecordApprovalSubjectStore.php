<?php

namespace App\Domain\Approval;

use App\Domain\Query\QueryDsl;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Generic entity-backed approval subject adapter: maps a tenant business
 * record's approval_status / approver_id / submitted_at / decided_at columns
 * (submitter = created_by, owner_id, user_id or submitter_id) to the
 * ApprovalSubject shape. Entities without those physical columns are not
 * approval-enabled and resolve as missing; no other table or column names are
 * ever assembled from caller input (identifier whitelist comes from the entity
 * manifest via EntitySchemaLoader).
 *
 * @phpstan-import-type ApprovalSubject from ApprovalSubjectStore
 */
class RecordApprovalSubjectStore implements ApprovalSubjectStore
{
    private const APPROVAL_COLUMNS = ['approval_status', 'approver_id', 'submitted_at', 'decided_at'];

    private const SUBMITTER_COLUMNS = ['created_by', 'owner_id', 'user_id', 'submitter_id'];

    public function __construct(private readonly EntitySchemaLoader $schemas) {}

    public function get(int $tenantId, string $businessType, int $businessId): ?array
    {
        if ($businessId <= 0) {
            return null;
        }

        $schema = $this->resolveSchema($tenantId, $businessType);

        if ($schema === null) {
            return null;
        }

        $row = $this->baseQuery($schema, $tenantId)->where($schema->primaryKey, $businessId)->first();

        return $row === null ? null : $this->hydrate($schema, $businessType, (array) $row);
    }

    public function lock(int $tenantId, string $businessType, int $businessId): ?array
    {
        if ($businessId <= 0) {
            return null;
        }

        $schema = $this->resolveSchema($tenantId, $businessType);

        if ($schema === null) {
            return null;
        }

        $row = $this->baseQuery($schema, $tenantId)
            ->where($schema->primaryKey, $businessId)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : $this->hydrate($schema, $businessType, (array) $row);
    }

    public function setPending(int $tenantId, string $businessType, int $businessId, int $approverId, CarbonInterface $submittedAt): void
    {
        $schema = $this->requireSchema($tenantId, $businessType);
        $this->updateRow($schema, $tenantId, $businessId, [
            'approval_status' => 'pending',
            'approver_id' => $approverId,
            'submitted_at' => CarbonImmutable::instance($submittedAt)->toIso8601String(),
            'decided_at' => null,
        ]);
    }

    public function setDecision(int $tenantId, string $businessType, int $businessId, string $status, CarbonInterface $decidedAt): void
    {
        $schema = $this->requireSchema($tenantId, $businessType);
        $this->updateRow($schema, $tenantId, $businessId, [
            'approval_status' => $status,
            'decided_at' => CarbonImmutable::instance($decidedAt)->toIso8601String(),
        ]);
    }

    public function updateApprover(int $tenantId, string $businessType, int $businessId, int $approverId): void
    {
        $schema = $this->requireSchema($tenantId, $businessType);
        $this->updateRow($schema, $tenantId, $businessId, ['approver_id' => $approverId]);
    }

    public function listPendingForApprover(int $tenantId, int $userId): array
    {
        return $this->listByColumn($tenantId, 'approver_id', $userId, 'pending', 'submitted_at', 'asc');
    }

    public function listBySubmitter(int $tenantId, int $userId): array
    {
        // The submitter column varies per entity, so candidates are scanned per
        // approval-enabled entity key in the tenant's active manifest.
        $items = [];

        foreach ($this->schemas->entityKeys($tenantId) as $entityKey) {
            $schema = $this->resolveSchema($tenantId, $entityKey);
            $submitterColumn = $schema === null ? null : $this->submitterColumn($schema);

            if ($schema === null || $submitterColumn === null) {
                continue;
            }

            $rows = $this->baseQuery($schema, $tenantId)
                ->where($submitterColumn, $userId)
                ->orderByDesc('submitted_at')
                ->orderByDesc($schema->primaryKey)
                ->get()
                ->all();

            foreach ($rows as $row) {
                $items[] = $this->hydrate($schema, $entityKey, (array) $row);
            }
        }

        usort($items, static function (array $left, array $right): int {
            return [$right['submitted_at'] ?? '', $right['business_id']] <=> [$left['submitted_at'] ?? '', $left['business_id']];
        });

        return $items;
    }

    /**
     * @return list<ApprovalSubject>
     */
    private function listByColumn(
        int $tenantId,
        string $column,
        int $userId,
        ?string $status,
        string $orderColumn,
        string $direction,
    ): array {
        $items = [];

        foreach ($this->schemas->entityKeys($tenantId) as $entityKey) {
            $schema = $this->resolveSchema($tenantId, $entityKey);

            if ($schema === null) {
                continue;
            }

            $query = $this->baseQuery($schema, $tenantId)->where($column, $userId);

            if ($status !== null) {
                $query->where('approval_status', $status);
            }

            $rows = $query->orderBy($orderColumn, $direction)
                ->orderBy($schema->primaryKey, $direction)
                ->get()
                ->all();

            foreach ($rows as $row) {
                $items[] = $this->hydrate($schema, $entityKey, (array) $row);
            }
        }

        usort($items, static function (array $left, array $right) use ($direction): int {
            $cmp = strcmp((string) ($left['submitted_at'] ?? ''), (string) ($right['submitted_at'] ?? ''));

            return $direction === 'asc' ? $cmp : -$cmp;
        });

        return $items;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateRow(EntitySchema $schema, int $tenantId, int $businessId, array $values): void
    {
        if ($schema->hasColumn('version')) {
            $values['version'] = DB::raw('version + 1');
        }

        $affected = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $businessId)
            ->update($values);

        if ($affected === 0) {
            throw new RuntimeException("Approval subject row [{$schema->entityKey}#{$businessId}] was not found.");
        }
    }

    private function baseQuery(EntitySchema $schema, int $tenantId): Builder
    {
        $query = DB::table($schema->qualifiedTable())->where('tenant_id', $tenantId);

        if ($schema->hasColumn('record_status')) {
            $query->where('record_status', 'active');
        }

        return $query;
    }

    private function resolveSchema(int $tenantId, string $businessType): ?EntitySchema
    {
        if ($tenantId <= 0 || ! QueryDsl::isIdentifier($businessType)) {
            return null;
        }

        try {
            $schema = $this->schemas->load($tenantId, $businessType);
        } catch (RecordException) {
            return null;
        }

        if (! $schema->hasColumn('tenant_id')) {
            return null;
        }

        foreach (self::APPROVAL_COLUMNS as $column) {
            if (! $schema->hasColumn($column)) {
                return null;
            }
        }

        return $schema;
    }

    private function requireSchema(int $tenantId, string $businessType): EntitySchema
    {
        $schema = $this->resolveSchema($tenantId, $businessType);

        if ($schema === null) {
            throw new RuntimeException("Entity [{$businessType}] is not approval-enabled for tenant [{$tenantId}].");
        }

        return $schema;
    }

    private function submitterColumn(EntitySchema $schema): ?string
    {
        foreach (self::SUBMITTER_COLUMNS as $column) {
            if ($schema->hasColumn($column)) {
                return $column;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return ApprovalSubject
     */
    private function hydrate(EntitySchema $schema, string $businessType, array $data): array
    {
        $submitterColumn = $this->submitterColumn($schema);
        $submitterId = $submitterColumn !== null && is_numeric($data[$submitterColumn] ?? null)
            ? (int) $data[$submitterColumn]
            : 0;

        return [
            'tenant_id' => $schema->tenantId,
            'business_type' => $businessType,
            'business_id' => (int) $data[$schema->primaryKey],
            'submitter_id' => $submitterId,
            'approval_status' => is_string($data['approval_status'] ?? null) ? $data['approval_status'] : 'draft',
            'approver_id' => is_numeric($data['approver_id'] ?? null) ? (int) $data['approver_id'] : null,
            'submitted_at' => $this->iso($data['submitted_at'] ?? null),
            'decided_at' => $this->iso($data['decided_at'] ?? null),
            'version' => is_numeric($data['version'] ?? null) ? (int) $data['version'] : 0,
        ];
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->toIso8601String();
        }

        if (is_string($value)) {
            return CarbonImmutable::parse($value)->toIso8601String();
        }

        return null;
    }
}
