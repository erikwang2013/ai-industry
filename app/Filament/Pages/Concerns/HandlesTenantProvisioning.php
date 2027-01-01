<?php

namespace App\Filament\Pages\Concerns;

use App\Domain\Audit\OperationLogger;
use App\Domain\Pack\PackCatalogService;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Tenancy\TenantProvisioningService;
use App\Models\SysTenant;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * INIT1 provisioning, INIT2 pack selection and INIT3 preview for TenantWizard.
 */
trait HandlesTenantProvisioning
{
    public function provisionTenant(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if (! $this->ensurePermission('admin:tenant:create', 'tenant')) {
            return;
        }

        try {
            $result = app(TenantProvisioningService::class)->provision(
                $this->infoInput(),
                (int) $this->user()->id,
            );
        } catch (ValidationException $exception) {
            $this->stepErrors = $exception->errors();
            $this->fail($this->firstError($this->stepErrors));

            return;
        } catch (Throwable $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $tenantId = (int) ($result['tenant']['id'] ?? 0);
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            $this->fail(__('Unexpected tenant creation result.'));

            return;
        }

        $this->applyTenant($tenant);
        $admin = $result['admin'];
        $role = $result['role'];
        $this->provisioned = [
            'tenant_code' => (string) $tenant->tenant_code,
            'admin_username' => is_string($admin['username'] ?? null) ? $admin['username'] : 'admin',
            'admin_role' => is_string($role['role_code'] ?? null) ? $role['role_code'] : TenantProvisioningService::BASE_ROLE_CODE,
            'admin_password' => is_string($result['generated_password'] ?? null) ? $result['generated_password'] : null,
        ];
        $this->info['admin_password'] = '';
        $this->step = 2;
        $this->notify(__('Tenant created; please select an industry pack.'));
    }

    public function selectPack(string $packId, string $version = ''): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail(__('Complete step 1 to create a tenant first.'));

            return;
        }

        try {
            $detail = app(PackCatalogService::class)->show($packId, $version !== '' ? $version : null);
        } catch (PackInstallException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->packId = is_string($detail['pack_id'] ?? null) ? $detail['pack_id'] : $packId;
        $this->packVersion = is_string($detail['version'] ?? null) ? $detail['version'] : $version;
        $this->packDetail = $detail;
        $this->preview = null;
        // A different pack/version needs a fresh install confirmation token.
        $this->idempotencyKey = '';
        $this->replayed = false;
        $this->step = 2;
        $this->notify(__('Selected industry pack ').$this->packId.' v'.$this->packVersion);
    }

    public function goToPreview(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if ($this->tenantId <= 0) {
            $this->fail(__('Complete step 1 to create a tenant first.'));

            return;
        }

        if ($this->packId === '') {
            $this->fail(__('Please select an industry pack first.'));

            return;
        }

        $this->step = 3;
        $this->runPreview();
    }

    public function runPreview(): void
    {
        if (! $this->ensurePermission('admin:pack:read', 'pack')) {
            return;
        }

        $tenant = $this->visibleTenant($this->tenantId);

        if (! $tenant instanceof SysTenant || $this->packId === '') {
            $this->fail($tenant instanceof SysTenant ? __('Please select an industry pack first.') : __('Tenant not found.'));

            return;
        }

        $user = $this->user();

        try {
            $report = app(PackInstaller::class)->preview(
                (int) $tenant->id,
                $this->packId,
                $this->packVersion !== '' ? $this->packVersion : null,
            );
        } catch (PackInstallException $exception) {
            $this->preview = null;
            $this->stepErrors = ['__form' => array_merge([$exception->getMessage()], $exception->issues)];
            $this->fail($exception->getMessage());

            return;
        }

        $pack = $report['pack'];
        $reportPackId = $pack['pack_id'];
        $version = $pack['version'];
        $checksum = $pack['checksum'];
        $conflicts = $report['conflicts'];
        $report['rollbacks'] = $report['rollback_plan'];

        $overrides = [
            'tenant_id' => $tenant->id,
            'pack_id' => $reportPackId,
            'pack_version' => $version,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];

        app(OperationLogger::class)->log(
            action: 'pack.preview',
            objectType: 'sys_tenant',
            objectId: (string) $tenant->id,
            before: null,
            after: [
                'tenant_id' => $tenant->id,
                'pack_id' => $reportPackId,
                'version' => $version,
                'compatible' => $report['compatible'],
                'conflicts_count' => count($conflicts),
                'checksum' => $checksum,
            ],
            overrides: $overrides,
        );

        $this->preview = $report;
        $this->packVersion = $version;
        $this->step = 3;
        $this->notify(__('Preview generated.'));
    }

    public function goToParams(): void
    {
        $this->clearMessages();
        $this->stepErrors = [];

        if (! is_array($this->preview)) {
            $this->fail(__('Please generate the preview report first.'));

            return;
        }

        if (($this->preview['compatible'] ?? false) !== true) {
            $this->fail(__('Preview contains conflicts; installation cannot continue.'));

            return;
        }

        $this->step = 4;
        $this->loadEffectiveParams();
    }

    /**
     * @return array<string, mixed>
     */
    private function infoInput(): array
    {
        $optional = [
            'admin_username', 'admin_mobile', 'admin_email', 'admin_password', 'timezone', 'locale',
            'data_region', 'contact_name', 'contact_phone', 'contact_email',
        ];

        $input = [];
        $input['tenant_code'] = trim($this->info['tenant_code'] ?? '');
        $input['name'] = trim($this->info['name'] ?? '');
        $input['admin_name'] = trim($this->info['admin_name'] ?? '');

        foreach ($optional as $key) {
            $value = trim($this->info[$key] ?? '');
            $input[$key] = $value === '' ? null : $value;
        }

        return $input;
    }
}
