<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Raised when the requested tenant does not exist in core.sys_tenant (B1).
 */
class TenantNotFoundException extends RuntimeException
{
    public const ERROR_CODE = 'TENANT_NOT_FOUND';

    public const HTTP_STATUS = 403;

    public function __construct(public readonly int $tenantId)
    {
        parent::__construct("Tenant [{$tenantId}] was not found.");
    }
}
