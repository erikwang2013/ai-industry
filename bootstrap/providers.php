<?php

use App\Domain\Attachment\AttachmentServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\AuthorizationServiceProvider;

return [
    AppServiceProvider::class,
    AuthorizationServiceProvider::class,
    AttachmentServiceProvider::class,
];
