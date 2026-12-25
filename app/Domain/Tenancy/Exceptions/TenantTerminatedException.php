<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Raised when a terminated tenant (B1 status=terminated) is resolved or used.
 */
class TenantTerminatedException extends RuntimeException
{
    public const ERROR_CODE = 'TENANT_TERMINATED';

    public const HTTP_STATUS = 403;

    public function __construct(public readonly int $tenantId)
    {
        parent::__construct("Tenant [{$tenantId}] has been terminated.");
    }
}
