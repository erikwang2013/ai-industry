<?php

namespace App\Filament\Pages;

use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Domain\Llm\LlmConfigService;
use App\Filament\Support\AdminPage;
use App\Filament\Support\ConfigValueMasker;
use App\Models\SysConfig;
use Illuminate\Contracts\Support\Htmlable;
use JsonException;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B14 system configuration list/edit. Writes go through ConfigService so
 * validation, versioning and B12 audit stay identical to the API; llm.* keys
 * are never edited here (read-only summary from LlmConfigService).
 */
class SystemConfig extends AdminPage
{
    protected string $view = 'filament.pages.system-config';

    protected static ?string $slug = 'system-config';

    public function getTitle(): string|Htmlable
    {
        return __('System Parameters');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('System Parameters');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 1;

    protected static string $requiredPermission = 'admin:config:read';

    protected static string $permissionResource = 'config';

    #[Url]
    public string $prefix = '';

    #[Url]
    public string $scope = '';

    #[Url]
    public string $packId = '';

    public ?int $editingId = null;

    public string $editKey = '';

    public string $editScope = 'tenant';

    public string $editPackId = '';

    public string $editValue = '';

    public string $editDescription = '';

    public string $editEffectiveAt = '';

    public function newConfig(): void
    {
        $this->clearMessages();
        $this->resetForm();
    }

    public function selectRow(int $id): void
    {
        $this->clearMessages();
        $row = SysConfig::query()
            ->where('tenant_id', $this->currentTenantId())
            ->whereKey($id)
            ->first();

        if (! $row instanceof SysConfig) {
            $this->fail(__('System parameter not found.'));

            return;
        }

        if (str_starts_with($row->config_key, 'llm.')) {
            $this->fail(__('Manage LLM configuration through the LLM configuration API.'));

            return;
        }

        $masked = app(ConfigValueMasker::class)->mask($row->config_key, $row->value_json);
        $this->editingId = (int) $row->id;
        $this->editKey = $row->config_key;
        $this->editScope = $row->scope;
        $this->editPackId = (string) ($row->pack_id ?? '');
        $this->editValue = json_encode($masked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: 'null';
        $this->editDescription = (string) ($row->description ?? '');
        $this->editEffectiveAt = $row->effective_at?->format('Y-m-d H:i:s') ?? '';
    }

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->prefix = '';
        $this->scope = '';
        $this->packId = '';
    }

    public function save(): void
    {
        $this->clearMessages();

        if (! $this->ensurePermission('admin:config:write', 'config')) {
            return;
        }

        $tenantId = $this->currentTenantId();
        $key = trim($this->editKey);
        $scope = $this->editScope;
        $packId = trim($this->editPackId);

        if ($this->editingId !== null) {
            $existing = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($this->editingId)
                ->first();

            if (! $existing instanceof SysConfig) {
                $this->fail(__('System parameter not found.'));

                return;
            }

            $key = $existing->config_key;
            $scope = $existing->scope;
            $packId = (string) ($existing->pack_id ?? '');
        }

        if (str_starts_with($key, 'llm.')) {
            $this->fail(__('Manage LLM configuration through the LLM configuration API.'));

            return;
        }

        if ($key === '') {
            $this->fail(__('Parameter key cannot be empty.'));

            return;
        }

        $raw = trim($this->editValue);

        if ($raw === '') {
            $this->fail(__('Parameter value cannot be empty.'));

            return;
        }

        if (str_contains($raw, '[REDACTED]')) {
            $this->fail(__('The value contains masked fields; please enter the complete new value.'));

            return;
        }

        try {
            $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->fail(__('Parameter value must be valid JSON (number, string, object or array).'));

            return;
        }

        $description = trim($this->editDescription);
        $effectiveAt = trim($this->editEffectiveAt);

        try {
            app(ConfigService::class)->set(
                $tenantId,
                $scope,
                $packId === '' ? null : $packId,
                $key,
                $value,
                (int) $this->user()->id,
                $description === '' ? null : $description,
                $effectiveAt === '' ? null : $effectiveAt,
            );
        } catch (ConfigValidationException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify(__('System parameter saved: ').$key);
        $this->resetForm();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = $this->currentTenantId();
        $masker = app(ConfigValueMasker::class);
        $query = SysConfig::query()->where('tenant_id', $tenantId);
        $scope = in_array($this->scope, ['tenant', 'pack'], true) ? $this->scope : '';
        $packId = trim($this->packId);
        $prefix = trim($this->prefix);

        if ($scope !== '') {
            $query->where('scope', $scope);
        }

        if ($packId !== '') {
            $query->where('pack_id', $packId);
        }

        if ($prefix !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
            $query->where('config_key', 'like', $escaped.'%');
        }

        $total = (clone $query)->count();
        $rows = [];

        foreach ($query->orderBy('config_key')->orderBy('scope')->orderBy('pack_id')->orderBy('id')->limit(100)->get() as $row) {
            $masked = $masker->mask($row->config_key, $row->value_json);
            $rows[] = [
                'id' => (int) $row->id,
                'key' => $row->config_key,
                'scope' => $row->scope,
                'pack_id' => $row->pack_id,
                'value' => $this->displayValue($masked),
                'description' => $row->description,
                'version' => (int) $row->version,
                'effective_at' => $row->effective_at?->format('Y-m-d H:i:s'),
                'updated_at' => $row->updated_at->format('Y-m-d H:i:s'),
                'is_llm' => str_starts_with($row->config_key, 'llm.'),
            ];
        }

        $llm = null;

        try {
            $llm = app(LlmConfigService::class)->getConfig($tenantId);
        } catch (Throwable) {
            $llm = null;
        }

        return [
            'rows' => $rows,
            'total' => $total,
            'llm' => $llm,
            'canWrite' => $this->ctx()->can('admin:config:write', 'config'),
        ];
    }

    private function displayValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->editKey = '';
        $this->editScope = 'tenant';
        $this->editPackId = '';
        $this->editValue = '';
        $this->editDescription = '';
        $this->editEffectiveAt = '';
    }
}
