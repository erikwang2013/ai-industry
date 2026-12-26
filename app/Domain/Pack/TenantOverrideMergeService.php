<?php

namespace App\Domain\Pack;

use App\Models\TenantPackOverride;
use Illuminate\Support\Carbon;

/**
 * Reads effective tenant overrides, merges them into base definitions and
 * checks pending/effective overrides against a target manifest.
 *
 * @phpstan-type OverrideConflict array{id: int, override_type: string, target_ref: string, status: string, reason: string, blocking: bool}
 */
final class TenantOverrideMergeService
{
    public function __construct(
        private readonly TenantOverrideValidator $validator,
    ) {}

    /**
     * Merge effective overrides into a base definition body (array_replace,
     * later versions win). Forms also receive entity field overrides under
     * "field_overrides".
     *
     * @param  array<string, mixed>  $baseBody
     * @return array<string, mixed>
     */
    public function effectiveDefinition(int $tenantId, string $defType, string $code, array $baseBody, ?string $packId = null): array
    {
        $query = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->where('override_type', $defType)
            ->where('status', 'effective')
            ->where(function ($inner): void {
                $inner->whereNull('effective_at')->orWhere('effective_at', '<=', Carbon::now());
            })
            ->where(function ($inner) use ($code): void {
                $inner->where('target_ref', $code)->orWhere('target_ref', 'like', $code.'.%');
            });
        if ($packId !== null && $packId !== '') {
            $query->where('pack_id', $packId);
        }

        $merged = $baseBody;
        foreach ($query->orderBy('version')->orderBy('id')->get() as $row) {
            $merged = array_replace($merged, $row->override_json);
        }

        if ($defType === 'form' && is_string($baseBody['entity'] ?? null) && $baseBody['entity'] !== '') {
            $fieldQuery = TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('override_type', 'field')
                ->where('status', 'effective')
                ->where('target_ref', 'like', $baseBody['entity'].'.%');
            if ($packId !== null && $packId !== '') {
                $fieldQuery->where('pack_id', $packId);
            }
            $fieldOverrides = [];
            foreach ($fieldQuery->orderBy('version')->orderBy('id')->get() as $row) {
                $fieldKey = substr((string) $row->target_ref, strlen($baseBody['entity']) + 1);
                if ($fieldKey === '') {
                    continue;
                }
                $existing = is_array($fieldOverrides[$fieldKey] ?? null) ? $fieldOverrides[$fieldKey] : [];
                $fieldOverrides[$fieldKey] = array_replace($existing, $row->override_json);
            }
            if ($fieldOverrides !== []) {
                $merged['field_overrides'] = $fieldOverrides;
            }
        }

        return $merged;
    }

    /**
     * @param  list<string>  $statuses
     * @return list<OverrideConflict>
     */
    public function incompatibleOverrides(
        int $tenantId,
        string $packId,
        PackManifest $targetManifest,
        array $statuses = ['draft', 'pending_approval', 'effective'],
    ): array {
        $rows = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->whereIn('status', $statuses)
            ->orderBy('id')
            ->get();
        $out = [];

        foreach ($rows as $row) {
            $payload = $row->override_json;
            $issues = $this->validator->validate((string) $row->override_type, (string) $row->target_ref, $payload, $targetManifest);
            if ($issues === []) {
                continue;
            }
            $out[] = [
                'id' => (int) $row->id,
                'override_type' => (string) $row->override_type,
                'target_ref' => (string) $row->target_ref,
                'status' => (string) $row->status,
                'reason' => implode(' ', $issues),
                'blocking' => in_array($row->status, ['pending_approval', 'effective'], true),
            ];
        }

        return $out;
    }

    /**
     * @return array{checked: int, compatible: bool, incompatible: list<OverrideConflict>, warnings: list<OverrideConflict>}
     */
    public function checkCompatibility(int $tenantId, string $packId, PackManifest $targetManifest): array
    {
        $checked = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->whereIn('status', ['draft', 'pending_approval', 'effective'])
            ->count();
        $problems = $this->incompatibleOverrides($tenantId, $packId, $targetManifest);
        $incompatible = [];
        $warnings = [];

        foreach ($problems as $problem) {
            if ($problem['blocking']) {
                $incompatible[] = $problem;
            } else {
                $warnings[] = $problem;
            }
        }

        return [
            'checked' => $checked,
            'compatible' => $incompatible === [],
            'incompatible' => $incompatible,
            'warnings' => $warnings,
        ];
    }
}
