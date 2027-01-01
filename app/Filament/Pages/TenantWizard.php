<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackCatalogService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Tenancy\TenantAccess;
use App\Filament\Pages\Concerns\HandlesTenantActivation;
use App\Filament\Pages\Concerns\HandlesTenantInstall;
use App\Filament\Pages\Concerns\HandlesTenantProvisioning;
use App\Filament\Support\AdminPage;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Tenant initialization wizard: INIT1 info -> INIT2 pack -> INIT3 preview ->
 * INIT4 params -> INIT5 install confirm -> INIT6 operation progress -> INIT8
 * health -> INIT9 activation/bootstrap report. Every write and read reuses the
 * domain services and enforces the same RBAC and tenant visibility rules.
 */
class TenantWizard extends AdminPage
{
    use HandlesTenantActivation;
    use HandlesTenantInstall;
    use HandlesTenantProvisioning;

    protected const STEPS = [1, 2, 3, 4, 5, 6, 8, 9];

    protected string $view = 'filament.pages.tenant-wizard';

    protected static ?string $slug = 'tenant-wizard';

    public function getTitle(): string|Htmlable
    {
        return __('Tenant Initialization Wizard');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Tenant Initialization Wizard');
    }

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public int $tenantId = 0;

    #[Url]
    public int $step = 1;

    /** @var array<string, string> */
    public array $info = [
        'tenant_code' => '', 'name' => '', 'admin_name' => '', 'admin_username' => 'admin',
        'admin_mobile' => '', 'admin_email' => '', 'admin_password' => '',
        'timezone' => 'Asia/Shanghai', 'locale' => 'zh-CN', 'data_region' => '',
        'contact_name' => '', 'contact_phone' => '', 'contact_email' => '',
    ];

    /** @var array<string, mixed> */
    public array $tenant = [];

    /** @var list<array<string, mixed>> */
    public array $packs = [];

    #[Url]
    public string $packId = '';

    #[Url]
    public string $packVersion = '';

    /** @var array<string, mixed>|null */
    public ?array $packDetail = null;

    /** @var array<string, mixed>|null */
    public ?array $preview = null;

    public string $paramsTimezone = '';

    public string $paramsJson = '{}';

    /** @var array<string, mixed> */
    public array $installParams = [];

    /** @var array<string, mixed>|null */
    public ?array $paramsEffective = null;

    /** @var list<string> */
    public array $appliedParams = [];

    public string $idempotencyKey = '';

    public bool $replayed = false;

    public int $operationId = 0;

    /** @var array<string, mixed>|null */
    public ?array $operation = null;

    /** @var array<string, mixed>|null */
    public ?array $health = null;

    /** @var array<string, mixed>|null */
    public ?array $activation = null;

    /** @var array<string, mixed>|null */
    public ?array $bootstrap = null;

    /** @var array<string, mixed> */
    public array $provisioned = [];

    /** @var array<string, list<string>> */
    public array $stepErrors = [];

    public static function canAccess(): bool
    {
        $user = Auth::guard('admin')->user();

        if (! $user instanceof SysUser) {
            return false;
        }

        $permissions = app(PermissionService::class);

        return $permissions->can($user, 'admin:pack:read', 'pack')
            || $permissions->can($user, 'admin:tenant:create', 'tenant');
    }

