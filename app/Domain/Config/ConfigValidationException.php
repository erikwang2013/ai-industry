<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Raised when a B14 config key/value fails structural or domain validation.
 */
final class ConfigValidationException extends RuntimeException
{
    public const ERROR_CODE = 'CONFIG_INVALID';

    public function __construct(string $message, public readonly string $errorCode = self::ERROR_CODE)
    {
        parent::__construct($message);
    }
}
