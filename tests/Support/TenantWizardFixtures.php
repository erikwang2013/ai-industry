<?php

namespace Tests\Support;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackPublisher;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

trait TenantWizardFixtures
{
    use RbacFixtures;

    /** @var list<int> */
    private array $trackedSchemaTenantIds = [];

    protected function cleanupWizardSchemas(): void
    {
        foreach ($this->trackedSchemaTenantIds as $tenantId) {
            $schemas = ['tenant_'.$tenantId];
            $rows = DB::select(
                'select nspname from pg_catalog.pg_namespace where nspname like ? or nspname like ?',
                ['preview_'.$tenantId.'_%', 'archive_'.$tenantId.'_%'],
            );

            foreach ($rows as $row) {
                if (is_object($row) && is_string($row->nspname ?? null)) {
                    $schemas[] = $row->nspname;
                }
            }

            foreach (array_unique($schemas) as $schema) {
                try {
                    DB::statement('drop schema if exists "'.$schema.'" cascade');
                } catch (Throwable) {
                    // Best-effort cleanup; RefreshDatabase also rolls back test transactions.
                }
            }
        }

        $this->trackedSchemaTenantIds = [];
    }

    private function trackWizardTenant(int $tenantId): void
    {
        if (! in_array($tenantId, $this->trackedSchemaTenantIds, true)) {
            $this->trackedSchemaTenantIds[] = $tenantId;
        }
    }

    private function publishMoldFixture(): PackRegistry
    {
        return $this->app->make(PackPublisher::class)
            ->publish(base_path('tests/Fixtures/packs/mold'), '1.0.0')
            ->registry;
    }

    private function publishDraftCopy(PackRegistry $published): PackRegistry
    {
        return PackRegistry::create([
            'pack_id' => $published->pack_id,
            'version' => '0.9.0',
            'name' => 'Draft MOLD',
            'core_version_range' => $published->core_version_range,
            'manifest' => $published->manifest,
            'manifest_checksum' => $published->manifest_checksum,
            'signature' => null,
            'status' => 'draft',
            'counts' => $published->counts,
            'published_at' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function wizardTenant(array $overrides = []): SysTenant
    {
        $suffix = bin2hex(random_bytes(4));
        $tenant = SysTenant::create(array_merge([
            'tenant_code' => 'WZ'.$suffix,
            'name' => 'Wizard Tenant '.$suffix,
            'status' => 'provisioning',
            'timezone' => 'Asia/Shanghai',
            'locale' => 'zh-CN',
        ], $overrides));
        $this->trackWizardTenant($tenant->id);

        return $tenant;
    }

    private function platformAdmin(): SysUser
    {
        $tenant = $this->makeTenant(['status' => 'active']);
        [$user] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);

        return $user;
    }

    private function systemAdmin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

        return $user;
    }

    private function operatorUser(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'operator');

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('wizard-test')->plainTextToken);
    }

    private function installMoldDirect(SysTenant $tenant, string $idempotencyKey, int $requestedBy = 1): PackOperationRecord
    {
        return $this->app->make(PackInstaller::class)->install(
            $tenant->id,
            'MOLD',
            null,
            [],
            $idempotencyKey,
            $requestedBy,
        );
    }

    private function dropFirstPackIndex(SysTenant $tenant): string
    {
        $asset = PackInstalledAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('asset_type', 'index')
            ->orderBy('asset_key')
            ->firstOrFail();
        $index = (string) $asset->asset_key;
        DB::statement('drop index "tenant_'.$tenant->id.'"."'.$index.'"');

        return $index;
    }

    private function lastLog(string $action): OperationLog
    {
        return OperationLog::query()->where('action', $action)->orderByDesc('id')->firstOrFail();
    }

    /**
     * @return array<string, int>
     */
    private function businessCounts(): array
    {
        return [
            'bindings' => TenantPackBinding::query()->count(),
            'operations' => PackOperationRecord::query()->count(),
            'assets' => PackInstalledAsset::query()->count(),
            'definitions' => PackInstalledDefinition::query()->count(),
            'roles' => SysRole::query()->count(),
            'dictionaries' => DictionaryItem::query()->count(),
            'configs' => SysConfig::query()->count(),
        ];
    }

    private function assertNoInternalPaths(string $text): void
    {
        $this->assertStringNotContainsString(base_path(), $text);
        $this->assertDoesNotMatchRegularExpression('~(?:/tmp|/home|/var|/usr|/opt|/root|/srv)/~', $text);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedArtisanOutput(): array
    {
        $decoded = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        /** @var array<string, mixed> $payload */
        $payload = $decoded;

        return $payload;
    }
}
