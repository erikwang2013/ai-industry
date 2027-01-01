<?php

namespace App\Domain\Attachment;

/**
 * clamd TCP INSTREAM scanner. Any connection, protocol or timeout error fails
 * closed as scanner_unavailable so uploads never bypass scanning silently.
 */
final class ClamAvAttachmentScanner implements AttachmentScanner
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly float $timeoutSeconds,
    ) {}

    public function scan(string $contents, string $filename, string $mime): void
    {
        $errno = 0;
        $errstr = '';
        $timeout = max(1.0, $this->timeoutSeconds);
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $this->host, max(1, $this->port)),
            $errno,
            $errstr,
            $timeout,
        );

        if (! is_resource($socket)) {
            throw new AttachmentScanException('scanner_unavailable', __('Virus scanning service is unavailable.'));
        }

        try {
            stream_set_timeout($socket, (int) ceil($timeout));

            if (@fwrite($socket, "zINSTREAM\0") === false) {
                throw new AttachmentScanException('scanner_unavailable', __('Failed to write to virus scanning service.'));
            }

            foreach (str_split($contents, 8192) as $chunk) {
                $frame = pack('N', strlen($chunk)).$chunk;

                if (@fwrite($socket, $frame) === false) {
                    throw new AttachmentScanException('scanner_unavailable', __('Virus scanning service transport failed.'));
                }
            }

            if (@fwrite($socket, pack('N', 0)) === false) {
                throw new AttachmentScanException('scanner_unavailable', __('Failed to end virus scanning service transport.'));
            }

            $response = @stream_get_contents($socket);

            if (! is_string($response) || trim($response) === '') {
                throw new AttachmentScanException('scanner_unavailable', __('Virus scanning service returned no result.'));
            }

            $normalized = trim($response);

            if (str_contains($normalized, 'FOUND')) {
                throw new AttachmentScanException('infected', __('Attachment failed virus scanning.'));
            }

            if (! str_contains($normalized, 'OK')) {
                throw new AttachmentScanException('scanner_error', __('Virus scanning service returned an unexpected result.'));
            }
        } finally {
            @fclose($socket);
        }
    }
}
