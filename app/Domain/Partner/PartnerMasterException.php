<?php

namespace App\Domain\Partner;

use RuntimeException;

/**
 * Raised when a B17 partner master write violates format, uniqueness or
 * reference protection rules.
 */
final class PartnerMasterException extends RuntimeException
{
    public const NOT_FOUND = 'PARTNER_NOT_FOUND';

    public const INVALID = 'PARTNER_INVALID';

    public const CODE_EXISTS = 'PARTNER_CODE_EXISTS';

    public const CODE_IMMUTABLE = 'PARTNER_CODE_IMMUTABLE';

    public const IN_USE = 'PARTNER_IN_USE';

    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
