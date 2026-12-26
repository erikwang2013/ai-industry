<?php

namespace App\Console\Commands\Concerns;

use App\Models\SysTenant;

trait ResolvesTenant
{
    /**
     * Locate a tenant by numeric id or tenant_code from the --tenant option.
     */
    protected function resolveTenantOption(): ?SysTenant
    {
        $value = $this->option('tenant');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (ctype_digit($value)) {
            $tenant = SysTenant::query()->find((int) $value);

            if ($tenant instanceof SysTenant) {
                return $tenant;
            }
        }

        $tenant = SysTenant::query()->where('tenant_code', $value)->first();

        return $tenant instanceof SysTenant ? $tenant : null;
    }
}
