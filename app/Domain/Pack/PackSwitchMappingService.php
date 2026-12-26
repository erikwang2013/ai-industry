<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;

/**
 * Cross-pack mapping plan and explicit mapping record (SW8).
 *
 * The plan is advisory: it suggests safe field/dictionary/role mappings and
 * lists every unmapped or unsafe item under manual_review/skipped. Business
 * rows are never copied or dropped automatically; the archived schema keeps
 * the source data until retention cleanup. record() persists the plan (never
 * mutates business data) and audits pack.switch.mapping.
 */
final class PackSwitchMappingService
{
    private const CONFIG_KEYS = ['fields', 'dictionaries', 'roles', 'manual_review', 'notes'];

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly PackSwitchSupport $support,
    ) {}

    /**
     * @return array{fields: array<string, string>, dictionaries: array<string, string>, roles: array<string, string>, manual_review: list<string>, notes: string|null}
     */
    public function validateConfig(mixed $mapping): array
    {
        $empty = ['fields' => [], 'dictionaries' => [], 'roles' => [], 'manual_review' => [], 'notes' => null];

        if ($mapping === null || $mapping === []) {
            return $empty;
        }

        if (! is_array($mapping) || array_is_list($mapping)) {
            throw new PackInstallException(
                PackInstallException::PACK_MAPPING_INVALID,
                'Mapping config must be an object keyed by fields, dictionaries, roles, manual_review, notes.',
                422,
                ['mapping must be an object'],
            );
        }

        $issues = [];
        foreach (array_keys($mapping) as $key) {
            if (! is_string($key) || ! in_array($key, self::CONFIG_KEYS, true)) {
                $issues[] = 'mapping.'.(is_string($key) ? $key : (string) $key).' is not supported.';
            }
        }

        $normalized = $empty;
        foreach (['fields', 'dictionaries', 'roles'] as $section) {
            if (! array_key_exists($section, $mapping)) {
                continue;
            }

            $value = $mapping[$section];
            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                $issues[] = "mapping.{$section} must be a string-to-string object.";

                continue;
            }

            if (count($value) > 200) {
                $issues[] = "mapping.{$section} must not exceed 200 entries.";

                continue;
            }

            foreach ($value as $from => $to) {
                if (! is_string($from) || ! is_string($to) || trim($from) === '' || trim($to) === ''
                    || strlen($from) > 128 || strlen($to) > 128) {
                    $issues[] = "mapping.{$section} entries must be non-empty strings (max 128 chars).";

                    continue;
                }
                $normalized[$section][trim($from)] = trim($to);
            }
        }

        if (array_key_exists('manual_review', $mapping)) {
            $manual = $mapping['manual_review'];
            if (! is_array($manual) || ! array_is_list($manual) || count($manual) > 100) {
                $issues[] = 'mapping.manual_review must be a list of at most 100 strings.';
            } else {
                foreach ($manual as $item) {
                    if (! is_string($item) || trim($item) === '' || strlen($item) > 255) {
                        $issues[] = 'mapping.manual_review entries must be non-empty strings (max 255 chars).';

                        continue;
                    }
                    $normalized['manual_review'][] = trim($item);
                }
            }
        }

        if (array_key_exists('notes', $mapping)) {
            $notes = $mapping['notes'];
            if ($notes !== null && (! is_string($notes) || strlen($notes) > 1000)) {
                $issues[] = 'mapping.notes must be a string of at most 1000 characters.';
            } elseif (is_string($notes)) {
                $normalized['notes'] = $notes;
            }
        }

        if ($issues !== []) {
            throw new PackInstallException(
                PackInstallException::PACK_MAPPING_INVALID,
                'Mapping config is invalid.',
                422,
                $issues,
            );
        }

        return $normalized;
    }

    /**
     * @param  array{fields: array<string, string>, dictionaries: array<string, string>, roles: array<string, string>, manual_review: list<string>, notes: string|null}|null  $explicitConfig  Pre-validated mapping config override.
     * @return array<string, mixed>
     */
    public function plan(PackOperationRecord $record, PackManifest $oldManifest, PackManifest $targetManifest, ?array $explicitConfig = null): array
    {
        $provided = $explicitConfig ?? $this->validateConfig($this->support->request($record)['mapping'] ?? null);
        $oldEntities = $this->entities($oldManifest);
        $targetEntities = $this->entities($targetManifest);
        $issues = [];
        $manualReview = $provided['manual_review'];
        $unmapped = [];
        $fieldSuggested = [];
        $fieldExplicit = [];
        $roleSuggested = [];
        $roleExplicit = [];
        $dictSuggested = [];
        $dictExplicit = [];

        $matchedPairs = [];
        foreach ($oldEntities as $oldEntity => $oldDef) {
            if (isset($targetEntities[$oldEntity]) && $oldEntity !== '') {
                $matchedPairs[$oldEntity] = $oldEntity;
            }
        }

        $oldMain = $oldManifest->mainObject['entity'];
        $targetMain = $targetManifest->mainObject['entity'];
        if ($oldMain !== '' && $targetMain !== '' && isset($oldEntities[$oldMain], $targetEntities[$targetMain])) {
            $matchedPairs[$oldMain] = $targetMain;
        }

        $coveredTargetFields = [];

        foreach ($matchedPairs as $oldEntity => $targetEntity) {
            $oldFields = $oldEntities[$oldEntity]['fields'];
            $targetFields = $targetEntities[$targetEntity]['fields'];

            foreach ($targetFields as $targetField => $targetDef) {
                if (isset($oldFields[$targetField])) {
                    $compatible = $this->fieldCompatible($oldFields[$targetField], $targetDef);
                    $source = $oldEntity.'.'.$targetField;
                    $target = $targetEntity.'.'.$targetField;
                    $fieldSuggested[] = [
                        'source' => $source,
                        'target' => $target,
                        'strategy' => 'same_key',
                        'safe' => $compatible,
                    ];
                    $coveredTargetFields[$target] = true;

                    if (! $compatible) {
                        $manualReview[] = "field_mapping: {$source} -> {$target} type mismatch; manual data_map required";
                    }
                } elseif (($targetDef['required'] ?? false) === true) {
                    $unmapped[] = [
                        'kind' => 'target_required_field',
                        'target' => $targetEntity.'.'.$targetField,
                        'reason' => 'no source field with the same key',
                    ];
                    $manualReview[] = "required_field: {$targetEntity}.{$targetField} has no suggested source";
                }
            }

            foreach ($oldFields as $oldField => $oldDef) {
                if (! isset($targetFields[$oldField])) {
                    $unmapped[] = [
                        'kind' => 'source_field',
                        'source' => $oldEntity.'.'.$oldField,
                        'reason' => 'no target field; retained in archive',
                    ];
                }
            }

            $unmapped[] = [
                'kind' => 'entity',
                'source' => $oldEntity,
                'target' => $targetEntity,
                'reason' => 'business rows are not auto-migrated; source stays in archive',
            ];
        }

        foreach ($oldEntities as $oldEntity => $oldDef) {
            if (! isset($matchedPairs[$oldEntity])) {
                $unmapped[] = [
                    'kind' => 'entity',
                    'source' => $oldEntity,
                    'reason' => 'no target entity; business rows stay in archive',
                ];
            }
        }

        foreach ($provided['fields'] as $source => $target) {
            [$srcEntity, $srcField] = $this->splitRef($source);
            [$tgtEntity, $tgtField] = $this->splitRef($target);

            if ($srcEntity === null || $tgtEntity === null
                || ! isset($oldEntities[$srcEntity]['fields'][$srcField])
                || ! isset($targetEntities[$tgtEntity]['fields'][$tgtField])) {
                $issues[] = "mapping.fields [{$source} -> {$target}] references an unknown entity/field.";

                continue;
            }

            $fieldExplicit[] = ['source' => $source, 'target' => $target, 'strategy' => 'explicit', 'safe' => true];
            $coveredTargetFields[$target] = true;
        }

        foreach ($targetEntities as $targetEntity => $targetDef) {
            foreach ($targetDef['fields'] as $targetField => $targetDefn) {
                $full = $targetEntity.'.'.$targetField;
                if (($targetDefn['required'] ?? false) === true && ! isset($coveredTargetFields[$full])) {
                    $unmapped[] = ['kind' => 'target_required_field', 'target' => $full, 'reason' => 'no source or explicit mapping'];
                }
            }
        }

        $oldDictionaries = $this->dictionaries($oldManifest);
        $targetDictionaries = $this->dictionaries($targetManifest);
        $dictPairs = [];

        foreach ($provided['dictionaries'] as $oldCode => $targetCode) {
            if (! isset($oldDictionaries[$oldCode]) || ! isset($targetDictionaries[$targetCode])) {
                $issues[] = "mapping.dictionaries [{$oldCode} -> {$targetCode}] references an unknown dictionary.";

                continue;
            }
            $dictPairs[$oldCode] = $targetCode;
        }

        if ($dictPairs === []) {
            foreach ($oldDictionaries as $oldCode => $oldItems) {
                foreach ($targetDictionaries as $targetCode => $targetItems) {
                    if ($oldCode === $targetCode) {
                        $dictPairs[$oldCode] = $targetCode;
                    }
                }
            }
            if ($dictPairs === [] && count($oldDictionaries) === 1 && count($targetDictionaries) === 1) {
                $oldCode = (string) array_key_first($oldDictionaries);
                $targetCode = (string) array_key_first($targetDictionaries);
                $dictPairs[$oldCode] = $targetCode;
                $manualReview[] = "dictionary: {$oldCode} -> {$targetCode} suggested by position; confirm item mapping";
            }
        }

        foreach ($dictPairs as $oldCode => $targetCode) {
            $oldItems = $oldDictionaries[$oldCode];
            $targetItems = $targetDictionaries[$targetCode];
            $mappedItems = [];
            $unmappedSource = [];
            $unmappedTarget = [];

            foreach ($oldItems as $item) {
                if (in_array($item, $targetItems, true)) {
                    $mappedItems[$item] = $item;
                } else {
                    $unmappedSource[] = $item;
                    $unmapped[] = ['kind' => 'dictionary_item', 'source' => "{$oldCode}.{$item}", 'reason' => 'no target item with the same code'];
                    $manualReview[] = "dictionary_item: {$oldCode}.{$item} has no target item in {$targetCode}";
                }
            }
            foreach ($targetItems as $item) {
                if (! in_array($item, $oldItems, true)) {
                    $unmappedTarget[] = $item;
                    $unmapped[] = ['kind' => 'dictionary_item', 'target' => "{$targetCode}.{$item}", 'reason' => 'no source item with the same code'];
                    $manualReview[] = "dictionary_item: {$targetCode}.{$item} has no source item in {$oldCode}";
                }
            }

            $entry = [
                'source' => $oldCode,
                'target' => $targetCode,
                'mapped_items' => $mappedItems,
                'unmapped_source_items' => $unmappedSource,
                'unmapped_target_items' => $unmappedTarget,
            ];
            if (isset($provided['dictionaries'][$oldCode])) {
                $dictExplicit[] = $entry;
            } else {
                $dictSuggested[] = $entry;
            }
        }

        $oldRoles = $this->roles($oldManifest);
        $targetRoles = $this->roles($targetManifest);
        $rolePairs = [];

        foreach ($provided['roles'] as $oldCode => $targetCode) {
            if (! isset($oldRoles[$oldCode]) || ! isset($targetRoles[$targetCode])) {
                $issues[] = "mapping.roles [{$oldCode} -> {$targetCode}] references an unknown role.";

                continue;
            }
            $rolePairs[$oldCode] = $targetCode;
        }

        if ($rolePairs === []) {
            foreach ($oldRoles as $oldCode => $oldDef) {
                foreach ($targetRoles as $targetCode => $targetDef) {
                    if ($oldDef['archetype'] === $targetDef['archetype'] && ! isset($rolePairs[$oldCode])) {
                        $rolePairs[$oldCode] = $targetCode;
                    }
                }
            }
        }

        foreach ($rolePairs as $oldCode => $targetCode) {
            $entry = [
                'source' => $oldCode,
                'target' => $targetCode,
                'archetype' => $oldRoles[$oldCode]['archetype'],
            ];
            if (isset($provided['roles'][$oldCode])) {
                $roleExplicit[] = $entry;
            } else {
                $roleSuggested[] = $entry;
            }
            $manualReview[] = "role_assignment: old role {$oldCode} -> target role {$targetCode}; user assignments require manual review";
        }

        $conflicts = [];
        foreach ($oldRoles as $oldCode => $oldDef) {
            if (isset($targetRoles[$oldCode])) {
                $conflicts[] = "Role code [{$oldCode}] exists in both packs; target install would collide with the old role.";
            }
        }
        foreach ($oldEntities as $oldEntity => $oldDef) {
            foreach ($targetEntities as $targetEntity => $targetDef) {
                if ($oldDef['table'] === $targetDef['table']) {
                    $conflicts[] = "Table [{$oldDef['table']}] is used by both packs; cross-pack switch cannot install over it.";
                }
            }
        }
        foreach (['forms' => 'form', 'automations' => 'automation', 'agents' => 'agent', 'dashboards' => 'dashboard'] as $method => $label) {
            $oldCodes = $this->codes($oldManifest, $method);
            foreach ($this->codes($targetManifest, $method) as $code) {
                if (in_array($code, $oldCodes, true)) {
                    $conflicts[] = "Definition {$label} code [{$code}] exists in both packs.";
                }
            }
        }

        if ($issues !== []) {
            throw new PackInstallException(
                PackInstallException::PACK_MAPPING_INVALID,
                'Mapping config does not match the source/target packs.',
                422,
                $issues,
            );
        }

        $manualReview[] = 'business_data: source rows stay in the read-only archive; no automatic copy, update or delete is performed';
        $manualReview = array_values(array_unique($manualReview));

        return [
            'provided' => $provided,
            'field_mappings' => ['suggested' => $fieldSuggested, 'explicit' => $fieldExplicit],
            'role_mappings' => ['suggested' => $roleSuggested, 'explicit' => $roleExplicit],
            'dictionary_mappings' => ['suggested' => $dictSuggested, 'explicit' => $dictExplicit],
            'unmapped' => $unmapped,
            'manual_review' => $manualReview,
            'skipped' => [[
                'scope' => 'business_data',
                'strategy' => 'manual_review',
                'reason' => 'Rows in the archived schema are not auto-migrated; explicit data_map execution is required.',
            ]],
            'conflicts' => array_values(array_unique($conflicts)),
            'safe_to_apply' => [],
            'applied' => [],
            'status' => 'planned',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(PackOperationRecord $record, ?int $actorId): array
    {
        [$oldManifest, $targetManifest] = $this->manifests($record);
        $plan = $this->plan($record, $oldManifest, $targetManifest);
        $this->logger->log(
            action: 'pack.switch.mapping_preview',
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $record->tenant_id,
                'from_pack_id' => $record->from_pack_id,
                'to_pack_id' => $record->to_pack_id,
                'manual_review_count' => count($plan['manual_review']),
                'unmapped_count' => count($plan['unmapped']),
                'conflicts_count' => count($plan['conflicts']),
            ],
            overrides: $this->support->overrides(
                (int) $record->tenant_id,
                $record->to_pack_id,
                $record->to_version,
                $actorId,
            ),
        );

        return [
            'operation_id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'from_pack_id' => $record->from_pack_id,
            'from_version' => $record->from_version,
            'to_pack_id' => $record->to_pack_id,
            'to_version' => $record->to_version,
            'mapping' => $plan,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Records the mapping plan into B6 (SW8). No business rows are mutated or
     * deleted; skipped/manual_review lists are persisted explicitly.
     *
     * @param  array<string, mixed>|null  $bodyMapping
     * @return array<string, mixed>
     */
    public function record(PackOperationRecord $record, ?array $bodyMapping, ?int $actorId): array
    {
        if ($record->status !== 'running' || ! $this->support->hasStep($record, 'install')) {
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                'Mapping can only be recorded after the target pack install step completed.',
                409,
            );
        }

        $config = $bodyMapping !== null
            ? $this->validateConfig($bodyMapping)
            : $this->validateConfig($this->support->request($record)['mapping'] ?? null);
        [$oldManifest, $targetManifest] = $this->manifests($record);
        $plan = $this->plan($record, $oldManifest, $targetManifest, $config);
        $plan['status'] = $plan['manual_review'] === [] ? 'completed' : 'completed_with_manual_review';
        $plan['recorded_at'] = now()->toIso8601String();
        $plan['recorded_by'] = $actorId;

        $this->support->patchReport($record, ['mapping' => $plan]);
        $this->support->appendLog(
            $record,
            'mapping',
            'succeeded',
            'manual_review='.count($plan['manual_review']).' unmapped='.count($plan['unmapped']),
        );
        $record->save();

        $this->logger->log(
            action: 'pack.switch.mapping',
            objectType: 'pack_operation_record',
            objectId: (string) $record->id,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $record->tenant_id,
                'from_pack_id' => $record->from_pack_id,
                'to_pack_id' => $record->to_pack_id,
                'status' => $plan['status'],
                'manual_review_count' => count($plan['manual_review']),
                'unmapped_count' => count($plan['unmapped']),
                'applied_count' => count($plan['applied']),
                'business_data_mutated' => false,
            ],
            overrides: $this->support->overrides(
                (int) $record->tenant_id,
                $record->to_pack_id,
                $record->to_version,
                $actorId,
            ),
        );

        return [
            'operation_id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'status' => $record->status,
            'mapping' => $plan,
        ];
    }

    /**
     * @return array{0: PackManifest, 1: PackManifest}
     */
    private function manifests(PackOperationRecord $record): array
    {
        $oldRow = $record->from_pack_id !== null
            ? PackRegistry::query()
                ->where('pack_id', $record->from_pack_id)
                ->where('version', (string) $record->from_version)
                ->first()
            : null;
        $targetRow = PackRegistry::query()
            ->where('pack_id', $record->to_pack_id)
            ->where('version', $record->to_version)
            ->first();

        if (! $oldRow instanceof PackRegistry || ! $targetRow instanceof PackRegistry) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                'Source or target pack registry row is missing for mapping.',
                404,
            );
        }

        return [PackManifestHydrator::hydrate($oldRow), PackManifestHydrator::hydrate($targetRow)];
    }

    /**
     * @return array<string, array{table: string, fields: array<string, array<string, mixed>>}>
     */
    private function entities(PackManifest $manifest): array
    {
        $entities = [];

        foreach ($manifest->entities() as $entity) {
            $key = $entity['key'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }
            $table = $entity['table_name'] ?? $key;
            $fields = [];
            $rawFields = $entity['fields'] ?? null;
            if (is_array($rawFields)) {
                foreach ($rawFields as $field) {
                    if (is_array($field) && is_string($field['key'] ?? null)) {
                        /** @var array<string, mixed> $fieldDef */
                        $fieldDef = $field;
                        $fields[$field['key']] = $fieldDef;
                    }
                }
            }
            $entities[$key] = ['table' => is_string($table) ? $table : $key, 'fields' => $fields];
        }

        return $entities;
    }

    /**
     * @return array<string, list<string>>
     */
    private function dictionaries(PackManifest $manifest): array
    {
        $result = [];

        foreach ($manifest->dictionaries() as $dictionary) {
            $code = $dictionary['code'] ?? null;
            if (! is_string($code) || $code === '') {
                continue;
            }
            $items = [];
            $raw = $dictionary['items'] ?? null;
            if (is_array($raw)) {
                foreach ($raw as $item) {
                    if (is_array($item) && is_string($item['code'] ?? null)) {
                        $items[] = $item['code'];
                    }
                }
            }
            $result[$code] = $items;
        }

        return $result;
    }

    /**
     * @return array<string, array{archetype: string}>
     */
    private function roles(PackManifest $manifest): array
    {
        $result = [];

        foreach ($manifest->roles() as $role) {
            $code = $role['code'] ?? null;
            if (! is_string($code) || $code === '') {
                continue;
            }
            $archetype = $role['archetype'] ?? '';
            $result[$code] = ['archetype' => is_string($archetype) ? $archetype : ''];
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function codes(PackManifest $manifest, string $method): array
    {
        $records = match ($method) {
            'forms' => $manifest->forms(),
            'automations' => $manifest->automations(),
            'agents' => $manifest->agents(),
            'dashboards' => $manifest->dashboards(),
            default => [],
        };
        $codes = [];

        foreach ($records as $record) {
            if (is_string($record['code'] ?? null)) {
                $codes[] = $record['code'];
            }
        }

        return $codes;
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $target
     */
    private function fieldCompatible(array $source, array $target): bool
    {
        $sourceType = is_string($source['type'] ?? null) ? $source['type'] : '';
        $targetType = is_string($target['type'] ?? null) ? $target['type'] : '';

        if ($sourceType !== $targetType) {
            return false;
        }

        if ($sourceType === 'string') {
            $sourceLength = is_int($source['length'] ?? null) ? $source['length'] : 255;
            $targetLength = is_int($target['length'] ?? null) ? $target['length'] : 255;

            return $targetLength >= $sourceLength;
        }

        if ($sourceType === 'decimal') {
            return ($source['precision'] ?? null) === ($target['precision'] ?? null)
                && ($source['scale'] ?? null) === ($target['scale'] ?? null);
        }

        if ($sourceType === 'reference') {
            return ($source['ref'] ?? null) === ($target['ref'] ?? null);
        }

        return true;
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private function splitRef(string $ref): array
    {
        $parts = explode('.', $ref, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return [null, $ref];
        }

        return [$parts[0], $parts[1]];
    }
}
