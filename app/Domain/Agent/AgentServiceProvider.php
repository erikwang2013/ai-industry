<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Contracts\NotificationGateway;
use Illuminate\Support\ServiceProvider;

class AgentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NotificationGateway::class, NotificationServiceGateway::class);
    }
}
