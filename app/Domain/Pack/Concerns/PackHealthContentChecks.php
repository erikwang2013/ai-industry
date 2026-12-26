<?php

namespace App\Domain\Pack\Concerns;

use App\Domain\Pack\PackManifest;
use App\Models\DictionaryItem;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\SysConfig;
use App\Models\SysRole;
use Throwable;

/**
 * Role, definition, dictionary and config health checks used by PackHealthChecker.
 */
trait PackHealthContentChecks
{
    /**
     * @param  array<string, array<string, PackInstalledAsset>>  $assetsByType
     * @return list<string>
     */
    private function roleProblems(int $tenantId, string $packId, array $assetsByType, ?PackManifest $manifest): array
    {
        $problems = [];
        $roleAssets = $assetsByType['role'] ?? [];

        foreach (array_keys($roleAssets) as $code) {
            $role = SysRole::query()
                ->where('tenant_id', $tenantId)
                ->where('role_code', $code)
                ->first();

            if (! $role instanceof SysRole || ! $role->enabled) {
                $problems[] = "Role [{$code}] is missing or disabled for tenant [{$tenantId}].";

                continue;
            }

            if ($role->pack_id !== $packId) {
                $problems[] = "Role [{$code}] is not owned by pack [{$packId}].";
            }
        }

        if ($manifest !== null) {
            foreach ($manifest->roles() as $role) {
                $code = is_string($role['code'] ?? null) ? $role['code'] : null;

                if ($code !== null && ! isset($roleAssets[$code])) {
                    $problems[] = "Manifest role [{$code}] is missing from installed assets.";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  iterable<PackInstalledDefinition>  $definitions
     * @param  array<string, array<string, PackInstalledDefinition>>  $definitionsByType
     * @param  array<string, array<string, PackInstalledAsset>>  $assetsByType
     * @param  list<string>  $entityKeys
     * @return list<string>
     */
    private function definitionProblems(
        string $packVersion,
        iterable $definitions,
        array $definitionsByType,
        array $assetsByType,
        ?PackManifest $manifest,
        array $entityKeys,
    ): array {
        $problems = [];

        foreach ($definitions as $definition) {
            $label = "{$definition->def_type}:{$definition->code}";

            if ($definition->pack_version !== $packVersion) {
                $problems[] = "Definition [{$label}] belongs to pack version [{$definition->pack_version}], expected [{$packVersion}].";
            }

            $body = $definition->body_json;

            if ($body === []) {
                $problems[] = "Definition [{$label}] has an empty body_json.";

                continue;
            }

            try {
                $expectedChecksum = PackManifest::checksumFor($body);
            } catch (Throwable $error) {
                $problems[] = "Definition [{$label}] checksum failed: {$error->getMessage()}";

                continue;
            }

            if ($definition->checksum !== $expectedChecksum) {
                $problems[] = "Definition [{$label}] checksum mismatch.";
            }

            $problem = $this->definitions->validate($definition->def_type, $definition->code, $body, $entityKeys);

            if ($problem !== null) {
                $problems[] = "Definition [{$label}] {$problem}";
            }
        }

        foreach (['form', 'role', 'automation', 'agent', 'dashboard'] as $type) {
            foreach (array_keys($assetsByType[$type] ?? []) as $code) {
                if (! isset($definitionsByType[$type][$code])) {
                    $problems[] = "Missing definition [{$type}:{$code}].";
                }
            }
        }

        if ($manifest !== null) {
            $manifestGroups = [
                'form' => $manifest->forms(),
                'role' => $manifest->roles(),
                'automation' => $manifest->automations(),
                'agent' => $manifest->agents(),
                'dashboard' => $manifest->dashboards(),
            ];

            foreach ($manifestGroups as $type => $group) {
                foreach ($group as $item) {
                    $code = is_string($item['code'] ?? null) ? $item['code'] : null;

                    if ($code === null) {
                        continue;
                    }

                    if (! isset($assetsByType[$type][$code])) {
                        $problems[] = "Manifest {$type} [{$code}] is missing from installed assets.";
                    }

                    if (! isset($definitionsByType[$type][$code])) {
                        $problems[] = "Missing definition [{$type}:{$code}].";
                    }
                }
            }

            $mainEntity = $manifest->mainObject['entity'];

            if ($manifest->states() !== [] && $mainEntity !== '' && ! isset($definitionsByType['state'][$mainEntity])) {
                $problems[] = "Missing state definition [state:{$mainEntity}].";
            }

            if (count($manifest->pokaYoke()) > count($definitionsByType['poka_yoke'] ?? [])) {
                $problems[] = 'Installed poka_yoke definitions are fewer than the manifest rules.';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, array<string, PackInstalledAsset>>  $assetsByType
     * @return list<string>
     */
    private function dictionaryProblems(int $tenantId, array $assetsByType, ?PackManifest $manifest): array
    {
        $problems = [];
        $dictionaryAssets = $assetsByType['dictionary'] ?? [];

        foreach ($dictionaryAssets as $code => $asset) {
            $meta = is_array($asset->meta) ? $asset->meta : [];
            $expected = is_int($meta['items'] ?? null) ? $meta['items'] : 0;
            $actual = DictionaryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('dict_code', $code)
                ->where('status', 'enabled')
                ->count();

            if ($actual < $expected) {
                $problems[] = "Dictionary [{$code}] has {$actual} enabled items, expected at least {$expected}.";
            }
        }

        if ($manifest !== null) {
            foreach ($manifest->dictionaries() as $dictionary) {
                $code = is_string($dictionary['code'] ?? null) ? $dictionary['code'] : null;

                if ($code !== null && ! isset($dictionaryAssets[$code])) {
                    $problems[] = "Dictionary [{$code}] is missing from installed assets.";
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function configProblems(int $tenantId, string $packId, ?PackManifest $manifest): array
    {
        $problems = [];

        if ($manifest === null) {
            return $problems;
        }

        foreach ($manifest->codingRules() as $rule) {
            $key = is_string($rule['key'] ?? null) ? $rule['key'] : null;

            if ($key === null || $key === '') {
                continue;
            }

            $configKey = 'coding.'.$key;
            $exists = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->where('config_key', $configKey)
                ->where(function ($query) use ($packId): void {
                    $query->where(function ($tenantQuery): void {
                        $tenantQuery->where('scope', 'tenant')->whereNull('pack_id');
                    })->orWhere(function ($packQuery) use ($packId): void {
                        $packQuery->where('scope', 'pack')->where('pack_id', $packId);
                    });
                })
                ->exists();

            if (! $exists) {
                $problems[] = "Coding rule [{$configKey}] is missing from configuration.";
            }
        }

        return $problems;
    }
}
