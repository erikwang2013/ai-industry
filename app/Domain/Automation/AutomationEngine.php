<?php

namespace App\Domain\Automation;

use App\Domain\Approval\ApprovalException;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\OperationLogger;
use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Flow\DomainEvent;
use App\Domain\Flow\GuardEvaluator;
use App\Domain\Record\RecordException;
use App\Http\Middleware\RequestId;
use App\Models\JobRunState;
use App\Models\SysRole;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automation runtime: event matching, guard conditions, transactional action
 * execution, B18 idempotency/retry state, B12 audit and failure alerts.
 *
 * Rule execution runs all actions in one DB transaction (nested savepoint when
 * triggered inside a business write). On failure the savepoint rolls back
 * business writes and a separate transaction persists the failed job_run_state
 * row plus an automation.failed/denied audit row; the triggering business
 * transaction is not aborted by an automation failure.
 *
 * @phpstan-import-type AutomationRule from AutomationDefinitionLoader
 */
final class AutomationEngine
{
    private const MAX_DEPTH = 5;

    private const FAILURE_ALERT_THRESHOLD = 3;

    private const LOCK_TTL_MINUTES = 5;

    private int $depth = 0;

    /** @var array<string, bool> rule codes currently executing on this engine's call stack */
    private array $activeRules = [];

    public function __construct(
        private readonly AutomationDefinitionLoader $definitions,
        private readonly AutomationThresholdResolver $thresholds,
        private readonly AutomationActionExecutor $actions,
        private readonly ScanRegistry $scans,
        private readonly GuardEvaluator $guards,
        private readonly OperationLogger $logger,
        private readonly AuditContext $auditContext,
        private readonly NotificationSender $notifications,
    ) {}

    /**
     * Handle one domain event for rules matching its name and active tenant.
     *
     * @return list<array<string, mixed>>
     */
    public function handleEvent(DomainEvent $event): array
    {
        $tenantId = $event->context['tenant_id'] ?? 0;
        $tenantId = is_int($tenantId) || (is_string($tenantId) && ctype_digit($tenantId)) ? (int) $tenantId : 0;

        if ($tenantId <= 0 || $this->depth >= self::MAX_DEPTH) {
            return [];
        }

        if (! app(FeatureFlagService::class)->enabled('automation', $tenantId)) {
            return [];
        }

        $this->depth++;

        try {
            $now = CarbonImmutable::now();
            $requestId = $this->resolveRequestId($event->context);
            $rules = $this->definitions->loadForTenant($tenantId);
            $results = [];

            foreach ($rules as $rule) {
                if ($rule['trigger']['type'] !== 'event') {
                    continue;
                }

                $pattern = $rule['trigger']['event'];

                if (! is_string($pattern) || ! $this->matchesEvent($pattern, $event)) {
                    continue;
                }

                if (isset($this->activeRules[$rule['code']])) {
                    $results[] = ['rule_code' => $rule['code'], 'status' => 'skipped', 'reason' => 'rule_recursion'];

                    continue;
                }

                $thresholds = $this->thresholds->resolve($tenantId, $rule['thresholds'], $rule['pack_id']);
                $context = $this->buildContext($rule, $event->record, $event->before, $event->after, $event, [], $thresholds, $now);
                $context['trigger_entity'] = $event->entity;

                if (! $this->conditionsMatch($rule, $context)) {
                    $results[] = ['rule_code' => $rule['code'], 'status' => 'skipped', 'reason' => 'condition_failed'];

                    continue;
                }

                $token = $this->stateToken($rule, $context, $event, $now);
                $this->activeRules[$rule['code']] = true;

                try {
                    $results[] = $this->executeRule(
                        $tenantId,
                        $rule,
                        'event:'.$event->name(),
                        $event->entity,
                        $this->recordIdFrom($event->record),
                        $token,
                        $requestId,
                        $context,
                    );
                } finally {
                    unset($this->activeRules[$rule['code']]);
                }
            }

            return $results;
        } finally {
            $this->depth--;
        }
    }

