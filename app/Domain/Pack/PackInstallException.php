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

    public const PACK_UPGRADE_NOT_ALLOWED = 'PACK_UPGRADE_NOT_ALLOWED';

    public const PACK_UPGRADE_FAILED = 'PACK_UPGRADE_FAILED';

    public const PACK_OVERRIDE_NOT_FOUND = 'PACK_OVERRIDE_NOT_FOUND';

    public const PACK_OVERRIDE_FORBIDDEN = 'PACK_OVERRIDE_FORBIDDEN';

    public const PACK_OVERRIDE_CONFLICT = 'PACK_OVERRIDE_CONFLICT';

    public const PACK_SNAPSHOT_NOT_FOUND = 'PACK_SNAPSHOT_NOT_FOUND';

    public const PACK_SNAPSHOT_INVALID = 'PACK_SNAPSHOT_INVALID';

    public const PACK_SNAPSHOT_CHECKSUM_MISMATCH = 'PACK_SNAPSHOT_CHECKSUM_MISMATCH';

    public const PACK_ROLLBACK_NOT_ALLOWED = 'PACK_ROLLBACK_NOT_ALLOWED';

    public const PACK_ROLLBACK_FAILED = 'PACK_ROLLBACK_FAILED';

    public const PACK_LOCK_TIMEOUT = 'PACK_LOCK_TIMEOUT';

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
        self::PACK_UPGRADE_NOT_ALLOWED => 422,
        self::PACK_UPGRADE_FAILED => 500,
        self::PACK_OVERRIDE_NOT_FOUND => 404,
        self::PACK_OVERRIDE_FORBIDDEN => 422,
        self::PACK_OVERRIDE_CONFLICT => 409,
        self::PACK_SNAPSHOT_NOT_FOUND => 404,
        self::PACK_SNAPSHOT_INVALID => 422,
        self::PACK_SNAPSHOT_CHECKSUM_MISMATCH => 409,
        self::PACK_ROLLBACK_NOT_ALLOWED => 409,
        self::PACK_ROLLBACK_FAILED => 500,
        self::PACK_LOCK_TIMEOUT => 409,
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
