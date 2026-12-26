<?php

namespace App\Domain\Pack;

use App\Domain\Config\ConfigService;
use App\Domain\Tenancy\SchemaManager;
use App\Models\Attachment;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;

/**
 * SW2 read-only impact / preview report for a switch request. It inspects the
 * old schema row counts and sizes, in-progress business rows, attachment
 * inventory, target pack resources, snapshot/archive estimates and the mapping
 * plan. It never mutates schema, binding or metadata (only the caller's B12
 * preview audit).
 */
final class PackSwitchImpactService
{
    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly SchemaManager $schemas,
        private readonly DdlGenerator $ddl,
        private readonly ConfigService $configs,
        private readonly PackSwitchMappingService $mapping,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(PackOperationRecord $record): array
    {
        $tenantId = (int) $record->tenant_id;
        $tenant = SysTenant::query()->find($tenantId);
        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }

        $oldRow = $record->from_pack_id !== null
            ? PackRegistry::query()
                ->where('pack_id', $record->from_pack_id)
                ->where('version', (string) $record->from_version)
                ->first()
            : null;
        $oldManifest = $oldRow instanceof PackRegistry ? PackManifestHydrator::hydrate($oldRow) : null;

        $targetRow = $this->support->resolvePack($record->to_pack_id, $record->to_version);
        $targetManifest = PackManifestHydrator::hydrate($targetRow);
        $compatConflicts = $this->support->compatibilityConflicts($targetManifest, $targetRow);

        $schema = $this->schemas->tenantSchema($tenantId);
        $schemaExists = $this->schemas->schemaExists($schema);
        $tableStats = [];
        $totalRows = 0;
        $totalSize = 0;
        $inProgressTotal = 0;
        $inProgressByTable = [];

        if ($schemaExists) {
            $tables = $this->schemas->listTables($schema);
            $terminalByTable = $this->terminalStatesByTable($oldManifest);

            foreach ($tables as $table) {
                $row = DB::selectOne('select count(*) as c from "'.$schema.'"."'.$table.'"');
                $rows = is_object($row) ? (int) ($row->c ?? 0) : 0;
                $sizeRow = DB::selectOne(
                    'select coalesce(pg_total_relation_size(c.oid), 0) as size from pg_class c '
                    .'join pg_namespace n on n.oid = c.relnamespace '
                    .'where n.nspname = ? and c.relname = ? and c.relkind = ?',
                    [$schema, $table, 'r'],
                );
                $size = is_object($sizeRow) ? (int) ($sizeRow->size ?? 0) : 0;
                $tableStats[] = ['name' => $table, 'row_count' => $rows, 'size_bytes' => $size];
                $totalRows += $rows;
                $totalSize += $size;

                $terminal = $terminalByTable[$table] ?? null;
                if ($terminal !== null) {
                    $count = $this->inProgressCount($schema, $table, $terminal['field'], $terminal['terminal_codes']);
                    if ($count > 0) {
                        $inProgressByTable[$table] = $count;
                    }
                    $inProgressTotal += $count;
                }
            }
        }

        $attachmentCount = (int) Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->count();
        $attachmentBytes = (int) Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->sum('size_bytes');

        $configuredDays = $this->configs->get($tenantId, 'retention.archive_days', $record->from_pack_id);
        $retentionConfigured = is_int($configuredDays) && $configuredDays > 0;
        $retentionDays = $retentionConfigured ? $configuredDays : 180;
        $expiresAt = now()->utc()->addDays($retentionDays);

        $adminConnection = $this->support->adminConnectionName();
        $plan = $this->ddl->plan($targetManifest, $schema, $adminConnection);
        $counts = $targetManifest->counts;
        $mappingPlan = $oldManifest instanceof PackManifest
            ? $this->mapping->plan($record, $oldManifest, $targetManifest)
            : $this->emptyMappingPlan();

