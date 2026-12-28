<?php

namespace Tests\Support;

use App\Domain\Approval\ApprovalSubjectStore;
use App\Domain\Pack\SqlNaming;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DB-backed ApprovalSubjectStore fake for tests. Creates a per-instance table
 * core.approval_subject_fake_<hex> via DDL so it participates in the test
 * transaction (RefreshDatabase) and real DB rollbacks also revert subject
 * writes. Not production code.
 *
 * @phpstan-import-type ApprovalSubject from ApprovalSubjectStore
 */
class ApprovalSubjectStoreFake implements ApprovalSubjectStore
{
    private string $table;

    public function __construct()
    {
        $logical = 'approval_subject_fake_'.Str::lower(Str::random(12));
        $this->table = 'core.'.$logical;
        $physical = SqlNaming::quote('core').'.'.SqlNaming::quote(SqlNaming::physicalTable($logical));
        DB::statement("create table {$physical} (
            tenant_id bigint not null,
            business_type varchar(64) not null,
            business_id bigint not null,
            submitter_id bigint not null,
            approval_status varchar(32) not null,
            approver_id bigint null,
            submitted_at timestamptz null,
            decided_at timestamptz null,
            version integer not null default 0,
            primary key (tenant_id, business_type, business_id)
        )");
    }

    public function seed(
        int $tenantId,
        string $businessType,
        int $businessId,
        int $submitterId,
        string $status = 'draft',
        ?int $approverId = null,
        ?string $submittedAt = null,
        ?string $decidedAt = null,
    ): void {
        DB::table($this->table)->insert([
            'tenant_id' => $tenantId,
            'business_type' => $businessType,
            'business_id' => $businessId,
            'submitter_id' => $submitterId,
            'approval_status' => $status,
            'approver_id' => $approverId,
            'submitted_at' => $submittedAt,
            'decided_at' => $decidedAt,
            'version' => 0,
        ]);
    }

    public function get(int $tenantId, string $businessType, int $businessId): ?array
    {
        $row = DB::table($this->table)
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->first();

        return $row === null ? null : $this->hydrate($row);
    }

    public function lock(int $tenantId, string $businessType, int $businessId): ?array
    {
        $row = DB::table($this->table)
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->lockForUpdate()
            ->first();

        return $row === null ? null : $this->hydrate($row);
    }

    public function setPending(int $tenantId, string $businessType, int $businessId, int $approverId, CarbonInterface $submittedAt): void
    {
        $this->updateRow($tenantId, $businessType, $businessId, [
            'approval_status' => 'pending',
            'approver_id' => $approverId,
            'submitted_at' => CarbonImmutable::instance($submittedAt)->toIso8601String(),
            'decided_at' => null,
            'version' => DB::raw('version + 1'),
        ]);
    }

    public function setDecision(int $tenantId, string $businessType, int $businessId, string $status, CarbonInterface $decidedAt): void
    {
        $this->updateRow($tenantId, $businessType, $businessId, [
            'approval_status' => $status,
            'decided_at' => CarbonImmutable::instance($decidedAt)->toIso8601String(),
            'version' => DB::raw('version + 1'),
        ]);
    }

    public function updateApprover(int $tenantId, string $businessType, int $businessId, int $approverId): void
    {
        $this->updateRow($tenantId, $businessType, $businessId, [
            'approver_id' => $approverId,
            'version' => DB::raw('version + 1'),
        ]);
    }

    public function listPendingForApprover(int $tenantId, int $userId): array
    {
        $rows = DB::table($this->table)
            ->where('tenant_id', $tenantId)
            ->where('approver_id', $userId)
            ->where('approval_status', 'pending')
            ->orderBy('submitted_at')
            ->orderBy('business_id')
            ->get();

        return $this->hydrateAll($rows);
    }

    public function listBySubmitter(int $tenantId, int $userId): array
    {
        $rows = DB::table($this->table)
            ->where('tenant_id', $tenantId)
            ->where('submitter_id', $userId)
            ->orderByDesc('submitted_at')
            ->orderByDesc('business_id')
            ->get();

        return $this->hydrateAll($rows);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateRow(int $tenantId, string $businessType, int $businessId, array $values): void
    {
        $affected = DB::table($this->table)
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->update($values);

        if ($affected === 0) {
            throw new RuntimeException("Approval subject fake row not found: {$tenantId}/{$businessType}/{$businessId}");
        }
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<ApprovalSubject>
     */
    private function hydrateAll(iterable $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $result[] = $this->hydrate($row);
        }

        return $result;
    }

    /**
     * @return ApprovalSubject
     */
    private function hydrate(object $row): array
    {
        /** @var array{tenant_id: int|string, business_type: string, business_id: int|string, submitter_id: int|string, approval_status: string, approver_id: int|string|null, submitted_at: string|null, decided_at: string|null, version: int|string} $data */
        $data = (array) $row;

        return [
            'tenant_id' => (int) $data['tenant_id'],
            'business_type' => (string) $data['business_type'],
            'business_id' => (int) $data['business_id'],
            'submitter_id' => (int) $data['submitter_id'],
            'approval_status' => (string) $data['approval_status'],
            'approver_id' => $data['approver_id'] === null ? null : (int) $data['approver_id'],
            'submitted_at' => $this->iso($data['submitted_at']),
            'decided_at' => $this->iso($data['decided_at']),
            'version' => (int) $data['version'],
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }
}
