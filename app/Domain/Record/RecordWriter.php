<?php

namespace App\Domain\Record;

use App\Domain\Auth\Rbac\PermissionService;

/**
 * Create/update/softDelete/forceDelete execution flows (validation, optimistic
 * write, B12 audit, domain event, allowed actions) inside the idempotency
 * transaction.
 */
final class RecordWriter
{
    public function __construct(
        private readonly RecordStore $store,
        private readonly RecordValidator $validator,
        private readonly RecordIdempotency $idempotency,
        private readonly RecordRuntime $runtime,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function create(WriteContext $ctx, EntitySchema $schema, array $data, ?string $idempotencyKey = null): array
    {
        $hash = RecordIdempotency::hash([
            'operation' => 'record.create',
            'entity' => $schema->entityKey,
            'data' => $data,
        ]);

        return $this->idempotency->run($ctx->tenantId, 'record.create', $idempotencyKey, $hash, function () use ($ctx, $schema, $data): array {
            $clean = $this->validator->validate($schema, $data, null, true);
            $now = now();
            $row = ['tenant_id' => $ctx->tenantId, 'record_status' => 'active', 'version' => 1];

            foreach (['created_at' => $now, 'updated_at' => $now, 'created_by' => $ctx->actorId, 'updated_by' => $ctx->actorId] as $column => $value) {
                if ($schema->hasColumn($column)) {
                    $row[$column] = $value;
                }
            }

            foreach ($clean as $field => $value) {
                $row[$field] = $schema->toStorageValue($field, $value);
            }

            $id = $this->store->insert($schema, $row);
            $record = $this->store->findActive($schema, $id);
            $this->runtime->audit($ctx, $schema, 'record.create', $id, null, $record);
            $this->runtime->dispatch($schema, 'created', $record, [], $record, $ctx, []);

            return ['record' => $record, 'allowed_actions' => $this->runtime->allowedActions($ctx, $schema, $record)];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function update(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        array $data,
        int $expectedVersion,
        ?string $idempotencyKey = null,
    ): array {
        $hash = RecordIdempotency::hash([
            'operation' => 'record.update',
            'entity' => $schema->entityKey,
            'id' => $id,
            'data' => $data,
            'expected_version' => $expectedVersion,
        ]);

        return $this->idempotency->run($ctx->tenantId, 'record.update', $idempotencyKey, $hash, function () use ($ctx, $schema, $id, $data, $expectedVersion): array {
            $record = $this->store->lockActive($schema, $id);
            $oldVersion = (int) $record['version'];

            if ($expectedVersion !== $oldVersion) {
                throw RecordException::conflict($oldVersion);
            }

            $clean = $this->validator->validate($schema, $data, $record, false);
            $this->guardStatusWrite($ctx, $schema, $record, $clean);
            $this->guardFrozenWrite($ctx, $record, $clean);
            $updated = $this->applyUpdate($schema, $id, $record, $clean, $ctx);
            $this->runtime->audit($ctx, $schema, 'record.update', $id, $record, $updated);
            $this->runtime->dispatch($schema, 'updated', $updated, $record, $updated, $ctx, []);

            return ['record' => $updated, 'allowed_actions' => $this->runtime->allowedActions($ctx, $schema, $updated)];
        });
    }

    /**
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function softDelete(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        string $reason,
        ?int $expectedVersion,
        ?string $idempotencyKey,
        string $recordStatus,
    ): array {
        $hash = RecordIdempotency::hash([
            'operation' => 'record.delete',
            'entity' => $schema->entityKey,
            'id' => $id,
            'reason' => $reason,
            'expected_version' => $expectedVersion,
            'record_status' => $recordStatus,
        ]);

        return $this->idempotency->run($ctx->tenantId, 'record.delete', $idempotencyKey, $hash, function () use ($ctx, $schema, $id, $reason, $expectedVersion, $recordStatus): array {
            $record = $this->store->lockActive($schema, $id);
            $oldVersion = (int) $record['version'];

            if ($expectedVersion !== null && $expectedVersion !== $oldVersion) {
                throw RecordException::conflict($oldVersion);
            }

            $updates = ['record_status' => $recordStatus, 'version' => $oldVersion + 1];

            if ($schema->hasColumn('updated_at')) {
                $updates['updated_at'] = now();
            }

            if ($schema->hasColumn('updated_by')) {
                $updates['updated_by'] = $ctx->actorId;
            }

            if ($this->store->updateOptimistic($schema, $id, $oldVersion, $updates) !== 1) {
                $current = $this->store->findActive($schema, $id);
                throw RecordException::conflict((int) $current['version']);
            }

            $updated = $this->store->find($schema, $id);
            $this->runtime->audit($ctx, $schema, 'record.delete', $id, $record, $updated, $reason);
            $this->runtime->dispatch($schema, 'deleted', $updated, $record, $updated, $ctx, [
                'reason' => $reason,
                'record_status' => $recordStatus,
            ]);

            return ['record' => $updated, 'allowed_actions' => []];
        });
    }

    /**
     * Apply validated field updates with an optimistic version bump.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $clean
     * @return array<string, mixed>
     */
    public function applyUpdate(EntitySchema $schema, int $id, array $record, array $clean, WriteContext $ctx): array
    {
        $this->guardStatusWrite($ctx, $schema, $record, $clean);
        $this->guardFrozenWrite($ctx, $record, $clean);

        $oldVersion = (int) $record['version'];
        $updates = [];

        foreach ($clean as $field => $value) {
            $updates[$field] = $schema->toStorageValue($field, $value);
        }

        $updates['version'] = $oldVersion + 1;

        if ($schema->hasColumn('updated_at')) {
            $updates['updated_at'] = now();
        }

        if ($schema->hasColumn('updated_by')) {
            $updates['updated_by'] = $ctx->actorId;
        }

        if ($this->store->updateOptimistic($schema, $id, $oldVersion, $updates) !== 1) {
            $current = $this->store->findActive($schema, $id);
            throw RecordException::conflict((int) $current['version']);
        }

        return $this->store->findActive($schema, $id);
    }

    /**
     * Permanently delete a record (super-permission path; callers enforce the
     * admin:data:destroy permission). The pre-delete snapshot is audited and a
     * deleted event is dispatched inside the idempotency transaction.
     *
     * @return array{record: array<string, mixed>, allowed_actions: list<string>}
     */
    public function forceDelete(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        string $reason,
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
    ): array {
        $hash = RecordIdempotency::hash([
            'operation' => 'record.force_delete',
            'entity' => $schema->entityKey,
            'id' => $id,
            'reason' => $reason,
            'expected_version' => $expectedVersion,
        ]);

        return $this->idempotency->run($ctx->tenantId, 'record.force_delete', $idempotencyKey, $hash, function () use ($ctx, $schema, $id, $reason, $expectedVersion): array {
            $record = $this->store->lockAny($schema, $id);
            $oldVersion = (int) ($record['version'] ?? 1);

            if ($expectedVersion !== null && $expectedVersion !== $oldVersion) {
                throw RecordException::conflict($oldVersion);
            }

            if ($this->store->deleteById($schema, $id) !== 1) {
                throw new RecordException('NOT_FOUND', 404, "Record [{$id}] was not found for entity [{$schema->entityKey}].");
            }

            $after = ['id' => $id, 'tenant_id' => $schema->tenantId, 'record_status' => 'deleted', 'hard_deleted' => true];
            $this->runtime->audit($ctx, $schema, 'record.force_delete', $id, $record, $after, $reason);
            $this->runtime->dispatch($schema, 'deleted', $record, $record, $after, $ctx, [
                'reason' => $reason,
                'record_status' => 'deleted',
                'hard_deleted' => true,
            ]);

            return ['record' => $record, 'allowed_actions' => []];
        });
    }

    /**
     * Updates and custom actions may not change the state machine's status
     * field directly: that would bypass transition guards and approval gates.
     * Echoing the current status unchanged is harmless and stripped; create
     * keeps the initial value, transitions go through StateMachine.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $clean
     */
    private function guardStatusWrite(WriteContext $ctx, EntitySchema $schema, array $record, array &$clean): void
    {
        if ($clean === []) {
            return;
        }

        $definition = $this->runtime->stateDefinition($ctx->tenantId, $schema->entityKey);

        if ($definition === null) {
            return;
        }

        $statusField = $definition['status_field'];

        if (! array_key_exists($statusField, $clean)) {
            return;
        }

        if ((string) ($clean[$statusField] ?? '') === (string) ($record[$statusField] ?? '')) {
            unset($clean[$statusField]);

            return;
        }

        throw new RecordValidationException([
            $statusField => ["Field [{$statusField}] can only be changed through a state transition action."],
        ]);
    }

    /**
     * A frozen (locked) record is read-only: ordinary updates are rejected.
     * Only an explicit unfreeze update by a holder of admin:data:destroy (or a
     * system context) may clear the frozen flag; transitions unfreeze through
     * the state machine's unfreeze action.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $clean
     */
    private function guardFrozenWrite(WriteContext $ctx, array $record, array $clean): void
    {
        $frozen = $this->truthy($record['is_frozen'] ?? null) || $this->truthy($record['frozen'] ?? null);

        if (! $frozen) {
            return;
        }

        $unfreezing = (array_key_exists('is_frozen', $clean) && ! $this->truthy($clean['is_frozen']))
            || (array_key_exists('frozen', $clean) && ! $this->truthy($clean['frozen']));

        if ($unfreezing && ($ctx->user === null || $this->permissions->can($ctx->user, 'admin:data:destroy', 'data'))) {
            return;
        }

        throw new RecordException('RECORD_FROZEN', 423, __('Record is frozen and cannot be modified.'));
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }
}
