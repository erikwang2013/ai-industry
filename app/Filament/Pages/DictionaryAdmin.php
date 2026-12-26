<?php

namespace App\Filament\Pages;

use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Filament\Support\AdminPage;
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

    protected static ?string $title = '数据字典';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    protected static string|\UnitEnum|null $navigationGroup = '系统配置';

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
            $this->fail('请先填写字典编码。');

            return;
        }

        $this->resetForm();
        $this->editItemCode = '';
        $this->editItemLabel = '';
        $this->editSort = '0';
        $this->editStatus = 'enabled';
        $this->notice = '已切换到新增字典项。';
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

        $this->fail('字典项不存在。');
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
            $this->fail('请先填写字典编码。');

            return;
        }

        if ($sortRaw !== '' && preg_match('/^-?\d+$/', $sortRaw) !== 1) {
            $this->fail('排序必须为整数。');

            return;
        }

        if (! in_array($this->editStatus, [DictionaryService::STATUS_ENABLED, DictionaryService::STATUS_DISABLED], true)) {
            $this->fail('状态必须为 enabled 或 disabled。');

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
            $this->fail('保存字典项失败。');

            return;
        }

        $this->notify('字典项已保存：'.$dictCode.'.'.$itemCode);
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

        $this->notify('字典项已停用：'.$itemCode);
    }

    public function deleteItem(string $itemCode): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'dictionary_item')) {
            return;
        }

        try {
            app(DictionaryService::class)->deleteItem($this->currentTenantId(), trim($this->dictCode), $itemCode);
        } catch (DictionaryException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify('字典项已删除：'.$itemCode);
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
