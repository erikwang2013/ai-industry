<?php

namespace App\Domain\Config;

use App\Domain\Audit\OperationLogger;
use App\Models\DictionaryItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * B19 dictionary items: tenant-scoped list/upsert/disable/delete with format
 * validation, reference/source protection and B12 audit in the same transaction.
 */
class DictionaryService
{
    public const STATUS_ENABLED = 'enabled';

    public const STATUS_DISABLED = 'disabled';

    public const SOURCE_BASE = 'base';

    public const SOURCE_PACK = 'pack';

    public const SOURCE_TENANT_OVERRIDE = 'tenant_override';

    private const DICT_CODE_PATTERN = '/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/';

    private const ITEM_CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/';

    private const PACK_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    public function __construct(private readonly OperationLogger $logger) {}

    /**
     * @return array<int, DictionaryItem>
     */
    public function listItems(int $tenantId, string $dictCode, bool $includeDisabled = false): array
    {
        $query = DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('dict_code', $dictCode);

        if (! $includeDisabled) {
            $query->where('status', self::STATUS_ENABLED);
        }

        return $query->orderBy('sort')->orderBy('item_code')->get()->all();
    }

    /**
     * Create or update a dictionary item keyed by (tenant_id, dict_code, item_code).
     * Existing rows keep their item_code; omitted options preserve current values.
     *
     * @param  array<string, mixed>  $options  sort, status, source, packId (or pack_id)
     *
     * @throws DictionaryException
     * @throws QueryException
     */
    public function upsertItem(int $tenantId, string $dictCode, string $itemCode, string $itemLabel, array $options = []): DictionaryItem
    {
        if (preg_match(self::DICT_CODE_PATTERN, $dictCode) !== 1) {
            throw new DictionaryException(DictionaryException::INVALID, "Dictionary code [{$dictCode}] is invalid (max 64 chars, letters/digits/._-).");
        }

        if (preg_match(self::ITEM_CODE_PATTERN, $itemCode) !== 1) {
            throw new DictionaryException(DictionaryException::INVALID, "Dictionary item code [{$itemCode}] is invalid (max 64 chars, letters/digits/._-).");
        }

        $label = trim($itemLabel);

        if ($label === '' || mb_strlen($label) > 128) {
            throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item label must be 1..128 characters.');
        }

        foreach (array_keys($options) as $option) {
            if (! in_array($option, ['sort', 'status', 'source', 'packId', 'pack_id'], true)) {
                throw new DictionaryException(DictionaryException::INVALID, "Unknown dictionary option [{$option}].");
            }
        }

        if (array_key_exists('sort', $options) && ! is_int($options['sort'])) {
            throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item sort must be an integer.');
        }

        if (array_key_exists('status', $options) && ! in_array($options['status'], [self::STATUS_ENABLED, self::STATUS_DISABLED], true)) {
            throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item status must be enabled or disabled.');
        }

        if (array_key_exists('source', $options) && ! in_array($options['source'], [self::SOURCE_BASE, self::SOURCE_PACK, self::SOURCE_TENANT_OVERRIDE], true)) {
            throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item source must be base, pack or tenant_override.');
        }

        $packProvided = array_key_exists('packId', $options) || array_key_exists('pack_id', $options);

        if ($packProvided) {
            $providedPack = array_key_exists('packId', $options) ? $options['packId'] : $options['pack_id'];

            if ($providedPack !== null && (! is_string($providedPack) || preg_match(self::PACK_ID_PATTERN, $providedPack) !== 1)) {
                throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item pack_id must be a valid pack identifier.');
            }
        }

        return DB::transaction(function () use ($tenantId, $dictCode, $itemCode, $label, $options, $packProvided): DictionaryItem {
            $existing = DictionaryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('dict_code', $dictCode)
                ->where('item_code', $itemCode)
                ->lockForUpdate()
                ->first();

            $source = array_key_exists('source', $options)
                ? $options['source']
                : ($existing === null ? self::SOURCE_TENANT_OVERRIDE : $existing->source);

            if (! is_string($source)) {
                throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item source must be base, pack or tenant_override.');
            }

            $packId = $packProvided
                ? ($options['packId'] ?? $options['pack_id'] ?? null)
                : $existing?->pack_id;

            if ($packId === '') {
                $packId = null;
            }

            if ($packId !== null && ! is_string($packId)) {
                throw new DictionaryException(DictionaryException::INVALID, 'Dictionary item pack_id must be a valid pack identifier.');
            }

            if ($source === self::SOURCE_PACK && $packId === null) {
                throw new DictionaryException(DictionaryException::INVALID, 'Pack-sourced dictionary items require packId.');
            }

            $before = $existing === null ? null : $this->snapshot($existing);
            $row = $existing ?? new DictionaryItem;
            $row->fill([
                'tenant_id' => $tenantId,
                'dict_code' => $dictCode,
                'item_code' => $itemCode,
                'item_label' => $label,
                'sort' => array_key_exists('sort', $options) ? $options['sort'] : ($existing->sort ?? 0),
                'status' => array_key_exists('status', $options)
                    ? $options['status']
                    : ($existing->status ?? self::STATUS_ENABLED),
                'source' => $source,
                'pack_id' => $packId,
                'referenced_count' => $existing->referenced_count ?? 0,
            ]);
            $row->save();

            $overrides = ['tenant_id' => $tenantId];

            if ($packId !== null) {
                $overrides['pack_id'] = $packId;
            }

            $this->logger->log(
                action: 'dictionary.upsert',
                objectType: 'dictionary_item',
                objectId: (string) $row->id,
                before: $before,
                after: $this->snapshot($row),
                overrides: $overrides,
            );

            return $row;
        });
    }

