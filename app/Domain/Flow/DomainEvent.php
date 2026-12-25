<?php

namespace App\Domain\Flow;

/**
 * Lightweight domain event published for state transitions (design 02 §3),
 * named <entity>.<action> so automations can subscribe by entity/event.
 */
final class DomainEvent
{
    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $entity,
        public readonly string $action,
        public readonly array $record,
        public readonly array $before = [],
        public readonly array $after = [],
        public readonly array $context = [],
    ) {}

    public function name(): string
    {
        return $this->entity.'.'.$this->action;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'entity' => $this->entity,
            'action' => $this->action,
            'name' => $this->name(),
            'record' => $this->record,
            'before' => $this->before,
            'after' => $this->after,
            'context' => $this->context,
        ];
    }
}
