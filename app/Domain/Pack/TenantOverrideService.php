<?php

namespace App\Domain\Pack;

use App\Models\TenantPackOverride;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Tenant override layer (B20 core.erik_tenant_pack_override): validated
 * non-destructive overrides (field/enum/form/automation/agent/dashboard) with
 * draft -> pending_approval -> effective -> rolled_back lifecycle.
 *
 * @phpstan-type OverrideConflict array{id: int, override_type: string, target_ref: string, status: string, reason: string, blocking: bool}
 */
final class TenantOverrideService
{
    public function __construct(
        private readonly TenantOverrideSupport $support,
        private readonly TenantOverrideEffects $effects,
        private readonly TenantOverrideMergeService $merge,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $tenantId, array $input, ?int $actorId = null): TenantPackOverride
    {
        $type = is_string($input['override_type'] ?? null) ? trim($input['override_type']) : '';
        $targetRef = is_string($input['target_ref'] ?? null) ? trim($input['target_ref']) : '';
        $payload = $input['override_json'] ?? null;
        if (! is_array($payload)) {
            throw $this->support->forbidden(['override_json must be a non-empty object.']);
        }

        return DB::transaction(function () use ($tenantId, $type, $targetRef, $payload, $actorId): TenantPackOverride {
            ['binding' => $binding, 'manifest' => $manifest] = $this->support->bindingContext($tenantId, true);
            $this->support->validateOrFail($type, $targetRef, $payload, $binding, $manifest, true);

            // Serialize concurrent creates for the same target so the duplicate
            // check and max(version)+1 cannot race into duplicate versions.
            DB::selectOne(
                'select pg_advisory_xact_lock(hashtext(?)::bigint)',
                ["pack_override:{$tenantId}:{$binding->pack_id}:{$type}:{$targetRef}"],
            );

            $duplicate = TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('override_type', $type)
                ->where('target_ref', $targetRef)
                ->whereIn('status', ['draft', 'pending_approval'])
                ->lockForUpdate()
                ->first();
            if ($duplicate instanceof TenantPackOverride) {
                throw new PackInstallException(
                    PackInstallException::PACK_OVERRIDE_CONFLICT,
                    "An active draft or pending override already exists for [{$type}:{$targetRef}].",
                    409,
                );
            }

            $version = (int) TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('override_type', $type)
                ->where('target_ref', $targetRef)
                ->max('version') + 1;

            $row = TenantPackOverride::create([
                'tenant_id' => $tenantId,
                'pack_id' => $binding->pack_id,
                'override_type' => $type,
                'target_ref' => $targetRef,
                'override_json' => $payload,
                'version' => $version,
                'status' => 'draft',
                'approved_by' => null,
                'effective_at' => null,
            ]);
            $this->support->audit('pack.override.create', $row, null, $this->serialize($row), $binding, $tenantId, $actorId);

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(int $tenantId, int $overrideId, array $input, ?int $actorId = null): TenantPackOverride
    {
        return DB::transaction(function () use ($tenantId, $overrideId, $input, $actorId): TenantPackOverride {
            ['binding' => $binding, 'manifest' => $manifest] = $this->support->bindingContext($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['draft', 'pending_approval'], 'edited');
            $payload = $input['override_json'] ?? $row->override_json;
            if (! is_array($payload)) {
                throw $this->support->forbidden(['override_json must be a non-empty object.']);
            }
            $this->support->validateOrFail($row->override_type, $row->target_ref, $payload, $binding, $manifest, true);

            $before = $this->serialize($row);
            $row->override_json = $payload;
            $row->status = 'draft';
            $row->approved_by = null;
            $row->effective_at = null;
            $row->save();
            $this->support->audit('pack.override.update', $row, $before, $this->serialize($row), $binding, $tenantId, $actorId);

            return $row;
        });
    }

    public function submit(int $tenantId, int $overrideId, ?int $actorId = null): TenantPackOverride
    {
        return DB::transaction(function () use ($tenantId, $overrideId, $actorId): TenantPackOverride {
            ['binding' => $binding, 'manifest' => $manifest] = $this->support->bindingContext($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['draft'], 'submitted');
            $payload = $row->override_json;
            $this->support->validateOrFail($row->override_type, $row->target_ref, $payload, $binding, $manifest, true);

            $before = $this->serialize($row);
            $row->status = 'pending_approval';
            $row->save();
            $this->support->audit('pack.override.submit', $row, $before, $this->serialize($row), $binding, $tenantId, $actorId);

            return $row;
        });
    }

    public function approve(int $tenantId, int $overrideId, ?int $actorId = null): TenantPackOverride
    {
        return DB::transaction(function () use ($tenantId, $overrideId, $actorId): TenantPackOverride {
            ['binding' => $binding, 'manifest' => $manifest] = $this->support->bindingContext($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['pending_approval'], 'approved');
            $payload = $row->override_json;
            $this->support->validateOrFail($row->override_type, $row->target_ref, $payload, $binding, $manifest, true);
            $this->support->assertEnumItemsAvailable($tenantId, $row);

            $before = $this->serialize($row);
            $previous = TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('override_type', $row->override_type)
                ->where('target_ref', $row->target_ref)
                ->where('status', 'effective')
                ->where('id', '!=', $row->id)
                ->lockForUpdate()
                ->get();
            foreach ($previous as $old) {
                $old->status = 'rolled_back';
                $old->save();
            }

            $row->status = 'effective';
            $row->approved_by = $actorId;
            $row->effective_at = Carbon::now();
            $row->save();
            $this->effects->apply($row, $binding, $manifest);
            $this->support->audit('pack.override.approve', $row, $before, $this->serialize($row), $binding, $tenantId, $actorId);

            return $row;
        });
    }

    public function reject(int $tenantId, int $overrideId, ?int $actorId = null): TenantPackOverride
    {
        return DB::transaction(function () use ($tenantId, $overrideId, $actorId): TenantPackOverride {
            $binding = $this->support->binding($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['pending_approval'], 'rejected');

            $before = $this->serialize($row);
            $row->status = 'draft';
            $row->approved_by = null;
            $row->effective_at = null;
            $row->save();
            $this->support->audit('pack.override.reject', $row, $before, $this->serialize($row), $binding, $tenantId, $actorId);

            return $row;
        });
    }

    public function deleteDraft(int $tenantId, int $overrideId, ?int $actorId = null): void
    {
        DB::transaction(function () use ($tenantId, $overrideId, $actorId): void {
            $binding = $this->support->binding($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['draft'], 'deleted');
            $before = $this->serialize($row);
            $id = $row->id;
            $row->delete();
            $payload = ['id' => $id, 'tenant_id' => $tenantId];
            $this->support->auditRaw('pack.override.delete', (string) $id, $before, $payload, $binding, $tenantId, $actorId);
        });
    }

    /**
     * @return array{override: TenantPackOverride, restored_override_id: int|null}
     */
    public function rollback(int $tenantId, int $overrideId, ?int $actorId = null): array
    {
        return DB::transaction(function () use ($tenantId, $overrideId, $actorId): array {
            ['binding' => $binding, 'manifest' => $manifest] = $this->support->bindingContext($tenantId, true);
            $row = $this->support->lockedOverride($tenantId, $overrideId);
            $this->support->assertStatus($row, ['effective'], 'rolled back');

            $before = $this->serialize($row);
            $this->effects->revert($row, $binding, $manifest);
            $row->status = 'rolled_back';
            $row->effective_at = null;
            $row->save();

            $restoredId = null;
            $previous = TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('override_type', $row->override_type)
                ->where('target_ref', $row->target_ref)
                ->where('version', '<', $row->version)
                ->where('status', 'rolled_back')
                ->where('id', '!=', $row->id)
                ->orderByDesc('version')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
            if ($previous instanceof TenantPackOverride) {
                $previous->status = 'effective';
                $previous->effective_at = Carbon::now();
                $previous->save();
                $this->effects->apply($previous, $binding, $manifest);
                $restoredId = (int) $previous->id;
            }

            $after = $this->serialize($row) + ['restored_override_id' => $restoredId];
            $this->support->audit('pack.override.rollback', $row, $before, $after, $binding, $tenantId, $actorId);

            return ['override' => $row->refresh(), 'restored_override_id' => $restoredId];
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, ?string $type = null, ?string $status = null): array
    {
        $query = TenantPackOverride::query()->where('tenant_id', $tenantId);
        if ($type !== null && $type !== '') {
            $query->where('override_type', $type);
        }
        if ($status !== null && $status !== '') {
            $query->where('status', $status);
        }

        return $query->orderByDesc('id')->get()
            ->map(fn (TenantPackOverride $row): array => $this->serialize($row))
            ->all();
    }

    public function find(int $tenantId, int $overrideId): TenantPackOverride
    {
        $row = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($overrideId)
            ->first();
        if (! $row instanceof TenantPackOverride) {
            throw new PackInstallException(
                PackInstallException::PACK_OVERRIDE_NOT_FOUND,
                "Tenant override [{$overrideId}] was not found.",
                404,
            );
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(TenantPackOverride $row): array
    {
        return [
            'id' => $row->id,
            'tenant_id' => $row->tenant_id,
            'pack_id' => $row->pack_id,
            'override_type' => $row->override_type,
            'target_ref' => $row->target_ref,
            'override_json' => $row->override_json,
            'version' => $row->version,
            'status' => $row->status,
            'approved_by' => $row->approved_by,
            'effective_at' => $row->effective_at?->toIso8601String(),
            'created_at' => $row->created_at->toIso8601String(),
            'updated_at' => $row->updated_at->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $baseBody
     * @return array<string, mixed>
     */
    public function effectiveDefinition(int $tenantId, string $defType, string $code, array $baseBody, ?string $packId = null): array
    {
        return $this->merge->effectiveDefinition($tenantId, $defType, $code, $baseBody, $packId);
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
        return $this->merge->incompatibleOverrides($tenantId, $packId, $targetManifest, $statuses);
    }

    /**
     * @return array{checked: int, compatible: bool, incompatible: list<OverrideConflict>, warnings: list<OverrideConflict>}
     */
    public function checkCompatibility(int $tenantId, string $packId, PackManifest $targetManifest): array
    {
        return $this->merge->checkCompatibility($tenantId, $packId, $targetManifest);
    }
}