    /**
     * Disable an item (allowed for base/pack and referenced items).
     *
     * @throws DictionaryException
     * @throws QueryException
     */
    public function disableItem(int $tenantId, string $dictCode, string $itemCode): DictionaryItem
    {
        return DB::transaction(function () use ($tenantId, $dictCode, $itemCode): DictionaryItem {
            $item = $this->findLocked($tenantId, $dictCode, $itemCode);
            $before = $this->snapshot($item);
            $item->status = self::STATUS_DISABLED;
            $item->save();

            $this->logger->log(
                action: 'dictionary.disable',
                objectType: 'dictionary_item',
                objectId: (string) $item->id,
                before: $before,
                after: $this->snapshot($item),
                overrides: ['tenant_id' => $tenantId],
            );

            return $item;
        });
    }

    /**
     * Delete only unreferenced tenant_override items; base/pack and referenced
     * items must be disabled instead.
     *
     * @throws DictionaryException
     * @throws QueryException
     */
    public function deleteItem(int $tenantId, string $dictCode, string $itemCode): void
    {
        DB::transaction(function () use ($tenantId, $dictCode, $itemCode): void {
            $item = $this->findLocked($tenantId, $dictCode, $itemCode);

            if ($item->referenced_count > 0) {
                throw new DictionaryException(
                    DictionaryException::ITEM_REFERENCED,
                    "Dictionary item [{$dictCode}.{$itemCode}] is referenced ({$item->referenced_count}) and cannot be deleted; disable it instead.",
                );
            }

            if (in_array($item->source, [self::SOURCE_BASE, self::SOURCE_PACK], true)) {
                throw new DictionaryException(
                    DictionaryException::ITEM_PROTECTED,
                    "Dictionary item [{$dictCode}.{$itemCode}] from source [{$item->source}] cannot be deleted; disable it instead.",
                );
            }

            $before = $this->snapshot($item);
            $item->delete();

            $this->logger->log(
                action: 'dictionary.delete',
                objectType: 'dictionary_item',
                objectId: (string) $item->id,
                before: $before,
                after: null,
                overrides: ['tenant_id' => $tenantId],
            );
        });
    }

    /**
     * @throws DictionaryException
     */
    private function findLocked(int $tenantId, string $dictCode, string $itemCode): DictionaryItem
    {
        $item = DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('dict_code', $dictCode)
            ->where('item_code', $itemCode)
            ->lockForUpdate()
            ->first();

        if ($item === null) {
            throw new DictionaryException(
                DictionaryException::ITEM_NOT_FOUND,
                "Dictionary item [{$dictCode}.{$itemCode}] was not found for tenant [{$tenantId}].",
            );
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(DictionaryItem $item): array
    {
        return [
            'id' => $item->id,
            'tenant_id' => $item->tenant_id,
            'dict_code' => $item->dict_code,
            'item_code' => $item->item_code,
            'item_label' => $item->item_label,
            'sort' => $item->sort,
            'status' => $item->status,
            'source' => $item->source,
            'pack_id' => $item->pack_id,
            'referenced_count' => $item->referenced_count,
        ];
    }
}
