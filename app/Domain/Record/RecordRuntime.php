<?php

namespace App\Domain\Record;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Flow\DomainEvent;
use App\Domain\Flow\DomainEventBus;
use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateDefinitionLoader;
use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Domain\Flow\StateMachine;
use App\Models\SysUser;

/**
 * Shared audit, domain event and state-machine helpers for RecordService writes.
 *
 * @phpstan-import-type StateDefinition from StateMachine
 */
final class RecordRuntime
{
    public function __construct(
        private readonly StateDefinitionLoader $stateDefinitions,
        private readonly StateMachine $stateMachine,
        private readonly OperationLogger $logger,
        private readonly DomainEventBus $events,
    ) {}

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>  $after
     */
    public function audit(
        WriteContext $ctx,
        EntitySchema $schema,
        string $action,
        int $id,
        ?array $before,
        array $after,
        ?string $reason = null,
    ): void {
        if ($ctx->sourceRef !== null && ! array_key_exists('source_ref', $after)) {
            // B12 has no source_ref column: keep agent run provenance in after_json.
            $after['source_ref'] = $ctx->sourceRef;
        }

        $this->logger->log(
            action: $action,
            objectType: $schema->entityKey,
            objectId: (string) $id,
            before: $before,
            after: $after,
            reason: $reason === null ? null : mb_substr($reason, 0, 255),
            overrides: $this->auditOverrides($ctx, $schema),
        );
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int|null, pack_id: string|null, pack_version: string|null, request_id?: string}
     */
    public function auditOverrides(WriteContext $ctx, EntitySchema $schema): array
    {
        $overrides = [
            'tenant_id' => $ctx->tenantId,
            'actor_type' => $ctx->actorType,
            'actor_id' => $ctx->actorId,
            'pack_id' => $schema->packId,
            'pack_version' => $schema->packVersion,
        ];

        if ($ctx->requestId !== null && $ctx->requestId !== '') {
            $overrides['request_id'] = $ctx->requestId;
        }

        return $overrides;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $extra
     */
    public function dispatch(
        EntitySchema $schema,
        string $action,
        array $record,
        array $before,
        array $after,
        WriteContext $ctx,
        array $extra,
    ): void {
        $context = array_merge([
            'tenant_id' => $ctx->tenantId,
            'actor_type' => $ctx->actorType,
            'actor_id' => $ctx->actorId,
        ], $extra);

        $this->events->dispatch(new DomainEvent(
            entity: $schema->entityKey,
            action: $action,
            record: $record,
            before: $before,
            after: $after,
            context: $context,
        ));
    }

    /**
     * @param  array<string, mixed>  $record
     * @return list<string>
     */
    public function allowedActions(WriteContext $ctx, EntitySchema $schema, array $record): array
    {
        if (($record['record_status'] ?? 'active') !== 'active'
            || $this->stateDefinition($ctx->tenantId, $schema->entityKey) === null) {
            return [];
        }

        try {
            return $this->stateMachine->allowedActions(
                $ctx->tenantId,
                $schema->entityKey,
                $record,
                ['current_user' => $this->stateUserContext($ctx)],
            );
        } catch (StateDefinitionNotFoundException) {
            return [];
        }
    }

    /**
     * @return StateDefinition|null
     */
    public function stateDefinition(int $tenantId, string $entityKey): ?array
    {
        try {
            return $this->stateDefinitions->load($tenantId, $entityKey);
        } catch (StateDefinitionNotFoundException) {
            return null;
        }
    }

    /**
     * @param  StateDefinition  $definition
     */
    public function hasTransition(array $definition, string $action): bool
    {
        foreach ($definition['transitions'] as $transition) {
            if ($transition['code'] === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{id: int, tenant_id: int, roles: list<string>}
     */
    public function stateUserContext(WriteContext $ctx): array
    {
        $roles = [];

        if ($ctx->user !== null) {
            foreach (RolePermissionMatcher::enabledRoles($ctx->user) as $role) {
                $roles[] = (string) $role->role_code;
            }
        }

        return ['id' => $ctx->actorId ?? 0, 'tenant_id' => $ctx->tenantId, 'roles' => $roles];
    }

    public function stateUser(WriteContext $ctx): SysUser
    {
        if ($ctx->user !== null) {
            return $ctx->user;
        }

        // StateMachine::transition requires a SysUser; system contexts pass a
        // transient proxy (audit actor_type from StateMachine will be "human").
        $proxy = new SysUser;
        $proxy->forceFill([
            'id' => $ctx->actorId ?? 0,
            'tenant_id' => $ctx->tenantId,
            'status' => 'active',
        ]);

        return $proxy;
    }

    /**
     * @param  StateDefinition|null  $definition
     */
    public function logTransitionDenied(
        WriteContext $ctx,
        EntitySchema $schema,
        ?array $definition,
        int $id,
        InvalidTransitionException $exception,
    ): void {
        $statusField = $definition !== null ? $definition['status_field'] : 'status';
        $before = null;

        if ($exception->currentStatus !== null) {
            $before = [$statusField => $exception->currentStatus];

            if ($exception->currentVersion !== null) {
                $before['version'] = $exception->currentVersion;
            }
        }

        $this->logger->denied(
            action: 'transition',
            objectType: $schema->entityKey,
            reason: mb_substr($exception->reason, 0, 255),
            objectId: (string) $id,
            before: $before,
            overrides: $this->auditOverrides($ctx, $schema),
        );
    }
}
