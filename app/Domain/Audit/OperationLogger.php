<?php

namespace App\Domain\Audit;

use App\Http\Middleware\RequestId;
use App\Models\OperationLog;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * Writes append-only B12 rows using the caller's current DB connection and
 * transaction (no nested transaction; failures propagate so callers roll back).
 *
 * Sensitive actions use descriptive action markers such as read_sensitive,
 * download, export and print; there is no separate flag column in B12.
 *
 * Identity resolution order: explicit call overrides > explicit AuditContext
 * values (caller or AuditIdentityMiddleware) > late request-time lookups:
 * actor from Auth::user() (human), tenant from request attribute / shared
 * Context tenant_id then Auth user's tenant_id, pack from request attribute
 * then shared Context pack_id/pack_version. This keeps authenticated and
 * TenantContext-managed requests accurate even when route middleware populates
 * identity after the global transport middleware.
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
        private readonly IdentityResolver $identity,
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
        $request = $this->identity->currentRequest();
        $user = $this->identity->user();
        [$actorType, $actorId] = $this->resolveActor($overrides, $user);
        $tenantId = $this->resolveTenantId($overrides, $request, $user);
        [$packId, $packVersion] = $this->resolvePack($overrides, $request);

        $ip = array_key_exists('ip', $overrides) ? $overrides['ip'] : $this->context->ip();
        if ($ip === null && ! array_key_exists('ip', $overrides)
            && $request !== null && $request->attributes->has(RequestId::ATTRIBUTE)) {
            $ip = $request->ip();
        }

        return OperationLog::create([
            'tenant_id' => $tenantId,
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
                $request,
            ),
            'pack_id' => $packId,
            'pack_version' => $packVersion,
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

    /**
     * @param  AuditOverrides  $overrides
     * @return array{0: string, 1: int|null}
     */
    private function resolveActor(array $overrides, ?Authenticatable $user): array
    {
        if ($this->context->hasExplicitActor()) {
            $actorType = $this->context->actorType();
            $actorId = $this->context->actorId();
        } elseif ($user !== null) {
            $actorType = 'human';
            $actorId = $this->identity->actorId($user);
        } elseif ($this->context->actorId() !== null
            || $this->context->actorType() !== AuditContext::DEFAULT_ACTOR_TYPE) {
            $actorType = $this->context->actorType();
            $actorId = $this->context->actorId();
        } else {
            $actorType = AuditContext::DEFAULT_ACTOR_TYPE;
            $actorId = null;
        }

        if (array_key_exists('actor_type', $overrides)) {
            $overrideType = $overrides['actor_type'];

            if ($overrideType !== $actorType) {
                $actorType = $overrideType;

                if (! array_key_exists('actor_id', $overrides)) {
                    // Never attach a human id from Auth/context to a different actor type.
                    $actorId = null;
                }
            }
        }

        if (array_key_exists('actor_id', $overrides)) {
            $actorId = $overrides['actor_id'];
        }

        return [$actorType, $actorId];
    }

    /**
     * @param  AuditOverrides  $overrides
     */
    private function resolveTenantId(array $overrides, ?Request $request, ?Authenticatable $user): int
    {
        if (array_key_exists('tenant_id', $overrides)) {
            return $overrides['tenant_id'];
        }

        if ($this->context->hasExplicitTenantId()) {
            return $this->context->tenantId();
        }

        $tenantId = $this->identity->requestTenantId($request);

        if ($tenantId !== null) {
            return $tenantId;
        }

        if ($user !== null) {
            $userTenantId = $this->identity->tenantId($user);

            if ($userTenantId !== null) {
                return $userTenantId;
            }
        }

        return $this->context->tenantId();
    }

    /**
     * @param  AuditOverrides  $overrides
     * @return array{0: ?string, 1: ?string}
     */
    private function resolvePack(array $overrides, ?Request $request): array
    {
        if ($this->context->hasExplicitPack()) {
            $packId = $this->context->packId();
            $packVersion = $this->context->packVersion();
        } else {
            $pack = $this->identity->requestPack($request);

            if ($pack['pack_id'] !== null) {
                $packId = $pack['pack_id'];
                $packVersion = $pack['pack_version'];
            } else {
                $packId = $this->context->packId();
                $packVersion = $this->context->packVersion();
            }
        }

        if (array_key_exists('pack_id', $overrides)) {
            $packId = $overrides['pack_id'];
        }

        if (array_key_exists('pack_version', $overrides)) {
            $packVersion = $overrides['pack_version'];
        }

        return [$packId, $packVersion];
    }

    private function resolveRequestId(?string $override, ?Request $request): string
    {
        if ($override !== null && RequestId::isValid($override)) {
            return $override;
        }

        $contextId = $this->context->requestId();
        if ($contextId !== null && RequestId::isValid($contextId)) {
            return $contextId;
        }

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
}
