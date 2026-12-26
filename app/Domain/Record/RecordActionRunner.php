<?php

namespace App\Domain\Record;

use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateMachine;
use App\Domain\Tenancy\SchemaManager;
use InvalidArgumentException;

/**
 * Routes action() calls: state-definition transitions delegate to
 * StateMachine::transition (no double version/audit/event), while non-state
 * actions run a handler registered in RecordActionRegistry.
 */
final class RecordActionRunner
{
    public function __construct(
        private readonly RecordStore $store,
        private readonly RecordValidator $validator,
        private readonly RecordIdempotency $idempotency,
        private readonly RecordActionRegistry $registry,
        private readonly RecordWriter $writer,
        private readonly RecordRuntime $runtime,
        private readonly StateMachine $stateMachine,
    ) {}

    public function registerActionHandler(string $entityKey, string $actionCode, callable $handler): void
    {
        if (! SchemaManager::isValidIdentifier($entityKey)) {
            throw new InvalidArgumentException("Invalid entity key [{$entityKey}].");
        }

        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $actionCode) !== 1) {
            throw new InvalidArgumentException("Invalid action code [{$actionCode}].");
        }

        $this->registry->register($entityKey, $actionCode, $handler);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function action(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        string $actionCode,
        array $payload = [],
        ?int $expectedVersion = null,
        ?string $idempotencyKey = null,
        array $context = [],
    ): array {
        $definition = $this->runtime->stateDefinition($ctx->tenantId, $schema->entityKey);
        $isTransition = $definition !== null && $this->runtime->hasTransition($definition, $actionCode);
        $handler = $isTransition ? null : $this->registry->get($schema->entityKey, $actionCode);
        $hash = RecordIdempotency::hash([
            'operation' => 'record.action',
            'entity' => $schema->entityKey,
            'id' => $id,
            'action' => $actionCode,
            'payload' => $payload,
            'expected_version' => $expectedVersion,
            'approved' => $context['approved'] ?? null,
            'approval_id' => $context['approval_id'] ?? null,
        ]);

        if ($isTransition || ($handler === null && $definition !== null)) {
            try {
                return $this->runStateTransition($ctx, $schema, $id, $actionCode, $payload, $expectedVersion, $idempotencyKey, $context, $hash);
            } catch (InvalidTransitionException $exception) {
                $this->runtime->logTransitionDenied($ctx, $schema, $definition, $id, $exception);

                throw $exception;
            }
        }

        if ($handler === null) {
            throw new RecordException('ACTION_UNSUPPORTED', 409, "Action [{$actionCode}] is not supported for entity [{$schema->entityKey}].");
        }

        return $this->runCustomAction($ctx, $schema, $id, $actionCode, $payload, $expectedVersion, $idempotencyKey, $context, $hash, $handler);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function runStateTransition(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        string $actionCode,
        array $payload,
        ?int $expectedVersion,
        ?string $idempotencyKey,
        array $context,
        string $hash,
    ): array {
        return $this->idempotency->run($ctx->tenantId, 'record.action', $idempotencyKey, $hash, function () use ($ctx, $schema, $id, $actionCode, $payload, $expectedVersion, $context): array {
            $record = $this->store->lockActive($schema, $id);
            $clean = $this->validator->validate($schema, $payload, $record, false);
            $storage = [];

            foreach ($clean as $field => $value) {
                $storage[$field] = $schema->toStorageValue($field, $value);
            }

            $stateContext = array_merge(['current_user' => $this->runtime->stateUserContext($ctx)], $context);

            if ($expectedVersion !== null) {
                $stateContext['expected_version'] = $expectedVersion;
            }

            $updated = $this->stateMachine->transition(
                $this->runtime->stateUser($ctx),
                $schema->entityKey,
                $id,
                $actionCode,
                $storage,
                $stateContext,
            );
            $allowed = $updated['allowed_actions'] ?? [];
            unset($updated['allowed_actions']);
            $allowedActions = [];

            if (is_array($allowed)) {
                foreach ($allowed as $item) {
                    if (is_string($item)) {
                        $allowedActions[] = $item;
                    }
                }
            }

            return ['record' => $schema->normalizeRow($updated), 'allowed_actions' => $allowedActions];
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function runCustomAction(
        WriteContext $ctx,
        EntitySchema $schema,
        int $id,
        string $actionCode,
        array $payload,
        ?int $expectedVersion,
        ?string $idempotencyKey,
        array $context,
        string $hash,
        callable $handler,
    ): array {
        return $this->idempotency->run($ctx->tenantId, 'record.action', $idempotencyKey, $hash, function () use ($ctx, $schema, $id, $actionCode, $payload, $expectedVersion, $context, $handler): array {
            $record = $this->store->lockActive($schema, $id);
            $oldVersion = (int) $record['version'];

            if ($expectedVersion !== null && $expectedVersion !== $oldVersion) {
                throw RecordException::conflict($oldVersion);
            }

            $cleanPayload = $this->validator->validate($schema, $payload, $record, false);
            $handlerResult = $handler($record, $cleanPayload, $ctx, $schema, $context);

            if (! is_array($handlerResult)) {
                throw new RecordException('ACTION_HANDLER_INVALID', 500, "Action handler for [{$schema->entityKey}.{$actionCode}] must return an array.");
            }

            $data = [];
            $result = $handlerResult;

            if (array_key_exists('data', $handlerResult) || array_key_exists('result', $handlerResult)) {
                $rawData = $handlerResult['data'] ?? [];

                if (! is_array($rawData)) {
                    throw new RecordException('ACTION_HANDLER_INVALID', 500, "Action handler data for [{$schema->entityKey}.{$actionCode}] must be an array.");
                }

                $data = $rawData;
                $result = $handlerResult['result'] ?? null;
            }

            $updated = $record;

            if ($data !== []) {
                $clean = $this->validator->validate($schema, $data, $record, false);
                $updated = $this->writer->applyUpdate($schema, $id, $record, $clean, $ctx);
            }

            $this->runtime->audit($ctx, $schema, 'record.action', $id, $record, $updated);
            $this->runtime->dispatch($schema, 'action', $updated, $record, $updated, $ctx, [
                'action_code' => $actionCode,
                'payload' => $cleanPayload,
            ]);

            return [
                'record' => $updated,
                'allowed_actions' => $this->runtime->allowedActions($ctx, $schema, $updated),
                'result' => $result,
            ];
        });
    }
}