        $bindingId = is_int($this->requestValue($record, 'original_binding_id'))
            ? (int) $this->requestValue($record, 'original_binding_id')
            : null;
        $binding = ($bindingId !== null ? TenantPackBinding::query()->find($bindingId) : null)
            ?? TenantPackBinding::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $record->from_pack_id)
                ->orderByDesc('id')
                ->first();

        $conflicts = array_values(array_unique(array_merge(
            $compatConflicts,
            is_array($mappingPlan['conflicts'] ?? null) ? $mappingPlan['conflicts'] : [],
        )));

        $risks = [
            'tenant_will_be_frozen_during_switch',
            'old_schema_renamed_read_only_and_retained_until_retention_expiry',
            'business_data_not_auto_migrated',
        ];

        if ($inProgressTotal > 0) {
            $risks[] = "in_progress_records: {$inProgressTotal} non-terminal rows exist in the source schema";
        }

        $manualReview = is_array($mappingPlan['manual_review'] ?? null) ? $mappingPlan['manual_review'] : [];
        if ($manualReview !== []) {
            $risks[] = 'manual_review_mapping: '.count($manualReview).' item(s) require manual confirmation';
        }

        if ($attachmentCount > 0) {
            $risks[] = "attachments: {$attachmentCount} active attachments remain referenced by the archive";
        }

        foreach ($mappingPlan['conflicts'] ?? [] as $conflict) {
            if (is_string($conflict)) {
                $risks[] = 'conflict: '.$conflict;
            }
        }

        return [
            'operation_id' => $record->id,
            'tenant_id' => $tenantId,
            'status' => $record->status,
            'from' => [
                'pack_id' => $record->from_pack_id,
                'version' => $record->from_version,
                'schema' => $schema,
                'schema_exists' => $schemaExists,
                'binding_id' => $binding?->id,
                'binding_status' => $binding?->binding_status,
                'tenant_status' => $tenant->status,
            ],
            'to' => [
                'pack_id' => $targetManifest->packId,
                'version' => $targetManifest->version,
                'checksum' => $targetManifest->manifestChecksum,
                'compatible' => $compatConflicts === [],
                'compatibility_conflicts' => $compatConflicts,
                'resources' => [
                    'tables' => count($plan->tables),
                    'statements' => count($plan->statements),
                    'entities' => count($targetManifest->entities()),
                    'roles' => $counts['roles'] ?? count($targetManifest->roles()),
                    'forms' => $counts['forms'] ?? count($targetManifest->forms()),
                    'automations' => $counts['automations'] ?? count($targetManifest->automations()),
                    'agents' => $counts['agents'] ?? count($targetManifest->agents()),
                    'dashboards' => $counts['dashboards'] ?? count($targetManifest->dashboards()),
                    'dictionaries' => count($targetManifest->dictionaries()),
                    'coding_rules' => count($targetManifest->codingRules()),
                ],
            ],
            'compatible' => $compatConflicts === [] && $conflicts === [],
            'conflicts' => $conflicts,
            'old_schema' => [
                'schema' => $schema,
                'exists' => $schemaExists,
                'tables' => $tableStats,
                'table_count' => count($tableStats),
                'total_rows' => $totalRows,
                'total_size_bytes' => $totalSize,
                'in_progress_records' => $inProgressTotal,
                'in_progress_by_table' => $inProgressByTable,
            ],
            'attachments' => [
                'count' => $attachmentCount,
                'total_size_bytes' => $attachmentBytes,
            ],
            'retention' => [
                'config_key' => 'retention.archive_days',
                'configured' => $retentionConfigured,
                'days' => $retentionDays,
                'default_days' => 180,
            ],
            'snapshot_estimate' => [
                'snapshot_type' => 'json_export',
                'tables' => count($tableStats),
                'rows' => $totalRows,
                'size_bytes' => $totalSize,
                'attachments_count' => $attachmentCount,
                'attachments_size_bytes' => $attachmentBytes,
                'estimated_snapshot_bytes' => $totalSize + $attachmentBytes,
                'archive_schema_pattern' => 'archive_'.$tenantId.'_<UTC timestamp>',
                'archive_expires_at' => $expiresAt->toIso8601String(),
            ],
            'mapping' => $mappingPlan,
            'risks' => array_values(array_unique($risks)),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  list<string>  $terminalCodes
     */
    private function inProgressCount(string $schema, string $table, string $field, array $terminalCodes): int
    {
        if (! SchemaManager::isValidColumnIdentifier($field) || $terminalCodes === []) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($terminalCodes), '?'));
        $row = DB::selectOne(
            'select count(*) as c from "'.$schema.'"."'.$table.'" where "'.$field.'" is null or "'.$field.'" not in ('.$placeholders.')',
            $terminalCodes,
        );

        return is_object($row) ? (int) ($row->c ?? 0) : 0;
    }

    /**
     * @return array<string, array{field: string, terminal_codes: list<string>}>
     */
    private function terminalStatesByTable(?PackManifest $manifest): array
    {
        if (! $manifest instanceof PackManifest) {
            return [];
        }

        $states = $manifest->states();
        $statusField = is_string($states['status_field'] ?? null) ? $states['status_field'] : 'status';
        $terminal = [];
        $rawStates = $states['states'] ?? [];

        foreach ($rawStates as $state) {
            if (is_array($state) && ($state['is_terminal'] ?? false) === true && is_string($state['code'] ?? null)) {
                $terminal[] = $state['code'];
            }
        }

        if ($terminal === []) {
            return [];
        }

        $map = [];
        foreach ($manifest->entities() as $entity) {
            $table = $entity['table_name'] ?? $entity['key'] ?? null;
            if (is_string($table)) {
                $map[SqlNaming::physicalTable($table)] = ['field' => $statusField, 'terminal_codes' => $terminal];
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMappingPlan(): array
    {
        return [
            'provided' => [],
            'field_mappings' => ['suggested' => [], 'explicit' => []],
            'role_mappings' => ['suggested' => [], 'explicit' => []],
            'dictionary_mappings' => ['suggested' => [], 'explicit' => []],
            'unmapped' => [],
            'manual_review' => ['source_pack_manifest_missing'],
            'skipped' => [],
            'conflicts' => [],
            'safe_to_apply' => [],
            'applied' => [],
            'status' => 'planned',
        ];
    }

    private function requestValue(PackOperationRecord $record, string $key): mixed
    {
        $report = is_array($record->preview_report) ? $record->preview_report : [];
        $request = $report['request'] ?? null;

        return is_array($request) ? ($request[$key] ?? null) : null;
    }
}
