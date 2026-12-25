<?php

namespace App\Domain\Attachment;

use App\Models\Attachment;

final class NullAttachmentReferenceChecker implements AttachmentReferenceChecker
{
    public function isReferenced(Attachment $attachment): bool
    {
        return false;
    }
}
