<?php

namespace App\Filament\Pages;

use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Partner\PartnerMasterException;
use App\Domain\Partner\PartnerMasterService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B17 partner master CRUD for the selected tenant. Output rows and edit
 * prefill pass through FieldMasker; writes reuse PartnerMasterService so
 * immutable code, reference protection and B12 audit match the API.
 */
class PartnerAdmin extends AdminPage
{
    protected string $view = 'filament.pages.partner-admin';

    protected static ?string $slug = 'partners';

    public function getTitle(): string|Htmlable
    {
        return __('Partners');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Partners');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 3;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'partner_master';

    private const PAGE_SIZE = 20;

    #[Url]
    public string $filterType = '';

    #[Url]
    public string $filterStatus = '';

    #[Url]
    public string $filterQ = '';

    public int $page = 1;

    public int $editingId = 0;

    public string $formCode = '';

    public string $formType = 'supplier';

    public string $formName = '';

    public string $formCategory = '';

    public string $formContactName = '';

    public string $formContactPhone = '';

    public string $formContactEmail = '';

    public string $formStatus = 'enabled';

    /** @var array<string, string> */
    public array $maskedContacts = [];

    public function updatedFilterType(): void
    {
        $this->page = 1;
        $this->clearMessages();
    }

    public function updatedFilterStatus(): void
    {
        $this->page = 1;
        $this->clearMessages();
    }

    public function updatedFilterQ(): void
    {
        $this->page = 1;
        $this->clearMessages();
    }

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterType = '';
        $this->filterStatus = '';
        $this->filterQ = '';
        $this->page = 1;
    }

    public function goPage(int $page): void
    {
        $this->clearMessages();
        $this->page = max(1, $page);
    }

    public function newPartner(): void
    {
        $this->clearMessages();
        $this->resetForm();
        $this->notice = __('Switched to adding a partner.');
    }

