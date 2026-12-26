<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Notification\EscalationScanner;
use App\Models\SysTenant;
use Illuminate\Console\Command;

class NotificationsScanEscalationsCommand extends Command
{
    use FormatsJsonOutput;
    use ResolvesTenant;

    protected $signature = 'notifications:scan-escalations
        {--tenant= : Tenant id or tenant_code}';

    protected $description = 'Scan unread notifications and fire due escalation rules';

    public function handle(EscalationScanner $scanner): int
    {
        $tenantOption = $this->option('tenant');
        $hasTenant = is_string($tenantOption) && trim($tenantOption) !== '';
        $tenant = $hasTenant ? $this->resolveTenantOption() : null;

        if ($hasTenant && ! $tenant instanceof SysTenant) {
            return $this->failOutput('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        return $this->writeJson($scanner->scan($tenant instanceof SysTenant ? (int) $tenant->id : null));
    }
}
