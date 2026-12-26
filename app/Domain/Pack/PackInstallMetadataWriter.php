<?php

namespace App\Domain\Pack;

use App\Domain\Config\ConfigService;
use App\Domain\Config\DictionaryService;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\SysRole;
use InvalidArgumentException;
use RuntimeException;

/**
 * Writes all core metadata for one install inside the caller's transaction.
 *
 * Covers pack_installed_asset (tables, indexes, FK constraints, dictionaries,
 * form/role/automation/agent/dashboard definitions), pack_installed_definition
 * (state/role/form/automation/agent/dashboard/poka_yoke), B3 roles, B19
 * dictionaries, B14 pack coding rules and B14 tenant overrides from
 * params['config']. Any exception aborts the caller transaction.
 *
 * Notification templates (B8) and seed data have no pack contract yet and are
 * intentionally not written here.
 */
final class PackInstallMetadataWriter
{
    public function __construct(
        private readonly ConfigService $configs,
        private readonly DictionaryService $dictionaries,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public function write(
        int $tenantId,
        PackManifest $manifest,
        DdlPlan $plan,
        array $params,
        int $requestedBy,
    ): void {
        $this->writeDdlAssets($tenantId, $manifest, $plan);
        $this->writeDefinitionAssets($tenantId, $manifest);
        $this->writeDefinitions($tenantId, $manifest);
        $this->writeRoles($tenantId, $manifest);
        $this->writeDictionaries($tenantId, $manifest);
        $this->writeCodingRules($tenantId, $manifest, $requestedBy);
        $this->writeTenantConfigOverrides($tenantId, $params, $requestedBy);
    }

    private function writeDdlAssets(int $tenantId, PackManifest $manifest, DdlPlan $plan): void
    {
        foreach ($plan->tables as $table) {
            $this->writeAsset($tenantId, $manifest, 'table', $table['name'], $plan->schema, $table);
        }

        foreach ($plan->statements as $statement) {
            if (str_contains($statement, ' add constraint ') && str_contains($statement, ' foreign key ')) {
                if (preg_match(
                    '/^alter table "[^"]+"\."([^"]+)" add constraint "([^"]+)" foreign key \("([^"]+)"\) references "[^"]+"\."([^"]+)" /',
                    $statement,
                    $matches,
                ) === 1) {
                    $meta = [
                        'name' => $matches[2],
                        'type' => 'foreign_key',
                        'table' => $matches[1],
                        'columns' => [$matches[3]],
                        'references' => $matches[4],
                    ];
                    $this->writeAsset($tenantId, $manifest, 'constraint', $matches[2], $plan->schema, $meta);
                }

                continue;
            }

            if (preg_match(
                '/^create (unique )?index "([^"]+)" on "[^"]+"\."([^"]+)" \((.+)\)$/',
                $statement,
                $matches,
            ) === 1) {
                preg_match_all('/"([^"]+)"/', $matches[4], $columnMatches);
                $meta = [
                    'name' => $matches[2],
                    'table' => $matches[3],
                    'columns' => $columnMatches[1],
                    'unique' => $matches[1] !== '',
                ];
                $this->writeAsset($tenantId, $manifest, 'index', $matches[2], $plan->schema, $meta);
            }
        }
    }

    private function writeDefinitionAssets(int $tenantId, PackManifest $manifest): void
    {
        foreach ([
            'form' => $manifest->forms(),
            'role' => $manifest->roles(),
            'automation' => $manifest->automations(),
            'agent' => $manifest->agents(),
            'dashboard' => $manifest->dashboards(),
        ] as $assetType => $definitions) {
            foreach ($definitions as $definition) {
                $code = $this->requireString($definition, 'code', ucfirst($assetType));
                $this->writeAsset($tenantId, $manifest, $assetType, $code, null, $definition);
            }
        }
    }

    private function writeDefinitions(int $tenantId, PackManifest $manifest): void
    {
        $states = $manifest->states();
        $mainEntity = $manifest->mainObject['entity'];

        if ($states !== [] && $mainEntity !== '') {
            $this->writeDefinition($tenantId, $manifest, 'state', $mainEntity, $states);
        }

        foreach ([
            'role' => $manifest->roles(),
            'form' => $manifest->forms(),
            'automation' => $manifest->automations(),
            'agent' => $manifest->agents(),
            'dashboard' => $manifest->dashboards(),
        ] as $defType => $definitions) {
            foreach ($definitions as $definition) {
                $code = $this->fitCode($this->requireString($definition, 'code', ucfirst($defType)));
                $this->writeDefinition($tenantId, $manifest, $defType, $code, $definition);
            }
        }

        $seen = [];
        $index = 0;

        foreach ($manifest->pokaYoke() as $rule) {
            $rawCode = $rule['code'] ?? null;
            $code = is_string($rawCode) && trim($rawCode) !== '' ? $rawCode : 'poka_yoke';
            $code = $this->uniqueCode($code, $index, $seen);
            $this->writeDefinition($tenantId, $manifest, 'poka_yoke', $code, $rule);
            $index++;
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function writeDefinition(
        int $tenantId,
        PackManifest $manifest,
        string $defType,
        string $code,
        array $body,
    ): void {
        PackInstalledDefinition::query()->updateOrCreate(
            ['tenant_id' => $tenantId, 'def_type' => $defType, 'code' => $code],
            [
                'pack_id' => $manifest->packId,
                'pack_version' => $manifest->version,
                'body_json' => $body,
                'checksum' => PackManifest::checksumFor($body),
            ],
        );
    }

    private function writeRoles(int $tenantId, PackManifest $manifest): void
    {
        foreach ($manifest->roles() as $role) {
            $code = $this->requireString($role, 'code', 'Role');
            $name = $this->requireString($role, 'name', "Role [{$code}]");
            $archetype = $this->requireString($role, 'archetype', "Role [{$code}]");
            $permissions = $role['permissions'] ?? [];
            $permissions = is_array($permissions) && ($permissions === [] || ! array_is_list($permissions))
                ? $permissions
                : throw new InvalidArgumentException("Role [{$code}] permissions must be a mapping.");
            $dataScope = $role['data_scope'] ?? null;
            $dataScope = is_array($dataScope) && ($dataScope === [] || ! array_is_list($dataScope))
                ? $dataScope
                : ['type' => 'self'];

            if (array_key_exists('dynamic_rules', $role)
                && $role['dynamic_rules'] !== null
                && ! is_array($role['dynamic_rules'])) {
                throw new InvalidArgumentException("Role [{$code}] dynamic_rules must be an array or null.");
            }

            $dynamicRules = array_key_exists('dynamic_rules', $role) && is_array($role['dynamic_rules'])
                ? $role['dynamic_rules']
                : null;
            $isReadonly = ($role['is_readonly'] ?? false) === true || $archetype === 'observer';

            $existing = SysRole::query()
                ->where('tenant_id', $tenantId)
                ->where('role_code', $code)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->pack_id !== $manifest->packId) {
                throw new RuntimeException(
                    "Role [{$code}] already exists for tenant [{$tenantId}] and is not owned by pack [{$manifest->packId}]."
                );
            }

            $row = $existing ?? new SysRole;
            $row->fill([
                'tenant_id' => $tenantId,
                'role_code' => $code,
                'name' => $name,
                'archetype' => $archetype,
                'pack_id' => $manifest->packId,
                'pack_version' => $manifest->version,
                'permissions' => $permissions,
                'data_scope' => $dataScope,
                'dynamic_rules' => $dynamicRules,
                'is_readonly' => $isReadonly,
                'enabled' => true,
            ]);
            $row->save();
        }
    }

    private function writeDictionaries(int $tenantId, PackManifest $manifest): void
    {
        foreach ($manifest->dictionaries() as $dictionary) {
            $dictCode = $this->requireString($dictionary, 'code', 'Dictionary');
            $items = $dictionary['items'] ?? null;

            if (! is_array($items) || ! array_is_list($items)) {
                throw new InvalidArgumentException("Dictionary [{$dictCode}] items must be a list.");
            }

            $count = 0;

            foreach ($items as $index => $item) {
                if (! is_array($item)) {
                    throw new InvalidArgumentException("Dictionary [{$dictCode}] item [{$index}] must be a mapping.");
                }

                $itemCode = $this->requireString($item, 'code', "Dictionary [{$dictCode}] item");
                $label = $item['label'] ?? null;

                if (! is_string($label)) {
                    throw new InvalidArgumentException("Dictionary [{$dictCode}] item [{$itemCode}] label must be a string.");
                }

                $this->dictionaries->upsertItem($tenantId, $dictCode, $itemCode, $label, [
                    'sort' => $index,
                    'source' => DictionaryService::SOURCE_PACK,
                    'packId' => $manifest->packId,
                ]);
                $count++;
            }

            $this->writeAsset($tenantId, $manifest, 'dictionary', $dictCode, null, [
                'code' => $dictCode,
                'name' => is_string($dictionary['name'] ?? null) ? $dictionary['name'] : $dictCode,
                'items' => $count,
            ]);
        }
    }

    private function writeCodingRules(int $tenantId, PackManifest $manifest, int $requestedBy): void
    {
        foreach ($manifest->codingRules() as $rule) {
            $ruleKey = $this->requireString($rule, 'key', 'Coding rule');
            $this->configs->set(
                $tenantId,
                ConfigService::SCOPE_PACK,
                $manifest->packId,
                'coding.'.$ruleKey,
                $rule,
                $requestedBy > 0 ? $requestedBy : null,
                "Pack {$manifest->packId} coding rule [{$ruleKey}]",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function writeTenantConfigOverrides(int $tenantId, array $params, int $requestedBy): void
    {
        $config = $params['config'] ?? [];

        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new InvalidArgumentException('Install param [config] must be a key-value map.');
        }

        foreach ($config as $key => $value) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Install param [config] keys must be non-empty strings.');
            }

            if (str_starts_with($key, 'llm.')) {
                throw new InvalidArgumentException(
                    "Install param [config] must not write LLM key [{$key}]; LLM provider keys are managed through LLM config and pack-params."
                );
            }

            $this->configs->set(
                $tenantId,
                ConfigService::SCOPE_TENANT,
                null,
                $key,
                $value,
                $requestedBy > 0 ? $requestedBy : null,
                "Tenant override from pack install [{$key}]",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function writeAsset(
        int $tenantId,
        PackManifest $manifest,
        string $assetType,
        string $assetKey,
        ?string $schemaName,
        array $meta,
    ): void {
        PackInstalledAsset::create([
            'tenant_id' => $tenantId,
            'pack_id' => $manifest->packId,
            'pack_version' => $manifest->version,
            'asset_type' => $assetType,
            'asset_key' => $assetKey,
            'schema_name' => $schemaName,
            'checksum' => PackManifest::checksumFor($meta),
            'meta' => $meta,
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function requireString(array $row, string $key, string $label): string
    {
        $value = $row[$key] ?? null;

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$label} must declare a non-empty string [{$key}].");
        }

        return $value;
    }

    private function fitCode(string $code): string
    {
        return strlen($code) > 64 ? substr($code, 0, 64) : $code;
    }

    /**
     * @param  array<string, true>  $seen
     */
    private function uniqueCode(string $code, int $index, array &$seen): string
    {
        $candidate = $this->fitCode($code);
        $attempt = 1;

        while (isset($seen[$candidate])) {
            $suffix = '_'.($index + $attempt);
            $candidate = substr($candidate, 0, 64 - strlen($suffix)).$suffix;
            $attempt++;
        }

        $seen[$candidate] = true;

        return $candidate;
    }
}
