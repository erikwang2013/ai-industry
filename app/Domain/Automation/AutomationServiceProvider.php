<?php

namespace App\Domain\Automation;

use App\Domain\Automation\Contracts\AgentRunDispatcher;
use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Flow\DomainEvent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires the automation engine into domain events and binds replaceable
 * notification / agent dispatcher contracts (null defaults).
 */
class AutomationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NotificationSender::class, NotificationServiceSender::class);
        $this->app->bind(AgentRunDispatcher::class, NullAgentRunDispatcher::class);
        $this->app->singleton(ScanRegistry::class);
        $this->app->singleton(AutomationEngine::class);
    }

    public function boot(): void
    {
        Event::listen(DomainEvent::class, function (DomainEvent $event): void {
            try {
                $this->app->make(AutomationEngine::class)->handleEvent($event);
            } catch (Throwable $exception) {
                // Automation listener must never abort the triggering business write.
                Log::error('automation.event_listener_failed', [
                    'event' => $event->name(),
                    'error' => $exception->getMessage(),
                ]);
            }
        });
    }
}
