<?php

namespace App\Domain\Attachment;

/**
 * Built-in fail-closed signature scanner for environments without clamd.
 * Rejects EICAR test content, executable magic headers and embedded PHP tags.
 * For production deep scanning configure ATTACHMENT_SCANNER_DRIVER=clamav.
 */
final class SignatureAttachmentScanner implements AttachmentScanner
{
    private const EICAR = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

    private const EXECUTABLE_MAGICS = [
        'MZ',
        "\x7FELF",
        "\xCA\xFE\xBA\xBE",
        "\xCF\xFA\xED\xFE",
        "\xFE\xED\xFA\xCF",
    ];

    public function scan(string $contents, string $filename, string $mime): void
    {
        if (str_contains($contents, self::EICAR)) {
            throw new AttachmentScanException('eicar_test', __('Attachment matches a virus test signature.'));
        }

        foreach (self::EXECUTABLE_MAGICS as $magic) {
            if (str_starts_with($contents, $magic)) {
                throw new AttachmentScanException('executable_content', __('Attachment contains executable file signatures.'));
            }
        }

        if (stripos($contents, '<?php') !== false || stripos($contents, '<?=') !== false) {
            throw new AttachmentScanException('embedded_php', __('Attachment contains embedded PHP code.'));
        }
    }
}
