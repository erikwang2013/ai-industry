<?php

namespace App\Domain\Retention;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\DataRequest\DataRequestService;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\DataRequest;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * B14 retention scan: counts items older than each configured retention.*_days
 * threshold and creates one pending retention_cleanup data request per due
 * category (idempotent while an open request exists). It only produces
 * todo/report data; physical deletion and archive schema cleanup (SW10 /
 * pack:cleanup-archives) stay behind manual confirmation and approval in a
 * later phase.
 *
 * @phpstan-type RetentionCategory array{
 *     config_key: string,
 *     configured: bool,
 *     retention_days: int|null,
 *     cutoff: string|null,
 *     due_count: int,
 *     detail: array<string, mixed>
 * }
 * @phpstan-type RetentionTenantReport array{
 *     tenant_id: int,
 *     tenant_code: string,
 *     scanned_at: string,
 *     categories: array<string, RetentionCategory>,
 *     created_requests: list<array{id: int, category: string, subject_ref: string, status: string, due_count: int}>,
 *     existing_requests: list<array{id: int, category: string, subject_ref: string, status: string}>,
 *     created_request_ids: list<int>,
 *     requests_skipped: string|null
 * }
 * @phpstan-type RetentionScanReport array{
 *     scanned_at: string,
 *     tenant_count: int,
 *     tenants: list<RetentionTenantReport>,
 *     created_request_ids: list<int>,
 *     created_count: int
 * }
 */
class RetentionService
{
    private const CATEGORY_KEYS = [
        'log' => 'retention.log_days',
        'attachment' => 'retention.attachment_days',
        'business' => 'retention.business_days',
        'archive' => 'retention.archive_days',
        'llm_log' => 'retention.llm_log_days',
    ];

    public function __construct(
        private readonly ConfigService $config,
        private readonly EntitySchemaLoader $schemas,
        private readonly DataRequestService $dataRequests,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return RetentionScanReport
     */
    public function scan(?int $tenantId = null): array
    {
        if ($tenantId !== null) {
            app(FeatureFlagService::class)->assertEnabled('retention', $tenantId);
            $tenant = SysTenant::query()->find($tenantId);

            if (! $tenant instanceof SysTenant) {
                throw new RetentionException('RETENTION_TENANT_NOT_FOUND', 404, "Tenant [{$tenantId}] was not found.");
            }

            if ($tenant->status === 'terminated') {
                throw new RetentionException('RETENTION_TENANT_INACTIVE', 409, "Tenant [{$tenantId}] is terminated and cannot be scanned.");
            }

            $tenants = [$tenant];
        } else {
            $tenants = SysTenant::query()->where('status', 'active')->orderBy('id')->get()->all();
        }

        $reports = [];
        $createdIds = [];

        foreach ($tenants as $tenant) {
            $report = $this->scanTenant($tenant);
            $reports[] = $report;

            foreach ($report['created_request_ids'] as $createdId) {
                $createdIds[] = $createdId;
            }
        }

        return [
            'scanned_at' => now()->toIso8601String(),
            'tenant_count' => count($reports),
            'tenants' => $reports,
            'created_request_ids' => $createdIds,
            'created_count' => count($createdIds),
        ];
    }

    /**
     * @return array{
     *     tenant_id: int,
     *     generated_at: string,
     *     categories: array<string, RetentionCategory>,
     *     open_requests: list<array{id: int, subject_ref: string, status: string, created_at: string|null}>
     * }
     */
    public function summary(int $tenantId): array
    {
        app(FeatureFlagService::class)->assertEnabled('retention', $tenantId);
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new RetentionException('RETENTION_TENANT_NOT_FOUND', 404, "Tenant [{$tenantId}] was not found.");
        }

        $openRequests = [];

        $rows = DataRequest::query()
            ->where('tenant_id', $tenantId)
            ->where('request_type', 'retention_cleanup')
            ->whereIn('status', [DataRequestService::STATUS_PENDING, DataRequestService::STATUS_PROCESSING])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            $openRequests[] = [
                'id' => (int) $row->id,
                'subject_ref' => $row->subject_ref,
                'status' => $row->status,
                'created_at' => $row->created_at->toIso8601String(),
            ];
        }

