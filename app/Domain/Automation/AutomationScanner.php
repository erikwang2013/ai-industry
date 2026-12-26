<?php

namespace App\Domain\Automation;

use App\Domain\Audit\OperationLogger;
use App\Domain\Automation\Contracts\NotificationSender;
use App\Models\JobRunState;
use App\Models\SysTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tenant-level schedule scanner: selects active tenants, loads their schedule
 * rules, guards each rule with a tenant+rule lock row in core.job_run_state
 * and delegates candidate scanning/execution to AutomationEngine.
 */
final class AutomationScanner
{
    private const LOCK_TTL_MINUTES = 10;

    private const FAILURE_ALERT_THRESHOLD = 3;

    public function __construct(
        private readonly AutomationDefinitionLoader $definitions,
        private readonly AutomationEngine $engine,
        private readonly OperationLogger $logger,
        private readonly NotificationSender $notifications,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function scan(?int $tenantId = null, ?string $tenantCode = null, ?string $ruleCode = null, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $ruleCode = $ruleCode !== null ? trim($ruleCode) : null;
        $explicit = $tenantId !== null || ($tenantCode !== null && trim($tenantCode) !== '');
        $query = SysTenant::query()->where('status', 'active');

        if ($tenantId !== null) {
            $query->where('id', $tenantId);
        }

        if ($tenantCode !== null && trim($tenantCode) !== '') {
            $query->where('tenant_code', trim($tenantCode));
        }

        $tenants = $query->orderBy('id')->get();

        if ($explicit && $tenants->isEmpty()) {
            throw AutomationException::failed('TENANT_NOT_FOUND', 'No active tenant matches the given filter.');
        }

        $summary = ['tenants' => [], 'rules' => 0, 'scanned' => 0, 'executed' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($tenants as $tenant) {
            $rules = $this->definitions->loadForTenant($tenant->id);
            $ruleResults = [];

            foreach ($rules as $rule) {
                if ($rule['trigger']['type'] !== 'schedule') {
                    continue;
                }

                if ($ruleCode !== null && $ruleCode !== '' && $rule['code'] !== $ruleCode) {
                    continue;
                }

                $ruleResult = $this->runRule($tenant->id, $rule, $now);
                $ruleResults[] = $ruleResult;
                $summary['rules']++;
                $summary['scanned'] += (int) ($ruleResult['scanned'] ?? 0);
                $summary['executed'] += (int) ($ruleResult['executed'] ?? 0);
                $summary['skipped'] += (int) ($ruleResult['skipped'] ?? 0);
                $summary['failed'] += (int) ($ruleResult['failed'] ?? 0);
            }

            $summary['tenants'][] = [
                'tenant_id' => $tenant->id,
                'tenant_code' => $tenant->tenant_code,
                'rules' => $ruleResults,
            ];
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function runRule(int $tenantId, array $rule, CarbonImmutable $now): array
    {
        $requestId = (string) Str::uuid();

        if (! $this->acquireLock($tenantId, $rule)) {
            return [
                'rule_code' => $rule['code'],
                'status' => 'skipped',
                'reason' => 'tenant_rule_locked',
                'scanned' => 0,
                'executed' => 0,
                'skipped' => 0,
                'failed' => 0,
                'results' => [],
            ];
        }

        try {
            $result = $this->engine->runScheduledRule($tenantId, $rule, $now);
        } catch (Throwable $exception) {
            return $this->recordScanFailure($tenantId, $rule, $exception, $requestId);
        }

        $this->finishLock($tenantId, $rule['code'], $result, $now);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function acquireLock(int $tenantId, array $rule): bool
    {
        $key = $this->lockKey($rule['code']);

        try {
            return DB::transaction(function () use ($tenantId, $rule, $key): bool {
                $row = JobRunState::query()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();

                if ($row instanceof JobRunState
                    && $row->status === 'running'
                    && $row->lock_expires_at !== null
                    && $row->lock_expires_at->isFuture()) {
                    return false;
                }

                $nowTs = CarbonImmutable::now();
                $owner = $this->lockOwner();

                if (! $row instanceof JobRunState) {
                    $row = new JobRunState;
                    $row->fill([
                        'tenant_id' => $tenantId,
                        'job_key' => mb_substr('automation.scan:'.$rule['code'], 0, 128),
                        'run_id' => (string) Str::uuid(),
                        'idempotency_key' => $key,
                        'status' => 'running',
                        'retries' => 0,
                        'alert_flag' => false,
                        'lock_owner' => $owner,
                        'lock_expires_at' => $nowTs->addMinutes(self::LOCK_TTL_MINUTES),
                        'last_run_at' => $nowTs,
                    ]);
                } else {
                    $row->forceFill([
                        'run_id' => (string) Str::uuid(),
                        'status' => 'running',
                        'lock_owner' => $owner,
                        'lock_expires_at' => $nowTs->addMinutes(self::LOCK_TTL_MINUTES),
                        'error' => null,
                        'last_run_at' => $nowTs,
                    ]);
                }

                $row->save();

                return true;
            });
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function finishLock(int $tenantId, string $ruleCode, array $result, CarbonImmutable $now): void
    {
        $row = JobRunState::query()
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $this->lockKey($ruleCode))
            ->first();

        if (! $row instanceof JobRunState) {
            return;
        }

        $row->forceFill([
            'status' => 'succeeded',
            'lock_owner' => null,
            'lock_expires_at' => null,
            'retries' => 0,
            'alert_flag' => false,
            'error' => null,
            'last_run_at' => $now,
            'cursor' => [
                'scanned_at' => CarbonImmutable::now()->toIso8601String(),
                'scanned' => (int) ($result['scanned'] ?? 0),
                'executed' => (int) ($result['executed'] ?? 0),
                'skipped' => (int) ($result['skipped'] ?? 0),
                'failed' => (int) ($result['failed'] ?? 0),
            ],
            'response_json' => [
                'rule_code' => $ruleCode,
                'status' => $result['status'] ?? 'skipped',
                'scanned' => (int) ($result['scanned'] ?? 0),
                'executed' => (int) ($result['executed'] ?? 0),
                'skipped' => (int) ($result['skipped'] ?? 0),
                'failed' => (int) ($result['failed'] ?? 0),
            ],
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    private function recordScanFailure(int $tenantId, array $rule, Throwable $exception, string $requestId): array
    {
        $key = $this->lockKey($rule['code']);
        $message = trim($exception->getMessage()) !== '' ? trim($exception->getMessage()) : $exception::class;
        $errorCode = $exception instanceof AutomationException ? $exception->errorCode : 'AUTOMATION_SCAN_ERROR';
        $retries = 1;
        $priorAlert = false;

        try {
            DB::transaction(function () use (&$retries, &$priorAlert, $tenantId, $rule, $key, $errorCode, $message, $requestId): void {
                $nowTs = CarbonImmutable::now();
                $row = JobRunState::query()
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $key)
                    ->lockForUpdate()
                    ->first();
                $priorRetries = $row instanceof JobRunState ? (int) $row->retries : 0;
                $priorAlert = $row instanceof JobRunState && (bool) $row->alert_flag;
                $retries = $priorRetries + 1;
                $alert = $retries >= self::FAILURE_ALERT_THRESHOLD;
                $errorText = mb_substr($errorCode.': '.$message, 0, 2000);

                if (! $row instanceof JobRunState) {
                    $row = new JobRunState;
                    $row->fill([
                        'tenant_id' => $tenantId,
                        'job_key' => mb_substr('automation.scan:'.$rule['code'], 0, 128),
                        'run_id' => (string) Str::uuid(),
                        'idempotency_key' => $key,
                        'status' => 'failed',
                        'retries' => $retries,
                        'alert_flag' => $alert,
                        'error' => $errorText,
                        'last_run_at' => $nowTs,
                    ]);
                } else {
                    $row->forceFill([
                        'run_id' => (string) Str::uuid(),
                        'status' => 'failed',
                        'retries' => $retries,
                        'alert_flag' => $priorAlert || $alert,
                        'error' => $errorText,
                        'lock_owner' => null,
                        'lock_expires_at' => null,
                        'last_run_at' => $nowTs,
                    ]);
                }

                $row->save();

                $this->logger->log(
                    action: 'automation.failed',
                    objectType: 'automation',
                    objectId: $rule['code'],
                    before: null,
                    after: [
                        'rule_code' => $rule['code'],
                        'trigger' => 'schedule',
                        'error_code' => $errorCode,
                        'error' => $message,
                        'retries' => $retries,
                    ],
                    result: 'error',
                    reason: mb_substr($errorCode.': '.$message, 0, 255),
                    overrides: [
                        'tenant_id' => $tenantId,
                        'actor_type' => 'automation',
                        'actor_id' => null,
                        'terminal' => 'service',
                        'pack_id' => $rule['pack_id'] ?? null,
                        'pack_version' => $rule['pack_version'] ?? null,
                        'request_id' => $requestId,
                    ],
                );
            });
        } catch (Throwable) {
            // Failure persistence is best-effort; the scan result still reports the failure.
        }

        if ($retries >= self::FAILURE_ALERT_THRESHOLD && ! $priorAlert) {
            try {
                $this->notifications->notify(
                    $tenantId,
                    'automation.failure',
                    [['type' => 'role', 'role_code' => 'R12']],
                    [
                        'rule' => ['code' => $rule['code'], 'name' => $rule['name']],
                        'error_code' => $errorCode,
                        'error' => $message,
                        'retries' => $retries,
                    ],
                    [
                        'rule_code' => $rule['code'],
                        'trigger' => 'schedule',
                        'request_id' => $requestId,
                        'alert' => 'consecutive_failures',
                    ],
                );
            } catch (Throwable) {
                // Alert transport failure must not mask the scan failure.
            }
        }

        return [
            'rule_code' => $rule['code'],
            'status' => 'failed',
            'reason' => $message,
            'error_code' => $errorCode,
            'scanned' => 0,
            'executed' => 0,
            'skipped' => 0,
            'failed' => 1,
            'results' => [],
        ];
    }

    private function lockKey(string $ruleCode): string
    {
        return 'automation.lock:'.$ruleCode;
    }

    private function lockOwner(): string
    {
        return 'auto:'.(getmypid() ?: 0).':'.substr((string) Str::uuid(), 0, 8);
    }
}
