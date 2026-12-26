<?php

namespace App\Domain\Query;

use App\Domain\Audit\OperationLogger;
use App\Domain\Record\EntitySchema;
use App\Models\SysUser;

/**
 * Writes the B12 read_sensitive audit row for sensitive field reads
 * (field names only, never values).
 *
 * @phpstan-type AllowedField array{type: string, def: array<string, mixed>}
 */
final class QueryAudit
{
    public function __construct(private readonly OperationLogger $logger) {}

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $context
     */
    public function sensitive(
        EntitySchema $schema,
        array $allowed,
        array $fields,
        string $operation,
        array $context,
    ): void {
        $sensitive = [];
        foreach ($fields as $field) {
            if (isset($allowed[$field]) && QueryDsl::isSensitive($allowed[$field]['def']) && ! in_array($field, $sensitive, true)) {
                $sensitive[] = $field;
            }
        }

        if ($sensitive === []) {
            return;
        }

        $after = [
            'operation' => $operation,
            'entity' => $schema->entityKey,
            'fields' => $sensitive,
        ];

        $tool = $context['tool'] ?? null;
        if (is_string($tool) && $tool !== '') {
            $after['tool'] = $tool;
        }
        $sourceRef = $context['source_ref'] ?? null;
        if (is_string($sourceRef) && $sourceRef !== '') {
            $after['source_ref'] = $sourceRef;
        }

        $user = ($context['user'] ?? null) instanceof SysUser ? $context['user'] : null;
        $actorType = $context['actor_type'] ?? null;
        $actorType = is_string($actorType) && $actorType !== ''
            ? $actorType
            : ($user !== null ? 'human' : 'system');

        if (array_key_exists('actor_id', $context)) {
            $actorId = is_int($context['actor_id']) ? $context['actor_id'] : null;
        } else {
            $actorId = $actorType === 'human' && $user !== null ? (int) $user->id : null;
        }

        $overrides = [
            'tenant_id' => $schema->tenantId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'pack_id' => $schema->packId,
            'pack_version' => $schema->packVersion,
        ];

        $requestId = $context['request_id'] ?? null;
        if (is_string($requestId) && $requestId !== '') {
            $overrides['request_id'] = $requestId;
        }

        $this->logger->log(
            action: 'read_sensitive',
            objectType: $schema->entityKey,
            objectId: null,
            after: $after,
            overrides: $overrides,
        );
    }
}
