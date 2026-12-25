<?php

namespace App\Domain\Audit;

use App\Http\Middleware\RequestId;
use App\Models\OperationLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes append-only B12 rows using the caller's current DB connection and
 * transaction (no nested transaction; failures propagate so callers roll back).
 *
 * Sensitive actions use descriptive action markers such as read_sensitive,
 * download, export and print; there is no separate flag column in B12.
 *
 * @phpstan-type AuditOverrides array{
 *     tenant_id?: int,
 *     actor_type?: string,
 *     actor_id?: int|null,
 *     terminal?: string,
 *     pack_id?: string|null,
 *     pack_version?: string|null,
 *     ip?: string|null,
 *     request_id?: string|null
 * }
 */
class OperationLogger
{
    public function __construct(
        private readonly AuditContext $context,
        private readonly Redactor $redactor,
    ) {}

    /**
     * @param  array<mixed>|null  $before
     * @param  array<mixed>|null  $after
     * @param  AuditOverrides  $overrides
     */
    public function log(
        string $action,
        string $objectType,
        ?string $objectId = null,
        ?array $before = null,
        ?array $after = null,
        string $result = 'success',
        ?string $reason = null,
        ?int $relatedApprovalId = null,
        ?string $businessNo = null,
        array $overrides = [],
    ): OperationLog {
        $actorType = array_key_exists('actor_type', $overrides)
            ? $overrides['actor_type']
            : $this->context->actorType();
        $actorId = array_key_exists('actor_id', $overrides)
            ? $overrides['actor_id']
            : $this->context->actorId();

        if (! array_key_exists('actor_type', $overrides)
            && ! array_key_exists('actor_id', $overrides)
            && $actorType === AuditContext::DEFAULT_ACTOR_TYPE
            && $actorId === null) {
            $authId = $this->authId();

            if ($authId !== null) {
                $actorType = 'human';
                $actorId = $authId;
            }
        }

        $ip = array_key_exists('ip', $overrides) ? $overrides['ip'] : $this->context->ip();
        if ($ip === null && ! array_key_exists('ip', $overrides)) {
            $request = $this->currentRequest();

            if ($request !== null && $request->attributes->has(RequestId::ATTRIBUTE)) {
                $ip = $request->ip();
            }
        }

        return OperationLog::create([
            'tenant_id' => array_key_exists('tenant_id', $overrides)
                ? $overrides['tenant_id']
                : $this->context->tenantId(),
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'terminal' => array_key_exists('terminal', $overrides)
                ? $overrides['terminal']
                : $this->context->terminal(),
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'before_json' => $before === null ? null : $this->redactor->redact($before),
            'after_json' => $after === null ? null : $this->redactor->redact($after),
            'request_id' => $this->resolveRequestId(
                array_key_exists('request_id', $overrides) ? $overrides['request_id'] : null,
            ),
            'pack_id' => array_key_exists('pack_id', $overrides)
                ? $overrides['pack_id']
                : $this->context->packId(),
            'pack_version' => array_key_exists('pack_version', $overrides)
                ? $overrides['pack_version']
                : $this->context->packVersion(),
            'related_approval_id' => $relatedApprovalId,
            'business_no' => $businessNo,
            'result' => $result,
            'reason' => $reason,
            'ip' => $ip,
        ]);
    }

    /**
     * @param  array<mixed>|null  $before
     * @param  array<mixed>|null  $after
     * @param  AuditOverrides  $overrides
     */
    public function denied(
        string $action,
        string $objectType,
        string $reason,
        ?string $objectId = null,
        ?array $before = null,
        ?array $after = null,
        ?int $relatedApprovalId = null,
        ?string $businessNo = null,
        array $overrides = [],
    ): OperationLog {
        return $this->log(
            action: $action,
            objectType: $objectType,
            objectId: $objectId,
            before: $before,
            after: $after,
            result: 'denied',
            reason: $reason,
            relatedApprovalId: $relatedApprovalId,
            businessNo: $businessNo,
            overrides: $overrides,
        );
    }

    /**
     * @param  array<mixed>|null  $before
     * @param  array<mixed>|null  $after
     * @param  AuditOverrides  $overrides
     */
    public function error(
        string $action,
        string $objectType,
        ?string $reason = null,
        ?string $objectId = null,
        ?array $before = null,
        ?array $after = null,
        ?int $relatedApprovalId = null,
        ?string $businessNo = null,
        array $overrides = [],
    ): OperationLog {
        return $this->log(
            action: $action,
            objectType: $objectType,
            objectId: $objectId,
            before: $before,
            after: $after,
            result: 'error',
            reason: $reason,
            relatedApprovalId: $relatedApprovalId,
            businessNo: $businessNo,
            overrides: $overrides,
        );
    }

    private function resolveRequestId(?string $override): string
    {
        if ($override !== null && RequestId::isValid($override)) {
            return $override;
        }

        $contextId = $this->context->requestId();
        if ($contextId !== null && RequestId::isValid($contextId)) {
            return $contextId;
        }

        $request = $this->currentRequest();
        if ($request !== null) {
            $attribute = $request->attributes->get(RequestId::ATTRIBUTE);
            if (is_string($attribute) && RequestId::isValid($attribute)) {
                return $attribute;
            }

            $header = $request->headers->get(RequestId::HEADER);
            if (is_string($header) && RequestId::isValid($header)) {
                return $header;
            }
        }

        $shared = Context::get(RequestId::ATTRIBUTE);
        if (is_string($shared) && RequestId::isValid($shared)) {
            return $shared;
        }

        return (string) Str::uuid();
    }

    private function authId(): ?int
    {
        try {
            $id = Auth::id();
        } catch (Throwable) {
            return null;
        }

        return is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : null);
    }

    private function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        return app('request');
    }
}