    public function mount(): void
    {
        if ($this->tenantId <= 0) {
            $this->tenantId = (int) request()->query('tenantId', 0);
        }

        if (! in_array($this->step, self::STEPS, true)) {
            $this->step = (int) request()->query('step', 1);
        }

        $this->loadPacks();

        if ($this->tenantId > 0) {
            $tenant = $this->visibleTenant($this->tenantId);

            if (! $tenant instanceof SysTenant) {
                abort(404, __('Tenant not found'));
            }

            $this->applyTenant($tenant);

            if (! in_array($this->step, self::STEPS, true) || $this->step === 1) {
                $this->step = 2;
            }

            $this->loadLatestOperation();
            $this->restoreWizardState();

            if ($this->packId !== '' && $this->packDetail === null) {
                try {
                    $this->packDetail = app(PackCatalogService::class)->show($this->packId, $this->packVersion !== '' ? $this->packVersion : null);
                } catch (Throwable) {
                    $this->packDetail = null;
                }
            }

            if ($this->step === 3) {
                $this->runPreview();
            } elseif ($this->step === 8) {
                $this->runHealth();
            } elseif ($this->step === 9) {
                $this->loadBootstrap();
            }
        } else {
            $this->step = 1;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $ctx = $this->ctx();

        return [
            'canCreate' => $ctx->can('admin:tenant:create', 'tenant'),
            'canInstall' => $ctx->can('admin:pack:install', 'pack'),
            'canRead' => $ctx->can('admin:pack:read', 'pack'),
        ];
    }

    protected function loadPacks(): void
    {
        try {
            $this->packs = app(PackCatalogService::class)->list('published');
        } catch (Throwable $exception) {
            $this->packs = [];
            $this->fail($exception->getMessage());
        }
    }

    protected function loadLatestOperation(): void
    {
        if ($this->tenantId <= 0) {
            return;
        }

        $record = PackOperationRecord::query()
            ->where('tenant_id', $this->tenantId)
            ->orderByDesc('id')
            ->first();

        if (! $record instanceof PackOperationRecord) {
            return;
        }

        $operations = app(PackOperationService::class);

        try {
            $visible = $operations->findVisible((int) $record->id, $this->user());
        } catch (PackInstallException) {
            return;
        }

        $this->operationId = (int) $visible->id;
        $this->operation = $operations->serialize($visible);
    }

    protected function applyTenant(SysTenant $tenant): void
    {
        $this->tenantId = (int) $tenant->id;
        $this->tenant = [
            'id' => (int) $tenant->id,
            'tenant_code' => (string) $tenant->tenant_code,
            'name' => (string) $tenant->name,
            'status' => (string) $tenant->status,
            'timezone' => (string) $tenant->timezone,
            'locale' => (string) $tenant->locale,
            'data_region' => $tenant->data_region,
            'current_pack_id' => $tenant->current_pack_id,
            'current_pack_version' => $tenant->current_pack_version,
        ];

        if ($this->paramsTimezone === '') {
            $this->paramsTimezone = (string) $tenant->timezone;
        }
    }

    public function dehydrate(): void
    {
        $this->persistWizardState();
    }

    protected function persistWizardState(): void
    {
        if ($this->tenantId <= 0) {
            return;
        }

        session([$this->wizardStateKey() => [
            'packId' => $this->packId,
            'packVersion' => $this->packVersion,
            'packDetail' => $this->packDetail,
            'preview' => $this->preview,
            'paramsTimezone' => $this->paramsTimezone,
            'paramsJson' => $this->paramsJson,
            'installParams' => $this->installParams,
            'paramsEffective' => $this->paramsEffective,
            'appliedParams' => $this->appliedParams,
            'idempotencyKey' => $this->idempotencyKey,
            'operationId' => $this->operationId,
        ]]);
    }

    protected function restoreWizardState(): void
    {
        $state = session($this->wizardStateKey(), []);
        if (! is_array($state)) {
            return;
        }

        if ($this->packId === '' && is_string($state['packId'] ?? null)) {
            $this->packId = $state['packId'];
        }
        if ($this->packVersion === '' && is_string($state['packVersion'] ?? null)) {
            $this->packVersion = $state['packVersion'];
        }
        if (! is_array($this->packDetail) && is_array($state['packDetail'] ?? null)) {
            $this->packDetail = $state['packDetail'];
        }
        if (! is_array($this->preview) && is_array($state['preview'] ?? null)) {
            $this->preview = $state['preview'];
        }
        if ($this->paramsJson === '{}' && is_string($state['paramsJson'] ?? null)) {
            $this->paramsJson = $state['paramsJson'];
        }
        if ($this->paramsTimezone === '' && is_string($state['paramsTimezone'] ?? null)) {
            $this->paramsTimezone = $state['paramsTimezone'];
        }
        if ($this->installParams === [] && is_array($state['installParams'] ?? null)) {
            $this->installParams = $state['installParams'];
        }
        if (! is_array($this->paramsEffective) && is_array($state['paramsEffective'] ?? null)) {
            $this->paramsEffective = $state['paramsEffective'];
        }
        if ($this->appliedParams === [] && is_array($state['appliedParams'] ?? null)) {
            $this->appliedParams = array_values(array_filter($state['appliedParams'], 'is_string'));
        }
        if ($this->idempotencyKey === '' && is_string($state['idempotencyKey'] ?? null)) {
            $this->idempotencyKey = $state['idempotencyKey'];
        }
        if ($this->operationId <= 0 && is_numeric($state['operationId'] ?? null)) {
            $this->operationId = (int) $state['operationId'];
        }
    }

    protected function wizardStateKey(): string
    {
        return 'admin.tenant_wizard.'.(int) ($this->user()->id ?? 0).'.'.(int) $this->tenantId;
    }

    protected function visibleTenant(int $tenantId): ?SysTenant
    {
        if ($tenantId <= 0) {
            return null;
        }

        return TenantAccess::visibleTenant($tenantId, $this->user());
    }
}
