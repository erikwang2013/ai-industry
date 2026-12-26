<?php

namespace App\Domain\Attachment;

use Illuminate\Support\ServiceProvider;

/**
 * Default attachment hooks; bind replacements for a real antivirus scanner or
 * business reference checks.
 */
class AttachmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AttachmentScanner::class, NoopAttachmentScanner::class);
        $this->app->bind(AttachmentReferenceChecker::class, NullAttachmentReferenceChecker::class);
    }
}