        return [
            'tenant_id' => (int) $tenant->id,
            'generated_at' => now()->toIso8601String(),
            'categories' => $this->dueCategories($tenant),
            'open_requests' => $openRequests,
        ];
    }

    /**
     * @return RetentionTenantReport
     */
    private function scanTenant(SysTenant $tenant): array
    {
        $categories = $this->dueCategories($tenant);
        $created = [];
        $existing = [];
        $requestsSkipped = $tenant->status === 'active' ? null : 'tenant_not_active';

        foreach ($categories as $category => $info) {
            if ($info['due_count'] <= 0) {
                continue;
            }

            $subjectRef = 'retention:'.$category;
            $open = DataRequest::query()
                ->where('tenant_id', $tenant->id)
                ->where('request_type', 'retention_cleanup')
                ->where('subject_ref', $subjectRef)
                ->whereIn('status', [DataRequestService::STATUS_PENDING, DataRequestService::STATUS_PROCESSING])
                ->orderBy('id')
                ->first();

            if ($open instanceof DataRequest) {
                $existing[] = [
                    'id' => (int) $open->id,
                    'category' => $category,
                    'subject_ref' => $subjectRef,
                    'status' => $open->status,
                ];

                continue;
            }

            if ($tenant->status !== 'active') {
                $requestsSkipped = 'tenant_not_active';

                continue;
            }

            // shortcut: two concurrent scans could both pass the open-request check and create duplicates; add a partial unique index if retention runs on multiple schedulers.
            $request = $this->dataRequests->createSystem($tenant->id, [
                'request_type' => 'retention_cleanup',
                'subject_ref' => $subjectRef,
                'applicant' => 'system:retention',
                'note' => sprintf(
                    'Retention scan found %d due item(s) for %s (retention_days=%d, cutoff=%s).',
                    $info['due_count'],
                    $category,
                    $info['retention_days'] ?? 0,
                    $info['cutoff'] ?? '',
                ),
            ]);
            $created[] = [
                'id' => (int) $request->id,
                'category' => $category,
                'subject_ref' => $subjectRef,
                'status' => $request->status,
                'due_count' => $info['due_count'],
            ];
        }

        $createdIds = [];

        foreach ($created as $item) {
            $createdIds[] = $item['id'];
        }

        $existingIds = [];

        foreach ($existing as $item) {
            $existingIds[] = $item['id'];
        }

        $categorySummary = [];

        foreach ($categories as $category => $info) {
            $categorySummary[$category] = [
                'configured' => $info['configured'],
                'retention_days' => $info['retention_days'],
                'due_count' => $info['due_count'],
            ];
        }

        $this->logger->log(
            'retention.scan',
            'retention',
            (string) $tenant->id,
            null,
            [
                'tenant_id' => (int) $tenant->id,
                'categories' => $categorySummary,
                'created_request_ids' => $createdIds,
                'existing_request_ids' => $existingIds,
            ],
            overrides: ['tenant_id' => (int) $tenant->id, 'actor_type' => 'system', 'actor_id' => null],
        );

        return [
            'tenant_id' => (int) $tenant->id,
            'tenant_code' => $tenant->tenant_code,
            'scanned_at' => now()->toIso8601String(),
            'categories' => $categories,
            'created_requests' => $created,
            'existing_requests' => $existing,
            'created_request_ids' => $createdIds,
            'requests_skipped' => $requestsSkipped,
        ];
    }

    /**
     * @return array<string, RetentionCategory>
     */
    private function dueCategories(SysTenant $tenant): array
    {
        $packId = $this->activePackId($tenant);
        $categories = [];

        foreach (self::CATEGORY_KEYS as $category => $configKey) {
            $days = $this->configuredDays((int) $tenant->id, $configKey, $packId);

            if ($days === null) {
                $categories[$category] = [
                    'config_key' => $configKey,
                    'configured' => false,
                    'retention_days' => null,
                    'cutoff' => null,
                    'due_count' => 0,
                    'detail' => [],
                ];

                continue;
            }

            $cutoff = now()->subDays($days);
            $due = $this->countDue($category, $tenant, $cutoff);
            $categories[$category] = [
                'config_key' => $configKey,
                'configured' => true,
                'retention_days' => $days,
                'cutoff' => $cutoff->toIso8601String(),
                'due_count' => $due['due_count'],
                'detail' => $due['detail'],
            ];
        }

        return $categories;
    }

    /**
     * @return array{due_count: int, detail: array<string, mixed>}
     */
    private function countDue(string $category, SysTenant $tenant, CarbonInterface $cutoff): array
    {
        $tenantId = (int) $tenant->id;

        return match ($category) {
            'log' => [
                'due_count' => (int) DB::table('core.operation_log')
                    ->where('tenant_id', $tenantId)
                    ->where('created_at', '<', $cutoff)
                    ->count(),
                'detail' => ['table' => 'core.operation_log'],
            ],
            'attachment' => [
                'due_count' => (int) DB::table('core.attachment')
                    ->where('tenant_id', $tenantId)
                    ->where('created_at', '<', $cutoff)
                    ->count(),
                'detail' => ['table' => 'core.attachment'],
            ],
            'business' => $this->countBusinessDue($tenant, $cutoff),
            'archive' => $this->countArchiveDue($tenantId, $cutoff),
            'llm_log' => [
                'due_count' => (int) DB::table('core.agent_run')
                    ->where('tenant_id', $tenantId)
                    ->where('created_at', '<', $cutoff)
                    ->count(),
                'detail' => ['table' => 'core.agent_run'],
            ],
            default => ['due_count' => 0, 'detail' => []],
        };
    }

    /**
     * @return array{due_count: int, detail: array<string, mixed>}
     */
    private function countBusinessDue(SysTenant $tenant, CarbonInterface $cutoff): array
    {
        if ($tenant->status !== 'active') {
            return ['due_count' => 0, 'detail' => ['skipped' => 'tenant_not_active']];
        }

        try {
            $keys = $this->schemas->entityKeys((int) $tenant->id);
        } catch (RecordException $exception) {
            return ['due_count' => 0, 'detail' => ['skipped' => $exception->errorCode]];
        }

        $entities = [];
        $errors = [];
        $total = 0;

        foreach ($keys as $key) {
            try {
                $schema = $this->schemas->load((int) $tenant->id, $key);
            } catch (RecordException $exception) {
                $errors[$key] = $exception->errorCode;

                continue;
            }

            if (! $schema->hasColumn('created_at')) {
                continue;
            }

            $count = (int) DB::table($schema->qualifiedTable())
                ->where('tenant_id', (int) $tenant->id)
                ->where('created_at', '<', $cutoff)
                ->count();
            $entities[$key] = $count;
            $total += $count;
        }

        $detail = ['entities' => $entities];

        if ($errors !== []) {
            $detail['errors'] = $errors;
        }

        return ['due_count' => $total, 'detail' => $detail];
    }

    /**
     * @return array{due_count: int, detail: array<string, mixed>}
     */
    private function countArchiveDue(int $tenantId, CarbonInterface $cutoff): array
    {
        $archivedBindings = (int) DB::table('core.tenant_pack_binding')
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'archived')
            ->whereNotNull('archived_at')
            ->where('archived_at', '<', $cutoff)
            ->count();
        $now = now();
        $snapshots = (int) DB::table('core.pack_snapshot')
            ->where('tenant_id', $tenantId)
            ->where(function (Builder $query) use ($cutoff, $now): void {
                $query->where('created_at', '<', $cutoff)
                    ->orWhere(function (Builder $inner) use ($now): void {
                        $inner->whereNotNull('expires_at')->where('expires_at', '<=', $now);
                    });
            })
            ->count();

        return [
            'due_count' => $archivedBindings + $snapshots,
            'detail' => ['archived_bindings' => $archivedBindings, 'expired_snapshots' => $snapshots],
        ];
    }

    private function configuredDays(int $tenantId, string $configKey, ?string $packId): ?int
    {
        $value = $this->config->get($tenantId, $configKey, $packId, null);

        // shortcut: 0 or unset disables a category; add explicit enable flags if zero-day purge is ever needed.
        if (is_int($value) && $value > 0) {
            return $value;
        }

        return null;
    }

    private function activePackId(SysTenant $tenant): ?string
    {
        if (is_string($tenant->current_pack_id) && $tenant->current_pack_id !== '') {
            return $tenant->current_pack_id;
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        return $binding instanceof TenantPackBinding ? (string) $binding->pack_id : null;
    }
}
