<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Composer\Semver\Comparator;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Builds a structured same-pack upgrade preview report without persistent side
 * effects: manifest diff, migration validation, DDL summary, schema-change
 * compatibility, override compatibility, risks and rollback plan.
 */
final class PackUpgradePreviewer
{
    private const UPGRADEABLE_BINDING_STATUSES = ['active', 'frozen'];

    private const UPGRADEABLE_TENANT_STATUSES = ['active', 'frozen'];

    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly PackManifestDiff $diff,
        private readonly MigrationRunner $migrations,
        private readonly DdlGenerator $ddl,
        private readonly TenantOverrideService $overrides,
        private readonly SchemaManager $schemas,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws PackInstallException
     */
    public function preview(int $tenantId, ?string $toVersion = null): array
    {
        $tenant = SysTenant::query()->find($tenantId);
        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('binding_status', self::UPGRADEABLE_BINDING_STATUSES)
            ->orderByDesc('id')
            ->first();
        if (! $binding instanceof TenantPackBinding) {
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "Tenant [{$tenantId}] has no active pack binding to upgrade.",
                422,
            );
        }
        if (! in_array($tenant->status, self::UPGRADEABLE_TENANT_STATUSES, true)) {
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "Tenant [{$tenantId}] status [{$tenant->status}] cannot be upgraded.",
                422,
            );
        }

        $currentRow = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();
        if (! $currentRow instanceof PackRegistry) {
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "Installed pack manifest [{$binding->pack_id} v{$binding->pack_version}] was not found.",
                422,
            );
        }

        $targetRow = $this->support->resolvePack($binding->pack_id, $toVersion);
        if (! Comparator::greaterThan($targetRow->version, $binding->pack_version)) {
            $kind = Comparator::lessThan($targetRow->version, $binding->pack_version) ? 'Downgrade' : 'Same-version upgrade';
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "{$kind} from [{$binding->pack_version}] to [{$targetRow->version}] is not allowed.",
                422,
            );
        }

        $from = PackManifestHydrator::hydrate($currentRow);
        $to = PackManifestHydrator::hydrate($targetRow);
        $schema = $this->schemas->tenantSchema($tenantId);
        $adminConnection = $this->support->adminConnectionName();
        $conflicts = $this->support->compatibilityConflicts($to, $targetRow);
        $risks = [];
        $diff = $this->diff->diff($from, $to);

        $steps = [];
        try {
            $steps = $this->migrations->preview($to, $binding->pack_version, $adminConnection);
        } catch (Throwable $error) {
            $conflicts[] = $this->redact('Migration validation failed: '.$this->message($error));
        }

        $manual = 0;
        $addColumn = [];
        $nullable = [];
        $indexSteps = [];
        foreach ($steps as $step) {
            $type = is_string($step['type'] ?? null) ? $step['type'] : '';
            if (($step['status'] ?? null) === 'manual_review' || $type === 'data_map') {
                $manual++;
                $conflicts[] = "Migration step [{$step['version']}#{$step['index']} {$type}] requires manual review.";
            }
            $entity = is_string($step['entity'] ?? null) ? $step['entity'] : '';
            $field = is_string($step['field'] ?? null) ? $step['field'] : '';
            if ($type === 'add_column' && $entity !== '' && $field !== '') {
                $addColumn[$entity.'.'.$field] = true;
            }
            if ($type === 'alter_column_nullable' && $entity !== '' && $field !== '') {
                $nullable[$entity.'.'.$field] = true;
            }
            if (in_array($type, ['add_index', 'create_index'], true) && $entity !== '' && is_array($step['columns'] ?? null)) {
                $columns = array_values(array_filter($step['columns'], 'is_string'));
                $indexSteps[$entity.':'.implode(',', $columns)] = true;
            }
        }

        $this->schemaDiffConflicts($diff, $to, $addColumn, $nullable, $indexSteps, $conflicts, $risks);
        $this->definitionRisks($diff, $from, $to, $risks);

        $overrideCheck = $this->overrides->checkCompatibility($tenantId, $binding->pack_id, $to);
        foreach ($overrideCheck['incompatible'] as $problem) {
            $conflicts[] = "Override [{$problem['id']}] [{$problem['override_type']}:{$problem['target_ref']}] ({$problem['status']}) is incompatible: {$problem['reason']}";
        }
        foreach ($overrideCheck['warnings'] as $problem) {
            $risks[] = [
                'severity' => 'medium',
                'code' => 'override_warning',
                'message' => "Draft override [{$problem['id']}] [{$problem['override_type']}:{$problem['target_ref']}] is incompatible with target version: {$problem['reason']}",
            ];
        }

        $statements = 0;
        $tables = 0;
        try {
            $plan = $this->ddl->plan($to, $schema, $adminConnection);
            $statements = count($plan->statements);
            $tables = count($plan->tables);
        } catch (Throwable $error) {
            $conflicts[] = $this->redact('DDL generation failed: '.$this->message($error));
        }
        $estimated = $this->support->estimateDuration($statements);
        $counts = $to->counts;

        return [
            'tenant_id' => $tenantId,
            'pack_id' => $binding->pack_id,
            'from_version' => $binding->pack_version,
            'to_version' => $targetRow->version,
            'current' => [
                'version' => $binding->pack_version,
                'checksum' => $currentRow->manifest_checksum,
            ],
            'target' => [
                'pack_id' => $targetRow->pack_id,
                'version' => $targetRow->version,
                'checksum' => $targetRow->manifest_checksum,
                'core_version_range' => $targetRow->core_version_range,
            ],
            'compatible' => $conflicts === [],
            'conflicts' => array_values(array_unique($conflicts)),
            'risks' => $risks,
            'diff' => $diff,
            'migrations' => [
                'steps' => $steps,
                'count' => count($steps),
                'manual_review' => $manual,
            ],
            'ddl' => [
                'schema' => $schema,
                'statements' => $statements,
                'tables' => $tables,
                'estimated_duration_ms' => $estimated,
            ],
            'resources' => [
                'roles' => $counts['roles'] ?? count($to->roles()),
                'forms' => $counts['forms'] ?? count($to->forms()),
                'automations' => $counts['automations'] ?? count($to->automations()),
                'agents' => $counts['agents'] ?? count($to->agents()),
                'dashboards' => $counts['dashboards'] ?? count($to->dashboards()),
                'dictionaries' => count($to->dictionaries()),
            ],
            'overrides' => $overrideCheck,
            'estimated_duration_ms' => $estimated,
            'rollback_plan' => [
                "restore_snapshot:tenant_{$tenantId}@{$binding->pack_version}",
                "restore_binding:{$binding->pack_id}@{$binding->pack_version}",
                "restore_metadata:tenant_{$tenantId}",
            ],
            'generated_at' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $diff
     * @param  array<string, true>  $addColumn
     * @param  array<string, true>  $nullable
     * @param  array<string, true>  $indexSteps
     * @param  list<string>  $conflicts
     * @param  list<array{severity: string, code: string, message: string}>  $risks
     */
    private function schemaDiffConflicts(
        array $diff,
        PackManifest $to,
        array $addColumn,
        array $nullable,
        array $indexSteps,
        array &$conflicts,
        array &$risks,
    ): void {
        $tables = is_array($diff['tables'] ?? null) ? $diff['tables'] : [];
        foreach ($tables['added'] ?? [] as $table) {
            $conflicts[] = "Added table [{$table}] is not supported by declarative migrations.";
        }
        foreach ($tables['removed'] ?? [] as $table) {
            $conflicts[] = "Removed table [{$table}] is not supported by declarative migrations.";
        }

        $fields = is_array($diff['fields'] ?? null) ? $diff['fields'] : [];
        foreach (array_keys($fields['added'] ?? []) as $key) {
            if (! isset($addColumn[$key])) {
                $conflicts[] = "Added field [{$key}] has no add_column migration step.";
            }
            $field = $fields['added'][$key] ?? null;
            if (is_array($field) && ($field['required'] ?? false) === true) {
                $risks[] = [
                    'severity' => 'high',
                    'code' => 'added_required_field',
                    'message' => "Added field [{$key}] is required and may affect existing records.",
                ];
            }
        }
        foreach (array_keys($fields['removed'] ?? []) as $key) {
            $conflicts[] = "Removed field [{$key}] is not supported by declarative migrations.";
        }
        foreach (($fields['changed'] ?? []) as $key => $change) {
            $old = is_array($change['from'] ?? null) ? $change['from'] : [];
            $new = is_array($change['to'] ?? null) ? $change['to'] : [];
            if (($old['type'] ?? null) !== ($new['type'] ?? null)) {
                $conflicts[] = "Field [{$key}] type change is not supported by declarative migrations.";
            }
            if ((($old['required'] ?? false) === true) !== (($new['required'] ?? false) === true)) {
                if (! isset($nullable[$key])) {
                    $conflicts[] = "Field [{$key}] nullability change requires an alter_column_nullable migration step.";
                }
            }
            if ((($old['unique'] ?? false) === true) !== (($new['unique'] ?? false) === true)
                || ($old['ref'] ?? null) !== ($new['ref'] ?? null)) {
                $conflicts[] = "Field [{$key}] constraint change is not supported by declarative migrations.";
            }
            if (($old['default'] ?? null) !== ($new['default'] ?? null)) {
                $risks[] = [
                    'severity' => 'medium',
                    'code' => 'field_default_changed',
                    'message' => "Field [{$key}] default value changed.",
                ];
            }
        }

        $indexes = is_array($diff['indexes'] ?? null) ? $diff['indexes'] : [];
        foreach ($indexes['added'] ?? [] as $label) {
            $target = $this->targetIndex((string) $label, $to);
            $match = $target !== null && isset($indexSteps[$target['entity'].':'.implode(',', $target['columns'])]);
            if (! $match) {
                $conflicts[] = "Added index [{$label}] has no add_index migration step.";
            }
        }
        foreach ($indexes['removed'] ?? [] as $label) {
            $conflicts[] = "Removed index [{$label}] is not supported by declarative migrations.";
        }
        foreach ($indexes['changed'] ?? [] as $label) {
            $conflicts[] = "Changed index [{$label}] is not supported by declarative migrations.";
        }

        $constraints = is_array($diff['constraints'] ?? null) ? $diff['constraints'] : [];
        foreach (['added', 'removed', 'changed'] as $kind) {
            foreach (($constraints[$kind] ?? []) as $label) {
                $conflicts[] = ucfirst($kind)." constraint [{$label}] is not supported by declarative migrations.";
            }
        }
    }

    /**
     * @param  array<string, mixed>  $diff
     * @param  list<array{severity: string, code: string, message: string}>  $risks
     */
    private function definitionRisks(array $diff, PackManifest $from, PackManifest $to, array &$risks): void
    {
        foreach (['roles', 'forms', 'automations', 'agents', 'dashboards', 'dictionaries', 'coding_rules', 'poka_yoke'] as $group) {
            $set = is_array($diff[$group] ?? null) ? $diff[$group] : [];
            foreach ($set['removed'] ?? [] as $code) {
                $risks[] = [
                    'severity' => 'medium',
                    'code' => 'definition_removed',
                    'message' => "Definition [{$group}:{$code}] is removed in the target version.",
                ];
            }
        }

        foreach (['states', 'transitions'] as $group) {
            $set = is_array($diff[$group] ?? null) ? $diff[$group] : [];
            foreach (array_merge($set['removed'] ?? [], $set['changed'] ?? []) as $code) {
                $risks[] = [
                    'severity' => 'high',
                    'code' => 'state_machine_changed',
                    'message' => "State machine {$group} [{$code}] is changed or removed in the target version.",
                ];
            }
        }

        $fromDicts = $this->dictionaryItems($from);
        $toDicts = $this->dictionaryItems($to);
        foreach ($fromDicts as $dictCode => $items) {
            if (! isset($toDicts[$dictCode])) {
                continue;
            }
            foreach (array_diff($items, $toDicts[$dictCode]) as $itemCode) {
                $risks[] = [
                    'severity' => 'medium',
                    'code' => 'dictionary_item_removed',
                    'message' => "Dictionary item [{$dictCode}.{$itemCode}] is removed in the target version.",
                ];
            }
        }
    }

    /**
     * @return array{entity: string, columns: list<string>}|null
     */
    private function targetIndex(string $label, PackManifest $manifest): ?array
    {
        foreach ($manifest->entities() as $entity) {
            $key = is_string($entity['key'] ?? null) ? $entity['key'] : '';
            if ($key === '' || ! is_array($entity['indexes'] ?? null)) {
                continue;
            }
            foreach ($entity['indexes'] as $index) {
                if (! is_array($index)) {
                    continue;
                }
                $name = is_string($index['name'] ?? null) && $index['name'] !== ''
                    ? $key.'.'.$index['name']
                    : $key.'.'.implode(',', array_filter(is_array($index['columns'] ?? null) ? $index['columns'] : [], 'is_string'))
                        .(($index['unique'] ?? false) === true ? ':unique' : '');
                if ($name === $label) {
                    $columns = is_array($index['columns'] ?? null)
                        ? array_values(array_filter($index['columns'], 'is_string'))
                        : [];

                    return ['entity' => $key, 'columns' => $columns];
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, list<string>>
     */
    private function dictionaryItems(PackManifest $manifest): array
    {
        $map = [];
        foreach ($manifest->dictionaries() as $dictionary) {
            $code = is_string($dictionary['code'] ?? null) ? $dictionary['code'] : '';
            if ($code === '' || ! is_array($dictionary['items'] ?? null)) {
                continue;
            }
            $items = [];
            foreach ($dictionary['items'] as $item) {
                if (is_array($item) && is_string($item['code'] ?? null)) {
                    $items[] = $item['code'];
                }
            }
            $map[$code] = $items;
        }

        return $map;
    }

    private function redact(string $message): string
    {
        return (string) $this->paths->redact($message);
    }

    private function message(Throwable $error): string
    {
        return $error->getMessage() !== '' ? $error->getMessage() : $error::class;
    }
}
