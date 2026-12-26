<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Contracts\NotificationGateway;
use App\Domain\Automation\Contracts\AgentRunDispatcher;
use Illuminate\Support\ServiceProvider;

class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NotificationGateway::class, NotificationServiceGateway::class);
        $this->app->bind(AgentSleeper::class, SystemAgentSleeper::class);
        // Singleton so admin/version invalidation (forget) applies to the same cache instance.
        $this->app->singleton(AgentRegistry::class);
        // Overrides AutomationServiceProvider's NullAgentRunDispatcher; tests
        // binding their own fake instance later still win.
        $this->app->bind(AgentRunDispatcher::class, AgentRunJobDispatcher::class);
    }
}