    public function edit(int $id): void
    {
        $this->clearMessages();

        try {
            $row = app(PartnerMasterService::class)->find($this->currentTenantId(), $id);
        } catch (PartnerMasterException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $raw = [
            'contact_name' => $row->contact_name,
            'contact_phone' => $row->contact_phone,
            'contact_email' => $row->contact_email,
        ];
        $masked = app(FieldMasker::class)->mask($this->user(), 'partner_master', $raw);
        $this->editingId = (int) $row->id;
        $this->formCode = $row->code;
        $this->formType = $row->type;
        $this->formName = $row->name;
        $this->formCategory = (string) ($row->category ?? '');
        $this->formContactName = (string) ($masked['contact_name'] ?? '');
        $this->formContactPhone = (string) ($masked['contact_phone'] ?? '');
        $this->formContactEmail = (string) ($masked['contact_email'] ?? '');
        $this->formStatus = $row->status;
        $this->maskedContacts = [
            'contact_name' => $this->formContactName,
            'contact_phone' => $this->formContactPhone,
            'contact_email' => $this->formContactEmail,
        ];

        if (! array_key_exists('contact_phone', $masked)) {
            $this->maskedContacts['contact_phone'] = '';
        }
    }

    public function save(): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'partner_master')) {
            return;
        }

        $tenantId = $this->currentTenantId();
        $service = app(PartnerMasterService::class);
        $contacts = [
            'contact_name' => trim($this->formContactName),
            'contact_phone' => trim($this->formContactPhone),
            'contact_email' => trim($this->formContactEmail),
        ];

        if ($this->editingId > 0) {
            $data = [
                'type' => $this->formType,
                'name' => $this->formName,
                'category' => $this->formCategory,
                'status' => $this->formStatus,
            ];

            // shortcut: masked contact fields stay untouched unless re-entered; add a reveal endpoint if inline partial contact edits are required.
            foreach ($contacts as $field => $value) {
                if (array_key_exists($field, $this->maskedContacts) && $value === trim($this->maskedContacts[$field])) {
                    continue;
                }
                $data[$field] = $value === '' ? null : $value;
            }

            try {
                $row = $service->update($tenantId, $this->editingId, $data);
            } catch (PartnerMasterException $exception) {
                $this->fail($exception->getMessage());

                return;
            } catch (Throwable) {
                $this->fail(__('Failed to save partner.'));

                return;
            }

            $this->notify(__('Partner updated: ').$row->code);
            $this->resetForm();

            return;
        }

        $data = array_merge([
            'code' => trim($this->formCode),
            'type' => $this->formType,
            'name' => $this->formName,
            'category' => $this->formCategory === '' ? null : $this->formCategory,
            'contact_name' => $contacts['contact_name'] === '' ? null : $contacts['contact_name'],
            'contact_phone' => $contacts['contact_phone'] === '' ? null : $contacts['contact_phone'],
            'contact_email' => $contacts['contact_email'] === '' ? null : $contacts['contact_email'],
            'status' => $this->formStatus,
        ]);

        try {
            $row = $service->create($tenantId, $data);
        } catch (PartnerMasterException $exception) {
            $this->fail($exception->getMessage());

            return;
        } catch (Throwable) {
            $this->fail(__('Failed to save partner.'));

            return;
        }

        $this->notify(__('Partner created: ').$row->code);
        $this->resetForm();
    }

    public function toggleStatus(int $id, string $status): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'partner_master')) {
            return;
        }

        if (! in_array($status, PartnerMasterService::STATUSES, true)) {
            $this->fail(__('Status must be enabled or disabled.'));

            return;
        }

        try {
            $row = app(PartnerMasterService::class)->update($this->currentTenantId(), $id, ['status' => $status]);
        } catch (PartnerMasterException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(($status === 'disabled' ? __('Partner disabled: ') : __('Partner enabled: ')).$row->code);
    }

    public function delete(int $id): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'partner_master')) {
            return;
        }

        $tenantId = $this->currentTenantId();
        $hard = $this->ctx()->can('admin:data:destroy', 'data');

        try {
            $row = app(PartnerMasterService::class)->find($tenantId, $id);

            if ($hard) {
                app(PartnerMasterService::class)->delete($tenantId, $id);
            } else {
                app(PartnerMasterService::class)->update($tenantId, $id, ['status' => PartnerMasterService::STATUS_DISABLED]);
            }
        } catch (PartnerMasterException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(($hard ? __('Partner deleted: ') : __('Partner disabled: ')).$row->code);

        if ($this->editingId === $id) {
            $this->resetForm();
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = $this->currentTenantId();
        $filters = [];

        if (in_array($this->filterType, PartnerMasterService::TYPES, true)) {
            $filters['type'] = $this->filterType;
        }

        if (in_array($this->filterStatus, PartnerMasterService::STATUSES, true)) {
            $filters['status'] = $this->filterStatus;
        }

        $q = trim($this->filterQ);

        if ($q !== '') {
            $filters['q'] = $q;
        }

        $loadError = null;
        $total = 0;
        $totalPages = 1;
        $rows = [];

        try {
            $page = max(1, $this->page);
            $result = app(PartnerMasterService::class)->list($tenantId, $filters, $page, self::PAGE_SIZE);
            $total = $result['total'];
            $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
            if ($page > $totalPages) {
                $this->page = $totalPages;
                $result = app(PartnerMasterService::class)->list($tenantId, $filters, $totalPages, self::PAGE_SIZE);
                $total = $result['total'];
                $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
            }
            $raw = [];

            foreach ($result['items'] as $row) {
                $raw[] = [
                    'id' => (int) $row->id,
                    'code' => $row->code,
                    'type' => $row->type,
                    'name' => $row->name,
                    'category' => $row->category,
                    'contact_name' => $row->contact_name,
                    'contact_phone' => $row->contact_phone,
                    'contact_email' => $row->contact_email,
                    'status' => $row->status,
                    'updated_at' => $row->updated_at->format('Y-m-d H:i:s'),
                ];
            }

            $masked = $raw === [] ? [] : app(FieldMasker::class)->mask($this->user(), 'partner_master', $raw);

            foreach ($masked as $row) {
                if (is_array($row)) {
                    $rows[] = $row;
                }
            }
        } catch (Throwable) {
            $loadError = __('Failed to load partners.');
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $this->page,
            'totalPages' => $totalPages,
            'loadError' => $loadError,
            'canWrite' => $this->ctx()->can('admin:config:write', 'partner_master'),
        ];
    }

    private function resetForm(): void
    {
        $this->editingId = 0;
        $this->formCode = '';
        $this->formType = 'supplier';
        $this->formName = '';
        $this->formCategory = '';
        $this->formContactName = '';
        $this->formContactPhone = '';
        $this->formContactEmail = '';
        $this->formStatus = 'enabled';
        $this->maskedContacts = [];
    }
}
