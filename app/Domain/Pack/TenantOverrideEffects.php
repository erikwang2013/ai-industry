<?php

namespace App\Domain\Pack;

use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Models\DictionaryItem;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;

/**
 * Applies and reverts dictionary-side effects of effective enum overrides
 * (added items and relabelled existing items).
 */
final class TenantOverrideEffects
{
    public function __construct(private readonly DictionaryService $dictionaries) {}

    public function apply(TenantPackOverride $override, TenantPackBinding $binding, PackManifest $manifest): void
    {
        if ($override->override_type !== 'enum') {
            return;
        }

        $payload = $override->override_json;
        $dictCode = (string) $override->target_ref;
        $tenantId = (int) $override->tenant_id;
        $packId = (string) $binding->pack_id;

        foreach ($this->addItems($payload) as $item) {
            $options = [
                'status' => DictionaryService::STATUS_ENABLED,
                'source' => DictionaryService::SOURCE_TENANT_OVERRIDE,
                'packId' => $packId,
            ];
            if (is_int($item['sort'] ?? null)) {
                $options['sort'] = $item['sort'];
            }
            $this->dictionaries->upsertItem(
                $tenantId,
                $dictCode,
                (string) $item['code'],
                (string) $item['label'],
                $options,
            );
        }

        $labels = $payload['labels'] ?? null;
        if (is_array($labels)) {
            foreach ($labels as $itemCode => $label) {
                if (is_string($itemCode) && is_string($label)) {
                    $this->dictionaries->upsertItem($tenantId, $dictCode, $itemCode, $label, ['packId' => $packId]);
                }
            }
        }
    }

    public function revert(TenantPackOverride $override, TenantPackBinding $binding, PackManifest $manifest): void
    {
        if ($override->override_type !== 'enum') {
            return;
        }

        $payload = $override->override_json;
        $dictCode = (string) $override->target_ref;
        $tenantId = (int) $override->tenant_id;

        foreach ($this->addItems($payload) as $item) {
            $code = (string) $item['code'];
            $existing = DictionaryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('dict_code', $dictCode)
                ->where('item_code', $code)
                ->where('source', DictionaryService::SOURCE_TENANT_OVERRIDE)
                ->first();

            if (! $existing instanceof DictionaryItem) {
                continue;
            }

            try {
                if ($existing->referenced_count > 0) {
                    $this->dictionaries->disableItem($tenantId, $dictCode, $code);
                } else {
                    $this->dictionaries->deleteItem($tenantId, $dictCode, $code);
                }
            } catch (DictionaryException) {
                try {
                    $this->dictionaries->disableItem($tenantId, $dictCode, $code);
                } catch (DictionaryException) {
                    // Item already removed; nothing left to revert.
                }
            }
        }

        $labels = $payload['labels'] ?? null;
        if (is_array($labels)) {
            foreach ($labels as $itemCode => $label) {
                if (! is_string($itemCode)) {
                    continue;
                }
                $baseLabel = $this->manifestLabel($manifest, $dictCode, $itemCode);
                $exists = DictionaryItem::query()
                    ->where('tenant_id', $tenantId)
                    ->where('dict_code', $dictCode)
                    ->where('item_code', $itemCode)
                    ->exists();
                if ($baseLabel !== null && $exists) {
                    $this->dictionaries->upsertItem($tenantId, $dictCode, $itemCode, $baseLabel, ['packId' => (string) $binding->pack_id]);
                }
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function addItems(array $payload): array
    {
        $items = $payload['add_items'] ?? [];

        if (! is_array($items)) {
            return [];
        }

        $out = [];

        foreach ($items as $item) {
            if (is_array($item) && is_string($item['code'] ?? null) && is_string($item['label'] ?? null)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    private function manifestLabel(PackManifest $manifest, string $dictCode, string $itemCode): ?string
    {
        foreach ($manifest->dictionaries() as $dictionary) {
            if (($dictionary['code'] ?? null) !== $dictCode) {
                continue;
            }
            $items = $dictionary['items'] ?? [];
            if (is_array($items)) {
                foreach ($items as $item) {
                    if (is_array($item) && ($item['code'] ?? null) === $itemCode && is_string($item['label'] ?? null)) {
                        return $item['label'];
                    }
                }
            }
        }

        return null;
    }
}
