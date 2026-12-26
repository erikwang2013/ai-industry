<?php

namespace App\Domain\Attachment;

use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Attachment hooks: selects the configured malware scanner (signature is the
 * safe default; clamav for production deep scanning; noop only for dev/tests)
 * and binds the reference checker extension point.
 */
class AttachmentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AttachmentScanner::class, function (): AttachmentScanner {
            $driver = strtolower(trim((string) config('attachment.scanner.driver', 'signature')));

            return match ($driver) {
                'noop' => new NoopAttachmentScanner,
                'signature' => new SignatureAttachmentScanner,
                'clamav' => new ClamAvAttachmentScanner(
                    (string) config('attachment.scanner.clamav.host', '127.0.0.1'),
                    (int) config('attachment.scanner.clamav.port', 3310),
                    (float) config('attachment.scanner.clamav.timeout_seconds', 5.0),
                ),
                default => throw new InvalidArgumentException("Unsupported attachment scanner driver [{$driver}]."),
            };
        });
        $this->app->bind(AttachmentReferenceChecker::class, NullAttachmentReferenceChecker::class);
    }
}
