<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Notification\NotificationSender;
use App\Models\SysTenant;
use Illuminate\Console\Command;

class NotificationsRecoverLeasesCommand extends Command
{
    use FormatsJsonOutput;
    use ResolvesTenant;

    protected $signature = 'notifications:recover-leases
        {--tenant= : Tenant id or tenant_code}';

    protected $description = 'Return expired sending leases to pending so due rows can be retried';

    public function handle(NotificationSender $sender): int
    {
        $tenantOption = $this->option('tenant');
        $hasTenant = is_string($tenantOption) && trim($tenantOption) !== '';
        $tenant = $hasTenant ? $this->resolveTenantOption() : null;

        if ($hasTenant && ! $tenant instanceof SysTenant) {
            return $this->failOutput('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $recovered = $sender->recoverExpiredLeases($tenant instanceof SysTenant ? (int) $tenant->id : null);

        return $this->writeJson(['recovered' => $recovered]);
    }
}
