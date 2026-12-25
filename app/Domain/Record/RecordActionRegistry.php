<?php

namespace App\Domain\Record;

use Illuminate\Container\Attributes\Singleton;

/**
 * Registry of non-state action handlers keyed by entity and action code.
 *
 * Handler contract:
 *   fn(array $record, array $payload, WriteContext $context, EntitySchema $schema, array $actionContext): array
 * returning ['data' => [field => value], 'result' => mixed]; a return value
 * without either key is treated as the action result and leaves the record
 * unchanged.
 */
#[Singleton]
final class RecordActionRegistry
{
    /** @var array<string, callable> */
    private array $handlers = [];

    public function register(string $entityKey, string $actionCode, callable $handler): void
    {
        $this->handlers[$entityKey.':'.$actionCode] = $handler;
    }

    public function get(string $entityKey, string $actionCode): ?callable
    {
        $handler = $this->handlers[$entityKey.':'.$actionCode] ?? null;

        return is_callable($handler) ? $handler : null;
    }

    public function has(string $entityKey, string $actionCode): bool
    {
        return $this->get($entityKey, $actionCode) !== null;
    }

    public function clear(): void
    {
        $this->handlers = [];
    }
}
