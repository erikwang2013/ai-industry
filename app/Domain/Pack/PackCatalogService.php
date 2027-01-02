<?php

namespace App\Domain\Pack;

use App\Models\PackRegistry;

/**
 * Read-only pack catalogue summaries for the initialization wizard (INIT2).
 * Exposes manifest/process/resource summaries without entrypoint file paths.
 */
final class PackCatalogService
{
    public function __construct(
        private readonly PackInstallSupport $support,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $status = 'published'): array
    {
        $rows = PackRegistry::query()
            ->where('status', $status)
            // Display order: MOLD last; others follow the documented industry order.
            ->orderByRaw("case pack_id when 'TEXT' then 1 when 'CONS' then 2 when 'CHGR' then 3 when 'LIGHT' then 4 when 'FURN' then 5 when 'DSGN' then 6 when 'HW' then 7 when 'COMP' then 8 when 'CRAFT' then 9 when 'TOY' then 10 when 'PKG' then 11 when 'MED' then 12 when 'GARM' then 13 when 'MOLD' then 100 else 50 end")
            ->orderBy('pack_id')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get();

        $packs = [];

        foreach ($rows as $row) {
            $packs[] = $this->summary($row);
        }

        return $packs;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws PackInstallException
     */
    public function show(string $packId, ?string $version = null): array
    {
        return $this->detail($this->support->resolvePack($packId, $version));
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(PackRegistry $row): array
    {
        $manifest = PackManifestHydrator::hydrate($row);
        $states = $manifest->states();

        $stateList = [];
        $rawStates = is_array($states['states'] ?? null) ? $states['states'] : [];

        foreach ($rawStates as $state) {
            if (! is_array($state) || ! is_string($state['code'] ?? null)) {
                continue;
            }

            $stateList[] = [
                'code' => $state['code'],
                'label' => is_string($state['label'] ?? null) ? (string) PackI18n::t($state['label']) : $state['code'],
                'is_terminal' => ($state['is_terminal'] ?? false) === true,
            ];
        }

        $transitions = [];
        $rawTransitions = is_array($states['transitions'] ?? null) ? $states['transitions'] : [];

        foreach ($rawTransitions as $transition) {
            if (! is_array($transition) || ! is_string($transition['code'] ?? null)) {
                continue;
            }

            $from = $transition['from'] ?? [];

            if (is_string($from)) {
                $from = [$from];
            }

            $transitions[] = [
                'code' => $transition['code'],
                'from' => is_array($from) ? array_values(array_filter($from, 'is_string')) : [],
                'to' => is_string($transition['to'] ?? null) ? $transition['to'] : '',
            ];
        }

        $forms = $manifest->forms();
        $dashboards = $manifest->dashboards();
        $mainEntity = $manifest->mainObject['entity'];
        $mainTable = null;

        foreach ($manifest->entities() as $entity) {
            if (($entity['key'] ?? null) === $mainEntity) {
                $mainTable = is_string($entity['table_name'] ?? null) ? $entity['table_name'] : $mainEntity;
                break;
            }
        }

        $counts = [
            'tables' => count($manifest->entities()),
            'roles' => count($manifest->roles()),
            'forms' => count($forms),
            'automations' => count($manifest->automations()),
            'agents' => count($manifest->agents()),
            'dashboards' => count($dashboards),
            'dictionaries' => count($manifest->dictionaries()),
        ];

        return (array) $this->paths->redact([
            'pack_id' => $row->pack_id,
            'name' => (string) PackI18n::t($row->name),
            'version' => $row->version,
            'description' => (string) PackI18n::t($manifest->description),
            'status' => $row->status,
            'core_version_range' => $row->core_version_range,
            'schema_compat' => $manifest->schemaCompat,
            'manifest_checksum' => $row->manifest_checksum,
            'main_entity' => $mainEntity,
            'main_table' => $mainTable,
            'main_object' => PackI18n::apply($manifest->mainObject, ['label', 'name', 'title', 'description']),
            'capabilities_required' => $manifest->capabilitiesRequired,
            'published_at' => $row->published_at?->toIso8601String(),
            'process' => [
                'main_entity' => $mainEntity,
                'initial' => is_string($states['initial'] ?? null) ? $states['initial'] : null,
                'states' => $stateList,
                'transitions' => $transitions,
            ],
            'resources' => $counts,
            'counts' => $counts,
            'sample' => [
                'form' => $this->firstBrief($forms),
                'dashboard' => $this->firstBrief($dashboards),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(PackRegistry $row): array
    {
        $summary = $this->summary($row);
        $manifest = PackManifestHydrator::hydrate($row);

        $entities = [];

        foreach ($manifest->entities() as $entity) {
            if (! is_string($entity['key'] ?? null)) {
                continue;
            }

            $entities[] = [
                'key' => $entity['key'],
                'table' => is_string($entity['table_name'] ?? null) ? $entity['table_name'] : $entity['key'],
                'code' => is_string($entity['code'] ?? null) ? $entity['code'] : null,
                'fields' => is_array($entity['fields'] ?? null) ? count($entity['fields']) : 0,
            ];
        }

        $summary['detail'] = [
            'entities' => $entities,
            'roles' => $this->brief($manifest->roles()),
            'forms' => $this->brief($manifest->forms()),
            'automations' => $this->brief($manifest->automations()),
            'agents' => $this->brief($manifest->agents()),
            'dashboards' => $this->brief($manifest->dashboards()),
            'dictionaries' => $this->brief($manifest->dictionaries()),
            'coding_rules' => $this->brief($manifest->codingRules()),
        ];

        return (array) $this->paths->redact($summary);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{code: string, name: string}>
     */
    private function brief(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            $code = $item['code'] ?? $item['key'] ?? null;

            if (! is_string($code) || $code === '') {
                continue;
            }

            $result[] = [
                'code' => $code,
                'name' => is_string($item['name'] ?? null) ? (string) PackI18n::t($item['name']) : $code,
            ];
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{code: string|null, name: string|null}|null
     */
    private function firstBrief(array $items): ?array
    {
        if ($items === []) {
            return null;
        }

        $first = $items[0];

        return [
            'code' => is_string($first['code'] ?? null) ? $first['code'] : null,
            'name' => is_string($first['name'] ?? null) ? (string) PackI18n::t($first['name']) : null,
        ];
    }
}
