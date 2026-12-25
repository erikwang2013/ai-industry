<?php

namespace App\Domain\Attachment;

/**
 * Virus-scan hook invoked before an attachment is persisted. Implementations
 * reject by throwing AttachmentScanException (or any Throwable; the service
 * fails closed and records a denied audit row).
 */
interface AttachmentScanner
{
    public function scan(string $contents, string $filename, string $mime): void;
}
