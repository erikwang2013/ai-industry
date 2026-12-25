<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Raised when a write is attempted for a frozen tenant (B1 status=frozen).
 */
class TenantFrozenException extends RuntimeException
{
    public const ERROR_CODE = 'TENANT_FROZEN';

    public const HTTP_STATUS = 423;

    public function __construct(public readonly int $tenantId)
    {
        parent::__construct("Tenant [{$tenantId}] is frozen; write operations are not allowed.");
    }
}
