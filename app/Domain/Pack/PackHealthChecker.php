<?php

namespace App\Domain\Pack;

use App\Domain\Pack\Concerns\PackHealthContentChecks;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * INIT8 read-only self-check of a tenant's installed pack: schema, tables,
 * columns, indexes, constraints, roles, definition bodies, dictionary items
 * and coding-rule config. Never throws and never mutates B1/B5 state.
 *
 * @phpstan-type HealthCheck array{name: string, ok: bool, detail?: string}
 * @phpstan-type HealthReport array{
 *     ok: bool,
 *     tenant_id: int,
 *     pack_id: string|null,
 *     pack_version: string|null,
 *     binding_status: string|null,
 *     checks: list<HealthCheck>,
 *     errors: list<string>,
 *     checked_at: string
 * }
 */
final class PackHealthChecker
{
    use PackHealthContentChecks;

    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly PackDefinitionValidator $definitions,
        private readonly PathRedactor $paths,
        private readonly PackHealthInspector $inspector,
    ) {}

    /**
     * @return HealthReport
     */
    public function check(int $tenantId): array
    {
        $checks = [];
        $errors = [];
        $packId = null;
        $packVersion = null;
        $bindingStatus = null;

        try {
            $tenant = SysTenant::query()->find($tenantId);

            if (! $tenant instanceof SysTenant) {
                $message = "Tenant [{$tenantId}] does not exist.";
                $checks[] = ['name' => 'tenant', 'ok' => false, 'detail' => $message];

                return $this->report($tenantId, null, null, null, $checks, [$message]);
            }

            $checks[] = ['name' => 'tenant', 'ok' => true, 'detail' => "status={$tenant->status}"];

            $binding = TenantPackBinding::query()
                ->where('tenant_id', $tenantId)
                ->orderByDesc('id')
                ->first();

            if (! $binding instanceof TenantPackBinding) {
                $message = "Tenant [{$tenantId}] has no pack binding.";
                $checks[] = ['name' => 'binding', 'ok' => false, 'detail' => $message];

                return $this->report($tenantId, null, null, null, $checks, [$message]);
            }

            $packId = $binding->pack_id;
            $packVersion = $binding->pack_version;
            $bindingStatus = $binding->binding_status;
            $schema = $this->schemas->tenantSchema($tenantId);

            $this->section('binding', function () use ($binding, $schema): array {
                $problems = [];

                if (! in_array($binding->binding_status, ['installing', 'active', 'frozen'], true)) {
                    $problems[] = "Binding [{$binding->id}] status [{$binding->binding_status}] is not installing/active.";
                }

                if ($binding->schema_name !== $schema) {
                    $problems[] = "Binding schema [{$binding->schema_name}] does not match tenant schema [{$schema}].";
                }

                $snapshot = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];

                if (! is_string($snapshot['manifest_checksum'] ?? null) || $snapshot['manifest_checksum'] === '') {
                    $problems[] = 'Binding config_snapshot is missing manifest_checksum.';
                }

                return $problems;
            }, $checks, $errors);

            $registry = PackRegistry::query()
                ->where('pack_id', $packId)
                ->where('version', $packVersion)
                ->first();
            $manifest = null;

            $this->section('manifest', function () use ($binding, $registry, &$manifest): array {
                if (! $registry instanceof PackRegistry) {
                    return ["Pack [{$binding->pack_id} v{$binding->pack_version}] is not present in pack registry."];
                }

                $problems = [];
                $manifest = PackManifestHydrator::hydrate($registry);
                $snapshot = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
                $snapshotChecksum = is_string($snapshot['manifest_checksum'] ?? null) ? $snapshot['manifest_checksum'] : null;

                if ($snapshotChecksum !== $registry->manifest_checksum) {
                    $problems[] = 'Binding manifest checksum does not match published pack checksum.';
                }

                if ($registry->manifest_checksum === '' || $manifest->manifestChecksum !== $registry->manifest_checksum) {
                    $problems[] = 'Published pack manifest checksum mismatch.';
                }

                return $problems;
            }, $checks, $errors);

            $assets = PackInstalledAsset::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $packId)
                ->where('pack_version', $packVersion)
                ->orderBy('id')
                ->get();
            $definitions = PackInstalledDefinition::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $packId)
                ->orderBy('id')
                ->get();

            $assetsByType = [];

            foreach ($assets as $asset) {
                $assetsByType[$asset->asset_type][$asset->asset_key] = $asset;
            }

            $definitionsByType = [];

            foreach ($definitions as $definition) {
                $definitionsByType[$definition->def_type][$definition->code] = $definition;
            }

            $schemaExists = false;
            $schemaError = null;

            try {
                $schemaExists = $this->schemas->schemaExists($schema);

                if (! $schemaExists) {
                    $schemaError = "Schema [{$schema}] does not exist.";
                }
            } catch (Throwable $error) {
                $schemaError = $error->getMessage() !== '' ? $error->getMessage() : $error::class;
            }

            if ($schemaError === null) {
                $checks[] = ['name' => 'schema', 'ok' => true];
            } else {
                $schemaError = (string) $this->paths->redact($schemaError);
                $checks[] = ['name' => 'schema', 'ok' => false, 'detail' => $schemaError];
                $errors[] = "[schema] {$schemaError}";
            }

            $manifestTables = $this->inspector->manifestTables($manifest);

            $this->section('tables', function () use ($schema, $schemaExists, $assetsByType, $manifestTables): array {
                if (! $schemaExists) {
                    return ["Schema [{$schema}] does not exist."];
                }

                $problems = [];
                $existing = array_flip($this->schemas->listTables($schema));
                $tables = $assetsByType['table'] ?? [];

                if ($tables === []) {
                    $problems[] = 'No pack table assets are registered.';
                }

                foreach (array_keys($tables) as $table) {
                    if (! isset($existing[$table])) {
                        $problems[] = "Missing table [{$table}] in schema [{$schema}].";
                    }
                }

                foreach (array_keys($manifestTables) as $table) {
                    if (! isset($existing[$table])) {
                        $problems[] = "Missing table [{$table}] in schema [{$schema}].";
                    }
                }

                return $problems;
            }, $checks, $errors);

            $this->section('columns', function () use ($schema, $schemaExists, $assetsByType, $manifestTables): array {
                if (! $schemaExists) {
                    return ["Schema [{$schema}] does not exist."];
                }

                $problems = [];
                $columnsByTable = $this->inspector->columnsByTable($schema);

                foreach (($assetsByType['table'] ?? []) as $table => $asset) {
                    $checksumProblem = $this->inspector->checksumProblem($asset);

                    if ($checksumProblem !== null) {
                        $problems[] = $checksumProblem;
                    }

                    $meta = is_array($asset->meta) ? $asset->meta : [];
                    $expected = $meta['columns'] ?? null;

                    if (! isset($columnsByTable[$table])) {
                        $problems[] = "Missing table [{$table}] in schema [{$schema}].";

                        continue;
                    }

                    if (is_int($expected) && count($columnsByTable[$table]) !== $expected) {
                        $problems[] = "Table [{$table}] column count mismatch (expected {$expected}, found ".count($columnsByTable[$table]).').';
                    }
                }

                foreach ($manifestTables as $table => $fields) {
                    if (! isset($columnsByTable[$table])) {
                        continue;
                    }

                    foreach ($fields as $field) {
                        if (! isset($columnsByTable[$table][$field])) {
                            $problems[] = "Missing column [{$table}.{$field}] in schema [{$schema}].";
                        }
                    }

                    foreach (EntityDefinition::SYSTEM_COLUMNS as $systemColumn) {
                        if (! isset($columnsByTable[$table][$systemColumn])) {
                            $problems[] = "Missing column [{$table}.{$systemColumn}] in schema [{$schema}].";
                        }
                    }
                }

                return $problems;
            }, $checks, $errors);

            $this->section('indexes', function () use ($schema, $schemaExists, $assetsByType): array {
                $problems = [];

                foreach (($assetsByType['index'] ?? []) as $asset) {
                    $checksumProblem = $this->inspector->checksumProblem($asset);

                    if ($checksumProblem !== null) {
                        $problems[] = $checksumProblem;
                    }
                }

                if (! $schemaExists) {
                    return ["Schema [{$schema}] does not exist."];
                }

                $actual = $this->inspector->actualIndexes($schema);

                foreach (($assetsByType['index'] ?? []) as $asset) {
                    $meta = is_array($asset->meta) ? $asset->meta : [];
                    $name = is_string($meta['name'] ?? null) ? $meta['name'] : $asset->asset_key;
                    $table = is_string($meta['table'] ?? null) ? $meta['table'] : '';
                    $key = $table.'.'.$name;

                    if (! array_key_exists($key, $actual)) {
                        $problems[] = "Missing index [{$name}] on table [{$table}] in schema [{$schema}].";

                        continue;
                    }

                    if ($actual[$key] !== (($meta['unique'] ?? false) === true)) {
                        $problems[] = "Index [{$name}] on table [{$table}] has a uniqueness mismatch.";
                    }
                }

                return $problems;
            }, $checks, $errors);

            $this->section('constraints', function () use ($schema, $schemaExists, $assetsByType): array {
                $problems = [];

                foreach (($assetsByType['constraint'] ?? []) as $asset) {
                    $checksumProblem = $this->inspector->checksumProblem($asset);

                    if ($checksumProblem !== null) {
                        $problems[] = $checksumProblem;
                    }
                }

                if (! $schemaExists) {
                    return ["Schema [{$schema}] does not exist."];
                }

                $actual = $this->inspector->actualConstraints($schema);

                foreach (($assetsByType['constraint'] ?? []) as $asset) {
                    $meta = is_array($asset->meta) ? $asset->meta : [];
                    $name = is_string($meta['name'] ?? null) ? $meta['name'] : $asset->asset_key;
                    $table = is_string($meta['table'] ?? null) ? $meta['table'] : '';

                    if (! isset($actual[$table.'.'.$name])) {
                        $problems[] = "Missing constraint [{$name}] on table [{$table}] in schema [{$schema}].";
                    }
                }

                return $problems;
            }, $checks, $errors);

            $this->section('roles', fn (): array => $this->roleProblems($tenantId, $packId, $assetsByType, $manifest), $checks, $errors);

            $entityKeys = [];

            if ($manifest !== null) {
                foreach ($manifest->entities() as $entity) {
                    if (is_string($entity['key'] ?? null) && $entity['key'] !== '') {
                        $entityKeys[] = $entity['key'];
                    }
                }
            }

            $this->section('definitions', fn (): array => $this->definitionProblems($packVersion, $definitions, $definitionsByType, $assetsByType, $manifest, $entityKeys), $checks, $errors);

            $this->section('dictionaries', fn (): array => $this->dictionaryProblems($tenantId, $assetsByType, $manifest), $checks, $errors);

            $this->section('config', fn (): array => $this->configProblems($tenantId, $packId, $manifest), $checks, $errors);
        } catch (Throwable $error) {
            $message = (string) $this->paths->redact($error->getMessage() !== '' ? $error->getMessage() : $error::class);
            $checks[] = ['name' => 'internal', 'ok' => false, 'detail' => $message];
            $errors[] = "[internal] {$message}";
        }

        return $this->report($tenantId, $packId, $packVersion, $bindingStatus, $checks, $errors);
    }

    /**
     * @param  list<HealthCheck>  $checks
     * @param  list<string>  $errors
     * @param  callable(): list<string>  $callback
     */
    private function section(string $name, callable $callback, array &$checks, array &$errors): void
    {
        try {
            $problems = $callback();
        } catch (Throwable $error) {
            $problems = [$error->getMessage() !== '' ? $error->getMessage() : $error::class];
        }

        $problems = array_map(
            fn (string $problem): string => (string) $this->paths->redact($problem),
            $problems,
        );

        if ($problems === []) {
            $checks[] = ['name' => $name, 'ok' => true];

            return;
        }

        $checks[] = ['name' => $name, 'ok' => false, 'detail' => $problems[0]];

        foreach ($problems as $problem) {
            $errors[] = "[{$name}] {$problem}";
        }
    }

    /**
     * @param  list<HealthCheck>  $checks
     * @param  list<string>  $errors
     * @return HealthReport
     */
    private function report(
        int $tenantId,
        ?string $packId,
        ?string $packVersion,
        ?string $bindingStatus,
        array $checks,
        array $errors,
    ): array {
        $errors = array_map(
            fn (string $error): string => (string) $this->paths->redact($error),
            $errors,
        );

        return [
            'ok' => $errors === [] && $checks !== [],
            'tenant_id' => $tenantId,
            'pack_id' => $packId,
            'pack_version' => $packVersion,
            'binding_status' => $bindingStatus,
            'checks' => $checks,
            'errors' => $errors,
            'checked_at' => Carbon::now()->toIso8601String(),
        ];
    }
}
