<?php

use App\Domain\Agent\AgentServiceProvider;
use App\Domain\Attachment\AttachmentServiceProvider;
use App\Domain\Automation\AutomationServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\AuthorizationServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\RateLimitServiceProvider;

return [
    AppServiceProvider::class,
    AuthorizationServiceProvider::class,
    RateLimitServiceProvider::class,
    AttachmentServiceProvider::class,
    AutomationServiceProvider::class,
    AgentServiceProvider::class,
    AdminPanelProvider::class,
];
