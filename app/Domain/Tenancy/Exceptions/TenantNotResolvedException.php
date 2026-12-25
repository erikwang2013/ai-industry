<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Raised when tenant-scoped work runs without an active TenantContext.
 */
class TenantNotResolvedException extends RuntimeException
{
    public const ERROR_CODE = 'TENANT_NOT_RESOLVED';

    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? 'No tenant context has been resolved.');
    }
}
