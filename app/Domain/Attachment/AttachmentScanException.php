<?php

namespace App\Domain\Attachment;

use RuntimeException;

final class AttachmentScanException extends RuntimeException
{
    public function __construct(public readonly string $scanReason = 'infected', string $message = '附件未通过病毒扫描。')
    {
        parent::__construct($message);
    }
}
