<?php

namespace App\Domain\Attachment;

/**
 * Default scanner hook: virus scanning is optional (ClamAV can be bound to
 * AttachmentScanner); without a configured scanner uploads pass through.
 */
final class NoopAttachmentScanner implements AttachmentScanner
{
    public function scan(string $contents, string $filename, string $mime): void {}
}
