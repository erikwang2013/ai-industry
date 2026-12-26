<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Notification\NotificationSender;
use App\Models\SysTenant;
use Illuminate\Console\Command;

class NotificationsDispatchCommand extends Command
{
    use FormatsJsonOutput;
    use ResolvesTenant;

    protected $signature = 'notifications:dispatch
        {--tenant= : Tenant id or tenant_code}
        {--limit=100 : Max due outbox rows to attempt}';

    protected $description = 'Recover expired leases and send due/retry notification outbox rows';

    public function handle(NotificationSender $sender): int
    {
        $tenantOption = $this->option('tenant');
        $hasTenant = is_string($tenantOption) && trim($tenantOption) !== '';
        $tenant = $hasTenant ? $this->resolveTenantOption() : null;

        if ($hasTenant && ! $tenant instanceof SysTenant) {
            return $this->failOutput('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $limitOption = $this->option('limit');

        if (! is_numeric($limitOption) || (int) $limitOption < 1) {
            return $this->failOutput('VALIDATION_FAILED', '--limit must be a positive integer.');
        }

        $tenantId = $tenant instanceof SysTenant ? (int) $tenant->id : null;
        $recovered = $sender->recoverExpiredLeases($tenantId);
        $counts = $sender->sendDue($tenantId, (int) $limitOption);

        return $this->writeJson(['recovered' => $recovered] + $counts);
    }
}
