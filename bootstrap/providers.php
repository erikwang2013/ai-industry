<?php

use App\Domain\Agent\AgentServiceProvider;
use App\Domain\Attachment\AttachmentServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\AuthorizationServiceProvider;
use App\Providers\RateLimitServiceProvider;

return [
    AppServiceProvider::class,
    AuthorizationServiceProvider::class,
    RateLimitServiceProvider::class,
    AttachmentServiceProvider::class,
    AgentServiceProvider::class,
];
