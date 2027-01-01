<?php

namespace App\Filament\Pages;

use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B19 dictionary item maintenance for the selected tenant. Reads/writes reuse
 * DictionaryService so validation, reference/source protection and B12 audit
 * match the API; item_code is immutable when editing an existing item.
 */
class DictionaryAdmin extends AdminPage
{
    protected string $view = 'filament.pages.dictionary-admin';

    protected static ?string $slug = 'dictionaries';

    public function getTitle(): string|Htmlable
    {
        return __('Dictionary');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Dictionary');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 2;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'dictionary_item';

    #[Url]
    public string $dictCode = '';

    public bool $includeDisabled = false;

    public bool $editingExisting = false;

    public string $originalCode = '';

    public string $editItemCode = '';

    public string $editItemLabel = '';

    public string $editSort = '0';

    public string $editStatus = 'enabled';

    public function newItem(): void
    {
        $this->clearMessages();

        if (trim($this->dictCode) === '') {
            $this->fail(__('Please enter a dictionary code first.'));

            return;
        }

        $this->resetForm();
        $this->editItemCode = '';
        $this->editItemLabel = '';
        $this->editSort = '0';
        $this->editStatus = 'enabled';
        $this->notice = __('Switched to adding a dictionary item.');
    }

    public function editItem(string $itemCode): void
    {
        $this->clearMessages();
        $code = trim($this->dictCode);
        $tenantId = $this->currentTenantId();

        foreach (app(DictionaryService::class)->listItems($tenantId, $code, true) as $row) {
            if ($row->item_code !== $itemCode) {
                continue;
            }

            $this->editingExisting = true;
            $this->originalCode = $row->item_code;
            $this->editItemCode = $row->item_code;
            $this->editItemLabel = $row->item_label;
            $this->editSort = (string) $row->sort;
            $this->editStatus = $row->status;

            return;
        }

        $this->fail(__('Dictionary item not found.'));
    }

    public function saveItem(): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'dictionary_item')) {
            return;
        }

        $dictCode = trim($this->dictCode);
        $itemCode = $this->editingExisting ? $this->originalCode : trim($this->editItemCode);
        $sortRaw = trim($this->editSort);

        if ($dictCode === '') {
            $this->fail(__('Please enter a dictionary code first.'));

            return;
        }

        if ($sortRaw !== '' && preg_match('/^-?\d+$/', $sortRaw) !== 1) {
            $this->fail(__('Sort must be an integer.'));

            return;
        }

        if (! in_array($this->editStatus, [DictionaryService::STATUS_ENABLED, DictionaryService::STATUS_DISABLED], true)) {
            $this->fail(__('Status must be enabled or disabled.'));

            return;
        }

        try {
            app(DictionaryService::class)->upsertItem(
                $this->currentTenantId(),
                $dictCode,
                $itemCode,
                $this->editItemLabel,
                ['sort' => $sortRaw === '' ? 0 : (int) $sortRaw, 'status' => $this->editStatus],
            );
        } catch (DictionaryException $exception) {
            $this->fail($exception->getMessage());

            return;
        } catch (Throwable) {
            $this->fail(__('Failed to save dictionary item.'));

            return;
        }

        $this->notify(__('Dictionary item saved: ').$dictCode.'.'.$itemCode);
        $this->resetForm();
    }

    public function disableItem(string $itemCode): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'dictionary_item')) {
            return;
        }

        try {
            app(DictionaryService::class)->disableItem($this->currentTenantId(), trim($this->dictCode), $itemCode);
        } catch (DictionaryException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(__('Dictionary item disabled: ').$itemCode);
    }

    public function deleteItem(string $itemCode): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'dictionary_item')) {
            return;
        }

        $hard = $this->ctx()->can('admin:data:destroy', 'data');

        try {
            if ($hard) {
                app(DictionaryService::class)->deleteItem($this->currentTenantId(), trim($this->dictCode), $itemCode);
            } else {
                app(DictionaryService::class)->disableItem($this->currentTenantId(), trim($this->dictCode), $itemCode);
            }
        } catch (DictionaryException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(($hard ? __('Dictionary item deleted: ') : __('Dictionary item disabled: ')).$itemCode);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $dictCode = trim($this->dictCode);
        $items = [];

        if ($dictCode !== '') {
            foreach (app(DictionaryService::class)->listItems($this->currentTenantId(), $dictCode, $this->includeDisabled) as $row) {
                $items[] = [
                    'id' => (int) $row->id,
                    'dict_code' => $row->dict_code,
                    'item_code' => $row->item_code,
                    'item_label' => $row->item_label,
                    'sort' => (int) $row->sort,
                    'status' => $row->status,
                    'source' => $row->source,
                    'pack_id' => $row->pack_id,
                    'referenced_count' => (int) $row->referenced_count,
                ];
            }
        }

        return [
            'items' => $items,
            'canWrite' => $this->ctx()->can('admin:config:write', 'dictionary_item'),
        ];
    }

    private function resetForm(): void
    {
        $this->editingExisting = false;
        $this->originalCode = '';
        $this->editItemCode = '';
        $this->editItemLabel = '';
        $this->editSort = '0';
        $this->editStatus = 'enabled';
    }
}
