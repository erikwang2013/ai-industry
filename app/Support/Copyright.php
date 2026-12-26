<?php

namespace App\Support;

use Erikwang2013\Encryption\EncryptionManagerFactory;
use RuntimeException;

final class Copyright
{
    private const CIPHER = 'aes-256-gcm';

    private const KEY_CONTEXT = 'ai-industry:copyright:v1';

    private const SEALED_URL = 'djFj+eBUz7voavSKScz42U0rcq8dYTqErQR29GlAas1L8jcJ+LYQYS7loeLFcA==';

    private const MARKER_PREFIX = 'ai-industry-copyright:';

    private static ?string $resolved = null;

    public static function url(): string
    {
        if (self::$resolved !== null) {
            return self::$resolved;
        }

        $raw = base64_decode(self::SEALED_URL, true);

        $key = hash('sha256', self::KEY_CONTEXT, true);
        $manager = EncryptionManagerFactory::fromMasterKey($key, self::CIPHER);
        $plain = $manager->decrypt($raw, self::CIPHER);

        if ($plain === '') {
            throw new RuntimeException('Invalid watermark payload.');
        }

        return self::$resolved = $plain;
    }

    public static function watermark(): string
    {
        return self::MARKER_PREFIX.substr(hash('sha256', self::url()), 0, 16);
    }

    public static function sealed(): string
    {
        return self::SEALED_URL;
    }

    public static function verify(string $candidate): bool
    {
        return hash_equals(self::url(), $candidate);
    }
}
