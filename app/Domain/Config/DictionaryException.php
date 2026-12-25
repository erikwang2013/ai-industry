<?php

namespace App\Domain\Config;

use RuntimeException;

/**
 * Raised when a B19 dictionary item write violates format, reference or source rules.
 */
final class DictionaryException extends RuntimeException
{
    public const INVALID = 'DICTIONARY_INVALID';

    public const ITEM_NOT_FOUND = 'DICTIONARY_ITEM_NOT_FOUND';

    public const ITEM_REFERENCED = 'DICTIONARY_ITEM_REFERENCED';

    public const ITEM_PROTECTED = 'DICTIONARY_ITEM_PROTECTED';

    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
