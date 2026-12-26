<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\DictionaryService;
use App\Domain\Tenancy\SchemaManager;
use App\Models\DictionaryItem;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Safe, audited repair of pack drift. Only missing/mismatched indexes,
 * missing constraints and pack metadata (assets/definitions/roles/dictionaries/
 * coding rules/binding checksum) are restored from the installed manifest;
 * business data is never deleted or rewritten and destructive repairs are
 * refused for manual review.
 *
 * @phpstan-import-type RepairContext from PackRepairPlanner
 */
final class PackRepairService
{
    public function __construct(
        private readonly PackDriftService $drift,
        private readonly PackRepairPlanner $planner,
        private readonly DdlGenerator $ddl,
        private readonly SchemaManager $schemas,
        private readonly PackInstallMetadataWriter $metadata,
        private readonly DictionaryService $dictionaries,
        private readonly TenantOverrideEffects $effects,
        private readonly PackInstallSupport $support,
        private readonly OperationLogger $logger,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function repair(int $tenantId, bool $dryRun = true, ?int $actorId = null): array
    {
        if (! SysTenant::query()->whereKey($tenantId)->exists()) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }

        if ($dryRun) {
            $before = $this->drift->check($tenantId);
            $plan = $this->planner->plan($before['drifts'], $this->loadContext($tenantId));

            return [
                'dry_run' => true,
                'ok' => $before['ok'],
                'tenant_id' => $tenantId,
                'pack_id' => $before['pack_id'],
                'pack_version' => $before['pack_version'],
                'actions' => $plan['actions'],
                'applied' => [],
                'refused' => $plan['refused'],
                'before' => $before,
                'after' => null,
                'checked_at' => Carbon::now()->toIso8601String(),
            ];
        }

        return DB::transaction(function () use ($tenantId, $actorId): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_repair:'.$tenantId]);
            $before = $this->drift->check($tenantId);
            $context = $this->loadContext($tenantId);
            $plan = $this->planner->plan($before['drifts'], $context);
            $applied = [];

            if ($context !== null) {
                foreach ($plan['actions'] as $action) {
                    $type = (string) $action['type'];
                    $entry = ['type' => $type];
                    if (is_string($action['name'] ?? null)) {
                        $entry['name'] = $action['name'];
                        $entry['table'] = $action['table'] ?? null;
                    }
                    try {
                        if ($type === 'restore_metadata') {
                            $this->restoreMetadata($tenantId, $context, $actorId);
                        } else {
                            $this->executeStatementAction($action);
                        }
                        $entry['status'] = 'applied';
                    } catch (Throwable $error) {
                        $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;
                        $entry['status'] = 'failed';
                        $entry['detail'] = (string) $this->paths->redact($message);
                    }
                    $applied[] = $entry;
                }
            }

            $after = $this->drift->check($tenantId);
            $ok = $after['ok'] === true;
            $overrides = ['tenant_id' => $tenantId];
            if (is_string($before['pack_id'] ?? null)) {
                $overrides['pack_id'] = $before['pack_id'];
            }
            if (is_string($before['pack_version'] ?? null)) {
                $overrides['pack_version'] = $before['pack_version'];
            }
            if ($actorId !== null && $actorId > 0) {
                $overrides['actor_type'] = 'human';
                $overrides['actor_id'] = $actorId;
            }

            $this->logger->log(
                action: 'pack.repair',
                objectType: 'sys_tenant',
                objectId: (string) $tenantId,
                before: [
                    'ok' => $before['ok'],
                    'severity' => $before['severity'],
                    'drift_count' => count($before['drifts']),
                ],
                after: [
                    'dry_run' => false,
                    'ok' => $ok,
                    'severity' => $after['severity'],
                    'drift_count' => count($after['drifts']),
                    'applied' => $applied,
                    'refused_count' => count($plan['refused']),
                ],
                result: $ok ? 'success' : 'error',
                reason: $ok ? null : 'drift_remaining',
                overrides: $overrides,
            );

            return [
                'dry_run' => false,
                'ok' => $ok,
                'tenant_id' => $tenantId,
                'pack_id' => $before['pack_id'],
                'pack_version' => $before['pack_version'],
                'actions' => $plan['actions'],
                'applied' => $applied,
                'refused' => $plan['refused'],
                'before' => $before,
                'after' => $after,
                'checked_at' => Carbon::now()->toIso8601String(),
            ];
        });
    }

    /**
     * @return array{binding: TenantPackBinding, registry: PackRegistry, manifest: PackManifest, schema: string, plan: DdlPlan, indexes: array<string, array{statement: string, table: string}>, constraints: array<string, array{statement: string, table: string}>}|null
     */
    private function loadContext(int $tenantId): ?array
    {
        $binding = TenantPackBinding::query()->where('tenant_id', $tenantId)->orderByDesc('id')->first();
        if (! $binding instanceof TenantPackBinding
            || ! in_array($binding->binding_status, ['installing', 'active', 'frozen'], true)) {
            return null;
        }
        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();
        if (! $registry instanceof PackRegistry) {
            return null;
        }

        try {
            $manifest = PackManifestHydrator::hydrate($registry);
            $schema = $this->schemas->tenantSchema($tenantId);
            $ddlPlan = $this->ddl->plan($manifest, $schema, $this->support->adminConnectionName());
        } catch (Throwable) {
            return null;
        }

        $statements = $this->planner->statements($ddlPlan);

        return [
            'binding' => $binding,
            'registry' => $registry,
            'manifest' => $manifest,
            'schema' => $schema,
            'plan' => $ddlPlan,
            'indexes' => $statements['indexes'],
            'constraints' => $statements['constraints'],
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function executeStatementAction(array $action): void
    {
        $drop = (string) $action['drop_statement'];
        $statement = (string) $action['statement'];
        $admin = $this->support->adminConnectionName();

        if ($admin !== null) {
            DB::connection($admin)->transaction(function () use ($admin, $drop, $statement): void {
                DB::connection($admin)->statement($drop);
                DB::connection($admin)->statement($statement);
            });

            return;
        }

        DB::transaction(function () use ($drop, $statement): void {
            DB::statement($drop);
            DB::statement($statement);
        });
    }

    /**
     * @param  RepairContext  $context
     */
    private function restoreMetadata(int $tenantId, array $context, ?int $actorId): void
    {
        DB::transaction(function () use ($tenantId, $context, $actorId): void {
            $binding = TenantPackBinding::query()->whereKey($context['binding']->id)->lockForUpdate()->first();
            if (! $binding instanceof TenantPackBinding) {
                throw new PackInstallException(
                    PackInstallException::PACK_TENANT_NOT_PROVISIONING,
                    "Pack binding for tenant [{$tenantId}] no longer exists.",
                    409,
                );
            }
            $manifest = $context['manifest'];
            PackInstalledAsset::query()->where('tenant_id', $tenantId)->where('pack_id', $binding->pack_id)->delete();
            PackInstalledDefinition::query()->where('tenant_id', $tenantId)->where('pack_id', $binding->pack_id)->delete();
            $this->metadata->write($tenantId, $manifest, $context['plan'], [], $actorId ?? 0);

            $effectiveEnums = TenantPackOverride::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('override_type', 'enum')
                ->where('status', 'effective')
                ->orderBy('version')
                ->orderBy('id')
                ->get();
            foreach ($effectiveEnums as $override) {
                $this->effects->apply($override, $binding, $manifest);
            }

            foreach ($manifest->dictionaries() as $dictionary) {
                $dictCode = is_string($dictionary['code'] ?? null) ? $dictionary['code'] : '';
                $items = $dictionary['items'] ?? [];
                if ($dictCode === '' || ! is_array($items)) {
                    continue;
                }
                foreach ($items as $item) {
                    if (! is_array($item) || ! is_string($item['code'] ?? null)) {
                        continue;
                    }
                    $row = DictionaryItem::query()
                        ->where('tenant_id', $tenantId)
                        ->where('dict_code', $dictCode)
                        ->where('item_code', $item['code'])
                        ->where('source', DictionaryService::SOURCE_PACK)
                        ->first();
                    if ($row instanceof DictionaryItem && $row->status === DictionaryService::STATUS_DISABLED) {
                        $this->dictionaries->upsertItem(
                            $tenantId,
                            $dictCode,
                            (string) $item['code'],
                            (string) $row->item_label,
                            ['status' => DictionaryService::STATUS_ENABLED, 'packId' => $binding->pack_id],
                        );
                    }
                }
            }

            $snapshot = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
            $snapshot['manifest_checksum'] = $context['registry']->manifest_checksum;
            $binding->config_snapshot = $snapshot;
            $binding->save();
        });
    }
}
