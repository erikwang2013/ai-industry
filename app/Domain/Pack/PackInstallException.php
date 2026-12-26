<?php

namespace App\Domain\Pack;

use RuntimeException;
use Throwable;

/**
 * Raised by PackInstaller preview/install/activate operations (design 01 §8).
 *
 * Error codes follow design 01 §8; IDEMPOTENCY_* codes cover the idempotency
 * key protocol used by PackInstaller::install().
 */
class PackInstallException extends RuntimeException
{
    public const PACK_NOT_FOUND = 'PACK_NOT_FOUND';

    public const PACK_INCOMPATIBLE = 'PACK_INCOMPATIBLE';

    public const PACK_ALREADY_BOUND = 'PACK_ALREADY_BOUND';

    public const PACK_TENANT_NOT_PROVISIONING = 'PACK_TENANT_NOT_PROVISIONING';

    public const PACK_INSTALL_FAILED = 'PACK_INSTALL_FAILED';

    public const PACK_SELF_CHECK_FAILED = 'PACK_SELF_CHECK_FAILED';

    public const IDEMPOTENCY_IN_PROGRESS = 'IDEMPOTENCY_IN_PROGRESS';

    public const IDEMPOTENCY_CONFLICT = 'IDEMPOTENCY_CONFLICT';

    public const IDEMPOTENCY_KEY_INVALID = 'IDEMPOTENCY_KEY_INVALID';

    private const HTTP_STATUS = [
        self::PACK_NOT_FOUND => 404,
        self::PACK_INCOMPATIBLE => 422,
        self::PACK_ALREADY_BOUND => 409,
        self::PACK_TENANT_NOT_PROVISIONING => 409,
        self::PACK_INSTALL_FAILED => 500,
        self::PACK_SELF_CHECK_FAILED => 422,
        self::IDEMPOTENCY_IN_PROGRESS => 409,
        self::IDEMPOTENCY_CONFLICT => 409,
        self::IDEMPOTENCY_KEY_INVALID => 422,
    ];

    public readonly int $httpStatus;

    /**
     * @var list<string>
     */
    public readonly array $issues;

    /**
     * @param  list<string>  $issues
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        ?int $httpStatus = null,
        array $issues = [],
        ?Throwable $previous = null,
    ) {
        $this->httpStatus = $httpStatus ?? self::HTTP_STATUS[$errorCode] ?? 500;
        $this->issues = $issues;

        parent::__construct($message, 0, $previous);
    }
}