    /**
     * Run one schedule rule: resolve its scan, evaluate conditions per
     * candidate and execute each matching record once per day (or declared
     * idempotency template).
     *
     * @param  AutomationRule  $rule
     * @return array<string, mixed>
     */
    public function runScheduledRule(int $tenantId, array $rule, ?CarbonImmutable $now = null): array
    {
        $now = $now ?? CarbonImmutable::now();
        $ruleCode = $rule['code'];

        if (! app(FeatureFlagService::class)->enabled('automation', $tenantId)) {
            return [
                'rule_code' => $ruleCode,
                'status' => 'skipped',
                'reason' => 'feature_disabled',
                'scanned' => 0,
                'executed' => 0,
                'skipped' => 0,
                'failed' => 0,
                'results' => [],
            ];
        }
        $scan = $rule['trigger']['scan'];

        if ($scan === null || $scan === '') {
            return [
                'rule_code' => $ruleCode,
                'status' => 'skipped',
                'reason' => 'no_scan',
                'scanned' => 0,
                'executed' => 0,
                'skipped' => 0,
                'failed' => 0,
                'results' => [],
            ];
        }

        $requestId = $this->resolveRequestId([]);

        try {
            $thresholds = $this->thresholds->resolve($tenantId, $rule['thresholds'], $rule['pack_id']);
            $config = $this->scans->resolve($scan);

            if ($config['threshold_key'] !== null) {
                $thresholdKey = $config['threshold_key'];
                $suffix = str_starts_with($thresholdKey, 'threshold.') ? substr($thresholdKey, strlen('threshold.')) : $thresholdKey;

                if (isset($thresholds[$suffix]) && ! array_key_exists('remind_days', $thresholds)) {
                    $thresholds['remind_days'] = $thresholds[$suffix];
                }
            }

            $candidates = $this->scans->candidates($tenantId, $config, $thresholds, $now);
        } catch (Throwable $exception) {
            $entity = is_array($scan) && is_string($scan['entity'] ?? null) ? $scan['entity'] : 'automation';
            $key = $this->dedupeKey($ruleCode, $entity, 0, $now->toDateString());
            $failure = $this->handleFailure($tenantId, $rule, 'schedule', $entity, 0, $key, $requestId, $exception);

            return [
                'rule_code' => $ruleCode,
                'status' => 'failed',
                'reason' => $failure['reason'] ?? 'scan_failed',
                'error_code' => $failure['error_code'] ?? null,
                'scanned' => 0,
                'executed' => 0,
                'skipped' => 0,
                'failed' => 1,
                'results' => [],
            ];
        }

        $results = [];
        $counts = ['executed' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($candidates as $candidate) {
            $context = $this->buildContext($rule, $candidate['record'], [], [], null, $candidate['vars'], $thresholds, $now);
            $context['trigger_entity'] = $candidate['entity'];

            if (! $this->conditionsMatch($rule, $context)) {
                $counts['skipped']++;
                $results[] = [
                    'rule_code' => $ruleCode,
                    'status' => 'skipped',
                    'reason' => 'condition_failed',
                    'entity' => $candidate['entity'],
                    'record_id' => $candidate['id'],
                ];

                continue;
            }

            $token = $this->stateToken($rule, $context, null, $now);
            $result = $this->executeRule(
                $tenantId,
                $rule,
                'schedule:'.$config['name'],
                $candidate['entity'],
                $candidate['id'],
                $token,
                $requestId,
                $context,
            );
            $results[] = $result;

            if ($result['status'] === 'executed') {
                $counts['executed']++;
            } elseif ($result['status'] === 'failed') {
                $counts['failed']++;
            } else {
                $counts['skipped']++;
            }
        }

        $status = $counts['failed'] > 0 ? 'failed' : ($counts['executed'] > 0 ? 'executed' : 'skipped');

        return [
            'rule_code' => $ruleCode,
            'status' => $status,
            'scanned' => count($candidates),
            'executed' => $counts['executed'],
            'skipped' => $counts['skipped'],
            'failed' => $counts['failed'],
            'results' => $results,
        ];
    }

    /**
     * @param  AutomationRule  $rule
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function executeRule(
        int $tenantId,
        array $rule,
        string $trigger,
        string $triggerEntity,
        int $recordId,
        string $stateToken,
        string $requestId,
        array $context,
    ): array {
        $key = $this->dedupeKey($rule['code'], $triggerEntity, $recordId, $stateToken);
        $previousRequestId = $this->auditContext->requestId();
        $previousTerminal = $this->auditContext->terminal();
        $this->auditContext->setRequestId($requestId)->setTerminal('service');

        try {
            try {
                $outcome = DB::transaction(function () use ($tenantId, $rule, $trigger, $triggerEntity, $recordId, $key, $requestId, $context): array {
                    $row = JobRunState::query()
                        ->where('tenant_id', $tenantId)
                        ->where('idempotency_key', $key)
                        ->lockForUpdate()
                        ->first();
                    $skip = $this->activeRunReason($row);

                    if ($skip !== null) {
                        return ['skipped' => $skip];
                    }

                    $nowTs = CarbonImmutable::now();
                    $payloadSummary = [
                        'rule_code' => $rule['code'],
                        'trigger' => $trigger,
                        'entity' => $triggerEntity,
                        'record_id' => $recordId,
                        'idempotency_key' => $key,
                    ];

                    if (! $row instanceof JobRunState) {
                        $row = new JobRunState;
                        $row->fill([
                            'tenant_id' => $tenantId,
                            'job_key' => $this->jobKey($rule['code']),
                            'run_id' => (string) Str::uuid(),
                            'idempotency_key' => $key,
                            'status' => 'running',
                            'retries' => 0,
                            'lock_owner' => $this->lockOwner(),
                            'lock_expires_at' => $nowTs->addMinutes(self::LOCK_TTL_MINUTES),
                            'last_run_at' => $nowTs,
                            'payload_summary' => $payloadSummary,
                        ]);
                    } else {
                        $row->forceFill([
                            'run_id' => (string) Str::uuid(),
                            'status' => 'running',
                            'lock_owner' => $this->lockOwner(),
                            'lock_expires_at' => $nowTs->addMinutes(self::LOCK_TTL_MINUTES),
                            'last_run_at' => $nowTs,
                            'error' => null,
                            'payload_summary' => $payloadSummary,
                        ]);
                    }

                    $row->save();

                    $actionResults = [];

                    foreach ($rule['actions'] as $action) {
                        $actionResults[] = $this->actions->execute($tenantId, $rule, $action, $context, $trigger, $requestId);
                    }

                    $summary = $payloadSummary;
                    $summary['actions'] = $actionResults;

                    $row->forceFill([
                        'status' => 'succeeded',
                        'response_json' => $summary,
                        'lock_owner' => null,
                        'lock_expires_at' => null,
                        'retries' => 0,
                        'alert_flag' => false,
                        'error' => null,
                        'last_run_at' => $nowTs,
                    ])->save();

                    $this->audit($tenantId, $rule, 'automation.execute', $triggerEntity, $recordId, $summary, 'success', null, $requestId);

                    return ['actions' => $actionResults];
                });
            } catch (Throwable $exception) {
                if ($exception instanceof QueryException) {
                    $skip = $this->activeRunReason(
                        JobRunState::query()->where('tenant_id', $tenantId)->where('idempotency_key', $key)->first(),
                    );

                    if ($skip !== null) {
                        return ['rule_code' => $rule['code'], 'status' => 'skipped', 'reason' => $skip, 'idempotency_key' => $key];
                    }
                }

                return $this->handleFailure($tenantId, $rule, $trigger, $triggerEntity, $recordId, $key, $requestId, $exception);
            }

            if (is_string($outcome['skipped'] ?? null)) {
                return ['rule_code' => $rule['code'], 'status' => 'skipped', 'reason' => $outcome['skipped'], 'idempotency_key' => $key];
            }

            return [
                'rule_code' => $rule['code'],
                'status' => 'executed',
                'actions' => $outcome['actions'],
                'idempotency_key' => $key,
            ];
        } finally {
            $this->auditContext->setRequestId($previousRequestId)->setTerminal($previousTerminal);
        }
    }

    /**
     * @param  AutomationRule  $rule
     * @return array<string, mixed>
     */
    private function handleFailure(
        int $tenantId,
        array $rule,
        string $trigger,
        string $triggerEntity,
        int $recordId,
        string $key,
        string $requestId,
        Throwable $exception,
    ): array {
        $denied = $exception instanceof AutomationException && $exception->denied;
        $errorCode = match (true) {
            $exception instanceof AutomationException => $exception->errorCode,
            $exception instanceof RecordException => $exception->errorCode,
            $exception instanceof ApprovalException => $exception->errorCode,
            default => 'AUTOMATION_ACTION_ERROR',
        };
        $message = trim($exception->getMessage()) !== '' ? trim($exception->getMessage()) : $exception::class;
        $retries = 1;
        $priorAlert = false;
        $payloadSummary = [
            'rule_code' => $rule['code'],
            'trigger' => $trigger,
            'entity' => $triggerEntity,
            'record_id' => $recordId,
            'idempotency_key' => $key,
        ];

        try {
            DB::transaction(function () use (&$retries, &$priorAlert, $tenantId, $rule, $triggerEntity, $recordId, $key, $requestId, $errorCode, $message, $denied, $payloadSummary): void {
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
                        'job_key' => $this->jobKey($rule['code']),
                        'run_id' => (string) Str::uuid(),
                        'idempotency_key' => $key,
                        'status' => 'failed',
                        'retries' => $retries,
                        'alert_flag' => $alert,
                        'error' => $errorText,
                        'last_run_at' => $nowTs,
                        'payload_summary' => $payloadSummary,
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
                        'payload_summary' => $payloadSummary,
                    ]);
                }

                $row->save();

                $summary = $payloadSummary;
                $summary['error_code'] = $errorCode;
                $summary['error'] = $message;
                $summary['retries'] = $retries;

                $this->audit(
                    $tenantId,
                    $rule,
                    $denied ? 'automation.denied' : 'automation.failed',
                    $triggerEntity,
                    $recordId,
                    $summary,
                    $denied ? 'denied' : 'error',
                    mb_substr($errorCode.': '.$message, 0, 255),
                    $requestId,
                );
            });
        } catch (Throwable $persistError) {
            Log::error('automation.failure_persist_failed', [
                'rule_code' => $rule['code'],
                'error' => $persistError->getMessage(),
            ]);
        }

        if ($retries >= self::FAILURE_ALERT_THRESHOLD && ! $priorAlert) {
            try {
                $this->notifications->notify(
                    $tenantId,
                    'automation.failure',
                    $this->failureAlertRecipients($tenantId),
                    [
                        'rule' => ['code' => $rule['code'], 'name' => $rule['name']],
                        'entity' => $triggerEntity,
                        'record_id' => $recordId,
                        'error_code' => $errorCode,
                        'error' => $message,
                        'retries' => $retries,
                    ],
                    [
                        'rule_code' => $rule['code'],
                        'trigger' => $trigger,
                        'request_id' => $requestId,
                        'alert' => 'consecutive_failures',
                    ],
                );
            } catch (Throwable $alertError) {
                Log::warning('automation.failure_alert_failed', [
                    'rule_code' => $rule['code'],
                    'error' => $alertError->getMessage(),
                ]);
            }
        }

        return [
            'rule_code' => $rule['code'],
            'status' => 'failed',
            'reason' => $message,
            'error_code' => $errorCode,
            'denied' => $denied,
            'retries' => $retries,
            'idempotency_key' => $key,
        ];
    }

    /**
     * @param  AutomationRule  $rule
     * @param  array<string, mixed>  $data
     */
    private function audit(
        int $tenantId,
        array $rule,
        string $action,
        string $entity,
        int $recordId,
        array $data,
        string $result,
        ?string $reason,
        string $requestId,
    ): void {
        $this->logger->log(
            action: $action,
            objectType: $entity !== '' ? $entity : 'automation',
            objectId: $recordId > 0 ? (string) $recordId : null,
            before: null,
            after: $data,
            result: $result,
            reason: $reason,
            overrides: [
                'tenant_id' => $tenantId,
                'actor_type' => 'automation',
                'actor_id' => null,
                'terminal' => 'service',
                'pack_id' => $rule['pack_id'],
                'pack_version' => $rule['pack_version'],
                'request_id' => $requestId,
            ],
        );
    }

    /**
     * @param  AutomationRule  $rule
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $scanVars
     * @param  array<string, mixed>  $thresholds
     * @return array<string, mixed>
     */
    private function buildContext(
        array $rule,
        array $record,
        array $before,
        array $after,
        ?DomainEvent $event,
        array $scanVars,
        array $thresholds,
        CarbonImmutable $now,
    ): array {
        $context = [
            'record' => $record,
            'before' => $before,
            'after' => $after,
            'now' => $now->toDateString(),
            'now_datetime' => $now->toDateTimeString(),
            'threshold' => $thresholds,
            'event' => $event?->name(),
            'rule' => ['code' => $rule['code'], 'name' => $rule['name']],
        ];

        foreach ($scanVars as $key => $value) {
            $context[$key] = $value;
        }

        return $context;
    }

    /**
     * Recipients for the consecutive-failure alert: the tenant's enabled
     * system_admin roles (role codes differ per pack), falling back to the
     * legacy R12 code when no system_admin role is configured.
     *
     * @return list<array{type: string, role_code: string}>
     */
    private function failureAlertRecipients(int $tenantId): array
    {
        $codes = SysRole::query()
            ->where('tenant_id', $tenantId)
            ->where('enabled', true)
            ->where('archetype', 'system_admin')
            ->orderBy('id')
            ->pluck('role_code')
            ->filter(static fn (mixed $code): bool => is_string($code) && $code !== '')
            ->values()
            ->all();

        if ($codes === []) {
            return [['type' => 'role', 'role_code' => 'R12']];
        }

        return array_map(
            static fn (string $code): array => ['type' => 'role', 'role_code' => $code],
            array_values(array_unique($codes)),
        );
    }

    /**
     * @param  AutomationRule  $rule
     * @param  array<string, mixed>  $context
     */
    private function conditionsMatch(array $rule, array $context): bool
    {
        foreach ($rule['conditions'] as $condition) {
            if (! $this->guards->evaluate($condition, $context)) {
                return false;
            }
        }

        return true;
    }

    private function matchesEvent(string $pattern, DomainEvent $event): bool
    {
        $name = $event->name();

        if ($pattern === '*' || $pattern === $name) {
            return true;
        }

        if (str_ends_with($pattern, '.*') && substr($pattern, 0, -2) === $event->entity) {
            return true;
        }

        // State machine transitions update the record just like a plain
        // update: rules subscribed to <entity>.updated must also fire.
        if ($pattern === $event->entity.'.updated' && $event->action === 'transition') {
            return true;
        }

        // Compatibility alias: pack rules declare <entity>.status_changed while
        // StateMachine/RecordService emit transition/updated/action events.
        if ($pattern === $event->entity.'.status_changed' && in_array($event->action, ['transition', 'updated', 'action'], true)) {
            $beforeStatus = $event->before['status'] ?? null;
            $afterStatus = $event->after['status'] ?? ($event->record['status'] ?? null);

            if ($beforeStatus !== null && $afterStatus !== null) {
                return $beforeStatus !== $afterStatus;
            }

            $from = $event->context['from'] ?? null;
            $to = $event->context['to'] ?? null;

            return is_string($from) && is_string($to) && $from !== $to;
        }

        return false;
    }

    /**
     * @param  AutomationRule  $rule
     * @param  array<string, mixed>  $context
     */
    private function stateToken(array $rule, array $context, ?DomainEvent $event, CarbonImmutable $now): string
    {
        $configured = $rule['idempotency'];

        if (is_string($configured) && trim($configured) !== '') {
            $rendered = AutomationTemplate::render($configured, $context);

            if (is_scalar($rendered) && (string) $rendered !== '') {
                return (string) $rendered;
            }

            $encoded = json_encode($rendered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? $encoded : $configured;
        }

        if ($event !== null) {
            foreach ([$event->record['version'] ?? null, $event->before['version'] ?? null] as $version) {
                if (is_int($version) || (is_string($version) && ctype_digit($version))) {
                    return 'v'.(int) $version;
                }
            }

            return $event->action !== '' ? $event->action : $now->toDateString();
        }

        return $now->toDateString();
    }

    private function dedupeKey(string $ruleCode, string $entity, int $recordId, string $stateToken): string
    {
        $key = "{$ruleCode}:{$entity}:{$recordId}:{$stateToken}";

        if (strlen($key) > 160) {
            $key = substr($key, 0, 91).':'.hash('sha256', $key);
        }

        return $key;
    }

    private function jobKey(string $ruleCode): string
    {
        return mb_substr('automation:'.$ruleCode, 0, 128);
    }

    private function activeRunReason(?JobRunState $row): ?string
    {
        if (! $row instanceof JobRunState) {
            return null;
        }

        if ($row->status === 'succeeded') {
            return 'duplicate';
        }

        if ($row->status === 'running' && $row->lock_expires_at !== null && $row->lock_expires_at->isFuture()) {
            return 'in_progress';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $eventContext
     */
    private function resolveRequestId(array $eventContext): string
    {
        $candidate = $eventContext['request_id'] ?? null;

        if (is_string($candidate) && RequestId::isValid($candidate)) {
            return $candidate;
        }

        $current = $this->auditContext->requestId();

        if (is_string($current) && RequestId::isValid($current)) {
            return $current;
        }

        return (string) Str::uuid();
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function recordIdFrom(array $record): int
    {
        foreach (['id', 'business_id'] as $key) {
            if (isset($record[$key]) && is_numeric($record[$key])) {
                return (int) $record[$key];
            }
        }

        return 0;
    }

    private function lockOwner(): string
    {
        return 'auto:'.(getmypid() ?: 0).':'.substr((string) Str::uuid(), 0, 8);
    }
}
