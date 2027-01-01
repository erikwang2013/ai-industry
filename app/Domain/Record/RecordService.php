<?php

namespace App\Domain\Record;

use App\Domain\Auth\Rbac\PermissionService;
use App\Models\SysUser;

/**
 * Unified write entry for dynamic business records (P2-BE-13).
 *
 * Every create/update/action/softDelete validates input against the tenant's
 * active B5 binding + B4 entity manifest, enforces RBAC/DataScope for SysUsers
 * (or accepts a system WriteContext), runs the business write + B12 audit +
 * B18 idempotency + domain event in one DB transaction, and returns
 * ['record' => ..., 'allowed_actions' => [...]].
 *
 * Stateful actions matching a state definition transition delegate to
 * StateMachine::transition (it owns the version bump, audit, event and
 * guard/approval checks); non-state actions run a handler registered in
 * RecordActionRegistry.
 */
class RecordService
{
    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly RecordStore $store,
        private readonly RecordWriter $writer,
        private readonly RecordActionRunner $actions,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function create(SysUser|WriteContext $user, string $entityKey, array $data, ?string $idempotencyKey = null): array
    {
        $ctx = $this->resolveContext($user);
        $schema = $this->schemas->load($ctx->tenantId, $entityKey);
        $this->authorize($ctx, $schema, 'create');

        return $this->writer->create($ctx, $schema, $data, $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function update(
        SysUser|WriteContext $user,
        string $entityKey,
        int $id,
        array $data,
        int $expectedVersion,
        ?string $idempotencyKey = null,
    ): array {
        $ctx = $this->resolveContext($user);
        $schema = $this->schemas->load($ctx->tenantId, $entityKey);
        $this->assertRecordId($id);
        $this->authorize($ctx, $schema, 'update');
        $existing = $this->store->find($schema, $id);
        $this->authorize($ctx, $schema, 'update', $existing);

        return $this->writer->update($ctx, $schema, $id, $data, $expectedVersion, $idempotencyKey);
    }

    /**
     * Soft-delete (record_status=cancelled|voided; legacy aliases deleted/void
     * are mapped onto the canonical pack dictionary values) with version bump.
     *
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function softDelete(
        SysUser|WriteContext $user,
        string $entityKey,
        int $id,
        string $reason,
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
        string $recordStatus = 'cancelled',
    ): array {
        $recordStatus = match ($recordStatus) {
            'deleted' => 'cancelled',
            'void' => 'voided',
            default => $recordStatus,
        };

        if (! in_array($recordStatus, ['cancelled', 'voided'], true)) {
            throw new RecordValidationException(['record_status' => ['Record status must be cancelled or voided.']]);
        }

        if (trim($reason) === '') {
            throw new RecordValidationException(['reason' => ['Reason is required.']]);
        }

        $ctx = $this->resolveContext($user);
        $schema = $this->schemas->load($ctx->tenantId, $entityKey);
        $this->assertRecordId($id);
        $this->authorize($ctx, $schema, 'delete');
        $existing = $this->store->find($schema, $id);
        $this->authorize($ctx, $schema, 'delete', $existing);

        return $this->writer->softDelete($ctx, $schema, $id, $reason, $expectedVersion, $idempotencyKey, $recordStatus);
    }

    /**
     * Permanently delete a record. Only callers holding the super
     * admin:data:destroy permission may hard-delete; everyone else must use
     * softDelete().
     *
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function forceDelete(
        SysUser|WriteContext $user,
        string $entityKey,
        int $id,
        string $reason,
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
    ): array {
        if (trim($reason) === '') {
            throw new RecordValidationException(['reason' => ['Reason is required.']]);
        }

        $ctx = $this->resolveContext($user);
        $schema = $this->schemas->load($ctx->tenantId, $entityKey);
        $this->assertRecordId($id);

        if ($ctx->user !== null) {
            $this->permissions->authorize($ctx->user, 'admin:data:destroy', 'data');
        }

        return $this->writer->forceDelete($ctx, $schema, $id, $reason, $expectedVersion, $idempotencyKey);
    }

    /**
     * Alias of softDelete() marking the record as void.
     *
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function void(
        SysUser|WriteContext $user,
        string $entityKey,
        int $id,
        string $reason,
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
    ): array {
        return $this->softDelete($user, $entityKey, $id, $reason, $expectedVersion, $idempotencyKey, 'voided');
    }

    /**
     * Execute a state transition action or a registered non-state action.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function action(
        SysUser|WriteContext $user,
        string $entityKey,
        int $id,
        string $actionCode,
        array $payload = [],
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
        array $context = [],
    ): array {
        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $actionCode) !== 1) {
            throw new RecordValidationException(['action' => ['Action code is invalid.']]);
        }

        $ctx = $this->resolveContext($user);
        $schema = $this->schemas->load($ctx->tenantId, $entityKey);
        $this->assertRecordId($id);
        $this->authorize($ctx, $schema, 'transition');
        $existing = $this->store->find($schema, $id);
        $this->authorize($ctx, $schema, 'transition', $existing);

        return $this->actions->action($ctx, $schema, $id, $actionCode, $payload, $expectedVersion, $idempotencyKey, $context);
    }

    /**
     * Register a non-state action callback: fn(record, payload, ctx, schema, context): array.
     */
    public function registerActionHandler(string $entityKey, string $actionCode, callable $handler): void
    {
        $this->actions->registerActionHandler($entityKey, $actionCode, $handler);
    }

    private function resolveContext(SysUser|WriteContext $user): WriteContext
    {
        $ctx = $user instanceof WriteContext ? $user : WriteContext::fromUser($user);

        if ($ctx->tenantId <= 0) {
            throw new RecordException('TENANT_NOT_FOUND', 404, 'User has no tenant.');
        }

        return $ctx;
    }

    /**
     * @param  array<string, mixed>|null  $record
     */
    private function authorize(WriteContext $ctx, EntitySchema $schema, string $verb, ?array $record = null): void
    {
        if ($ctx->user === null) {
            return;
        }

        $this->permissions->authorize(
            $ctx->user,
            "entity:{$schema->entityKey}:{$verb}",
            $schema->entityKey,
            $record,
            ['entity' => $schema->entityKey, 'kind' => 'entity'],
        );
    }

    private function assertRecordId(int $id): void
    {
        if ($id <= 0) {
            throw new RecordValidationException(['id' => ['Record id must be a positive integer.']]);
        }
    }
}
