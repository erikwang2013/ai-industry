<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantFrozenException;
use App\Domain\Tenancy\Exceptions\TenantNotFoundException;
use App\Domain\Tenancy\Exceptions\TenantNotResolvedException;
use App\Domain\Tenancy\Exceptions\TenantTerminatedException;
use App\Models\SysTenant;
use Illuminate\Support\Facades\Context;
use InvalidArgumentException;

/**
 * Request-, job- or schedule-scoped active tenant.
 *
 * Resolution loads B1 and refuses terminated tenants; frozen tenants may be
 * resolved read-only and are rejected on writes by assertWritable()/HTTP
 * middleware. run() scopes a tenant for queue jobs/scheduled tasks, mirrors it
 * into shared Context for OperationLogger late resolution, and restores the
 * previous tenant and Context value even when the callback throws.
 */
class TenantContext
{
    private ?int $tenantId = null;

    private ?SysTenant $tenant = null;

    public function tenantId(): ?int
    {
        return $this->tenantId;
    }

    public function requireTenantId(): int
    {
        if ($this->tenantId === null) {
            throw new TenantNotResolvedException;
        }

        return $this->tenantId;
    }

    /**
     * Cached B1 row for the active tenant; null when no tenant is set.
     */
    public function tenant(): ?SysTenant
    {
        if ($this->tenantId === null) {
            return null;
        }

        if ($this->tenant === null) {
            $tenant = SysTenant::query()->find($this->tenantId);

            if (! $tenant instanceof SysTenant) {
                throw new TenantNotFoundException($this->tenantId);
            }

            $this->tenant = $tenant;
        }

        return $this->tenant;
    }

    /**
     * Resolve a tenant from B1. Frozen tenants are allowed for read-only
     * resolution; terminated or missing tenants are rejected.
     */
    public function set(int $tenantId): SysTenant
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new TenantNotFoundException($tenantId);
        }

        if ($tenant->status === 'terminated') {
            throw new TenantTerminatedException($tenant->id);
        }

        $this->tenantId = $tenant->id;
        $this->tenant = $tenant;

        return $tenant;
    }

    public function clear(): void
    {
        $this->tenantId = null;
        $this->tenant = null;
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function run(int $tenantId, callable $callback): mixed
    {
        $previousId = $this->tenantId;
        $previousTenant = $this->tenant;
        $hadContextValue = Context::has('tenant_id');
        $previousContextValue = Context::get('tenant_id');

        $this->set($tenantId);
        Context::add('tenant_id', $tenantId);

        try {
            return $callback();
        } finally {
            $this->tenantId = $previousId;
            $this->tenant = $previousTenant;

            if ($hadContextValue) {
                Context::add('tenant_id', $previousContextValue);
            } else {
                Context::forget('tenant_id');
            }
        }
    }

    public function assertNotTerminated(): void
    {
        $tenant = $this->requireTenant();

        if ($tenant->status === 'terminated') {
            throw new TenantTerminatedException($tenant->id);
        }
    }

    public function assertWritable(): void
    {
        $tenant = $this->requireTenant();

        if ($tenant->status === 'terminated') {
            throw new TenantTerminatedException($tenant->id);
        }

        if ($tenant->status === 'frozen') {
            throw new TenantFrozenException($tenant->id);
        }
    }

    private function requireTenant(): SysTenant
    {
        $tenant = $this->tenant();

        if ($tenant === null) {
            throw new TenantNotResolvedException;
        }

        return $tenant;
    }
}
