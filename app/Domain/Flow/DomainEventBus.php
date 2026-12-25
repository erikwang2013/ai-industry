<?php

namespace App\Domain\Flow;

use Illuminate\Support\Facades\Event;

/**
 * Dispatches Flow domain events through Laravel's event dispatcher on the
 * caller's connection/transaction (listener failures roll the transaction back).
 */
class DomainEventBus
{
    public function dispatch(DomainEvent $event): void
    {
        Event::dispatch($event);
    }
}
