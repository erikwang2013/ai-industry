<?php

namespace App\Providers;

use App\Domain\Approval\ApprovalSubjectStore;
use App\Domain\Approval\RecordApprovalSubjectStore;
use App\Domain\Audit\AuditContext;
use App\Domain\Auth\Admin\AdminLoginService;
use App\Domain\Partner\NullPartnerReferenceChecker;
use App\Domain\Partner\PartnerReferenceChecker;
use App\Domain\Storage\ObjectStorage;
use App\Domain\Storage\OssObjectStorage;
use App\Domain\Tenancy\EntityRegistry;
use App\Domain\Tenancy\TablePrefixMigrator;
use App\Domain\Tenancy\TenantContext;
use App\Models\SysUser;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ObjectStorage::class, function (): ObjectStorage {
            $disk = (string) config('filesystems.object_storage_disk', 'oss');

            return new OssObjectStorage(Storage::disk($disk));
        });

        $this->app->scoped(AuditContext::class, fn (): AuditContext => new AuditContext);
        $this->app->scoped(TenantContext::class, fn (): TenantContext => new TenantContext);
        $this->app->scoped(EntityRegistry::class, fn (): EntityRegistry => new EntityRegistry);
        $this->app->singleton(PartnerReferenceChecker::class, NullPartnerReferenceChecker::class);
        $this->app->bind(ApprovalSubjectStore::class, RecordApprovalSubjectStore::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The security logger does not create its directory; ensure it exists before the first request logs a threat.
        $securityLogPath = config('security.log.path');

        if (is_string($securityLogPath) && $securityLogPath !== '') {
            $securityLogDir = dirname($securityLogPath);

            if (! is_dir($securityLogDir)) {
                @mkdir($securityLogDir, 0700, true);
            }
        }

        Event::listen(Logout::class, function (Logout $event): void {
            if ($event->guard === 'admin' && $event->user instanceof SysUser) {
                app(AdminLoginService::class)->logout($event->user, request()->ip());
            }
        });

        // Migrations and tests need the core schema first; create it before Laravel creates its migration table.
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            if (! $this->app->runningInConsole() || $event->connection->getDriverName() !== 'pgsql') {
                return;
            }

            $searchPath = (string) $event->connection->getConfig('search_path');

            if (trim(explode(',', $searchPath)[0]) !== 'core') {
                return;
            }

            $exists = $event->connection->selectOne("select 1 from pg_namespace where nspname = 'core'");

            if ($exists === null) {
                $event->connection->statement('create schema if not exists "core"');
            }

            $prefix = (string) $event->connection->getTablePrefix();

            if ($prefix !== '') {
                (new TablePrefixMigrator)->renameLegacyTable(
                    $event->connection,
                    $prefix,
                    'core',
                    (string) config('database.migrations.table', 'migrations'),
                );
            }
        });
    }
}
