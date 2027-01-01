<?php

namespace App\Domain\Ops;

use App\Domain\Config\ConfigService;
use App\Models\AgentRun;
use App\Models\Attachment;
use App\Models\NotificationOutbox;
use App\Models\OperationLog;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;

/**
 * Read-only tenant usage metering: user/role counts, attachment volume, audit
 * rows, outbox and Agent runs. Soft quotas come from config/tenancy.php and
 * may be overridden per tenant via B14 quota.<metric>; usage never blocks
 * traffic and is surfaced to admins, ops and the tenant:usage CLI.
 */
final class TenantUsageService
{
    /**
     * @var array<string, array{label: string, unit: string}>
     */
    public const METRICS = [
        'users' => ['label' => 'Users', 'unit' => 'users'],
        'roles' => ['label' => 'Roles', 'unit' => 'items'],
        'attachments' => ['label' => 'Attachments', 'unit' => 'items'],
        'attachments_mb' => ['label' => 'Attachment Size', 'unit' => 'MB'],
        'operation_logs' => ['label' => 'Audit Logs', 'unit' => 'records'],
        'notification_outbox' => ['label' => 'Notification Outbox', 'unit' => 'records'],
        'agent_runs' => ['label' => 'Agent Runs', 'unit' => 'runs'],
    ];

    public function __construct(
        private readonly ConfigService $config,
    ) {}

    /**
     * @return array{
     *     tenant_id: int,
     *     tenant_code: string,
     *     tenant_name: string,
     *     status: string,
     *     warn_percent: float,
     *     used: array<string, int|float>,
     *     limits: array<string, int>,
     *     items: list<array<string, mixed>>
     * }
     */
    public function usage(int $tenantId): array
    {
        $tenant = SysTenant::query()->find($tenantId);
        $attachmentBytes = (int) Attachment::query()->where('tenant_id', $tenantId)->sum('size_bytes');
        $used = [
            'users' => (int) SysUser::query()->where('tenant_id', $tenantId)->count(),
            'roles' => (int) SysRole::query()->where('tenant_id', $tenantId)->count(),
            'attachments' => (int) Attachment::query()->where('tenant_id', $tenantId)->count(),
            'attachments_mb' => round($attachmentBytes / 1048576, 2),
            'operation_logs' => (int) OperationLog::query()->where('tenant_id', $tenantId)->count(),
            'notification_outbox' => (int) NotificationOutbox::query()->where('tenant_id', $tenantId)->count(),
            'agent_runs' => (int) AgentRun::query()->where('tenant_id', $tenantId)->count(),
        ];
        $warnPercent = max(1.0, min(100.0, (float) config('tenancy.quota_warn_percent', 80.0)));
        $defaults = config('tenancy.quotas', []);
        $defaults = is_array($defaults) ? $defaults : [];
        $limits = [];
        $items = [];
        $status = OpsHealthService::STATUS_OK;

        foreach (self::METRICS as $key => $meta) {
            $default = max(0, (int) ($defaults[$key] ?? 0));
            $configured = $this->config->get($tenantId, 'quota.'.$key, null, $default);
            $limit = is_numeric($configured) ? max(0, (int) $configured) : $default;
            $limits[$key] = $limit;
            $current = $used[$key];
            $percent = $limit > 0 ? round(((float) $current / (float) $limit) * 100, 1) : null;
            $itemStatus = OpsHealthService::STATUS_OK;

            if ($limit > 0 && (float) $current >= (float) $limit) {
                $itemStatus = OpsHealthService::STATUS_CRITICAL;
                $status = OpsHealthService::STATUS_CRITICAL;
            } elseif ($limit > 0 && $percent >= $warnPercent) {
                $itemStatus = OpsHealthService::STATUS_WARN;

                if ($status === OpsHealthService::STATUS_OK) {
                    $status = OpsHealthService::STATUS_WARN;
                }
            }

            $items[] = [
                'key' => $key,
                'label' => __($meta['label']),
                'unit' => __($meta['unit']),
                'used' => $current,
                'limit' => $limit,
                'percent' => $percent,
                'status' => $itemStatus,
            ];
        }

        return [
            'tenant_id' => $tenantId,
            'tenant_code' => $tenant instanceof SysTenant ? (string) $tenant->tenant_code : '',
            'tenant_name' => $tenant instanceof SysTenant ? (string) $tenant->name : '',
            'status' => $status,
            'warn_percent' => $warnPercent,
            'used' => $used,
            'limits' => $limits,
            'items' => $items,
        ];
    }
}
