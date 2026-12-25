<?php

namespace App\Domain\Attachment;

use App\Models\Attachment;

/**
 * Hook for business-side reference checks before logical deletion. Bind an
 * implementation that inspects business tables/jsonb references; the default
 * allows deletion.
 */
interface AttachmentReferenceChecker
{
    public function isReferenced(Attachment $attachment): bool;
}
