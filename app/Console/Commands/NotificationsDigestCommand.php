<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FormatsJsonOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Notification\NotificationSender;
use App\Models\SysTenant;
use Illuminate\Console\Command;

class NotificationsDigestCommand extends Command
{
    use FormatsJsonOutput;
    use ResolvesTenant;

    protected $signature = 'notifications:digest
        {--tenant= : Tenant id or tenant_code}
        {--limit=100 : Max due digest rows to attempt}';

    protected $description = 'Send due daily digest notification rows';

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

        $counts = $sender->sendDue(
            $tenant instanceof SysTenant ? (int) $tenant->id : null,
            (int) $limitOption,
            true,
        );

        return $this->writeJson($counts);
    }
}
