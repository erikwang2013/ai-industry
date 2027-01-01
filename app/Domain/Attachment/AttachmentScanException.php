<?php

namespace App\Domain\Attachment;

use RuntimeException;

final class AttachmentScanException extends RuntimeException
{
    public function __construct(public readonly string $scanReason = 'infected', ?string $message = null)
    {
        parent::__construct($message ?? __('Attachment failed virus scanning.'));
    }
}
