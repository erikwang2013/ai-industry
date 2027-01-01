<?php

namespace App\Domain\Pack;

use App\Domain\Meta\FieldTypeMapper;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\SchemaManager;
use Composer\Semver\Comparator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Executes declarative pack migration steps inside a tenant schema transaction.
 *
 * Blocks are ordered by SemVer and executed in manifest-file order; each step
 * runs in its own savepoint and is logged. Any failure rolls back the whole
 * run and throws a MigrationException carrying the partial migration_log.
 * Steps are validated up front (identifiers, field types, column references);
 * raw SQL is never accepted. The declarative data_map step is rejected with
 * UnsupportedMigrationStepException because mappings require manual review.
 *
 * @phpstan-type LogEntry array{version: string, index: int, type: string, status: string, message: string, duration_ms: int}
 */
final class MigrationRunner
{
    private readonly FieldTypeMapper $fieldTypes;

    private readonly MigrationStepValidator $validator;

    private readonly MigrationStepExecutor $executor;

    public function __construct(
        ?FieldTypeMapper $fieldTypes = null,
        ?MigrationStepValidator $validator = null,
        ?MigrationStepExecutor $executor = null,
    ) {
        $this->fieldTypes = $fieldTypes ?? new FieldTypeMapper;
        $this->validator = $validator ?? new MigrationStepValidator($this->fieldTypes);
        $this->executor = $executor ?? new MigrationStepExecutor($this->fieldTypes);
    }

    /**
     * Runs all migration blocks with version > $fromVersion (all when null).
     *
     * @return list<LogEntry>
     */
    public function run(
        PackManifest $manifest,
        string $schema,
        int $tenantId,
        ?string $connection = null,
        ?string $fromVersion = null,
    ): array {
        SqlNaming::assertSchemaName($schema);

        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        if ($fromVersion !== null && preg_match(PackManifestValidator::SEMVER_PATTERN, $fromVersion) !== 1) {
            throw new InvalidArgumentException("fromVersion [{$fromVersion}] must be valid SemVer.");
        }

        $prepared = $this->prepareExecutable($manifest, $fromVersion, $connection);
        $tables = $prepared['tables'];
        $columns = $prepared['columns'];
        $executable = $prepared['executable'];

        $db = DB::connection($connection);

        $packId = $manifest->packId;
        /** @var list<LogEntry> $log */
        $log = [];
        $stateColumns = $columns;
        $currentVersion = null;
        $currentIndex = null;
        $currentType = null;

        try {
            $db->transaction(function () use (
                $db,
                $executable,
                $schema,
                $tenantId,
                $packId,
                $tables,
                &$stateColumns,
                &$log,
                &$currentVersion,
                &$currentIndex,
                &$currentType,
            ): void {
                foreach ($executable as $block) {
                    foreach ($block['steps'] as $index => $step) {
                        $type = is_string($step['type'] ?? null) ? $step['type'] : '';
                        $currentVersion = $block['version'];
                        $currentIndex = $index;
                        $currentType = $type;
                        $started = hrtime(true);

                        try {
                            $message = $db->transaction(function () use (
                                $db,
                                $step,
                                $type,
                                $schema,
                                $tenantId,
                                $packId,
                                $tables,
                                &$stateColumns,
                            ): string {
                                return $this->executor->execute(
                                    $step,
                                    $type,
                                    $schema,
                                    $tenantId,
                                    $packId,
                                    $tables,
                                    $stateColumns,
                                    $db,
                                );
                            });

                            $log[] = [
                                'version' => $block['version'],
                                'index' => $index,
                                'type' => $type,
                                'status' => 'ok',
                                'message' => $message,
                                'duration_ms' => $this->elapsedMs($started),
                            ];
                        } catch (Throwable $e) {
                            $log[] = [
                                'version' => $block['version'],
                                'index' => $index,
                                'type' => $type,
                                'status' => 'failed',
                                'message' => $e->getMessage(),
                                'duration_ms' => $this->elapsedMs($started),
                            ];

                            throw $e;
                        }
                    }
                }
            });
        } catch (UnsupportedMigrationStepException $e) {
            throw new UnsupportedMigrationStepException(
                $e->unsupportedType,
                $e->getMessage(),
                $log,
                $currentVersion,
                $currentIndex,
                $currentType,
                $e,
            );
        } catch (Throwable $e) {
            $message = $e->getMessage() !== '' ? $e->getMessage() : 'Migration step failed.';

            throw new MigrationException($message, $log, $currentVersion, $currentIndex, $currentType, $e);
        }

        return $log;
    }

    /**
     * Validates executable migration blocks without touching the database and
     * returns the steps that would run.
     *
     * @return list<array<string, mixed>>
     */
    public function preview(
        PackManifest $manifest,
        ?string $fromVersion = null,
        ?string $connection = null,
    ): array {
        if ($fromVersion !== null && preg_match(PackManifestValidator::SEMVER_PATTERN, $fromVersion) !== 1) {
            throw new InvalidArgumentException("fromVersion [{$fromVersion}] must be valid SemVer.");
        }

        $prepared = $this->prepareExecutable($manifest, $fromVersion, $connection);
        $steps = [];

        foreach ($prepared['executable'] as $block) {
            foreach ($block['steps'] as $index => $step) {
                $type = is_string($step['type'] ?? null) ? $step['type'] : '';
                $entry = [
                    'version' => $block['version'],
                    'index' => $index,
                    'type' => $type,
                    'status' => $type === 'data_map' ? 'manual_review' : 'ready',
                    'detail' => MigrationStepDescriber::describe($type, $step),
                ];

                foreach (['entity', 'dict_code', 'item_code', 'name'] as $key) {
                    if (is_string($step[$key] ?? null)) {
                        $entry[$key] = $step[$key];
                    }
                }

                if (is_array($step['field'] ?? null) && is_string($step['field']['key'] ?? null)) {
                    $entry['field'] = $step['field']['key'];
                } elseif (is_string($step['field'] ?? null)) {
                    $entry['field'] = $step['field'];
                }

                if (is_array($step['columns'] ?? null)) {
                    $entry['columns'] = array_values(array_filter($step['columns'], 'is_string'));
                }

                $steps[] = $entry;
            }
        }

        return $steps;
    }

    /**
     * @return array{
     *     tables: array<string, string>,
     *     columns: array<string, array<string, true>>,
     *     executable: list<array{version: string, steps: list<array<string, mixed>>}>
     * }
     */
    private function prepareExecutable(PackManifest $manifest, ?string $fromVersion, ?string $connection): array
    {
        $resolved = $this->entities($manifest);
        $tables = $resolved['tables'];
        $columns = $resolved['columns'];
        $tablesByName = $resolved['tablesByName'];

        $stepsWhitelist = $this->stepsWhitelist();
        $blocks = (new MigrationBlockParser)->parse($manifest);
        $validationColumns = $columns;
        $manifestColumns = $columns;
        $migrated = [];
        $executable = [];

        foreach ($blocks as $block) {
            // Blocks newer than the manifest version describe a future release
            // and must never run during install/upgrade of the current version.
            if (Comparator::greaterThan($block['version'], $manifest->version)) {
                continue;
            }

            $skip = $fromVersion !== null && ! Comparator::greaterThan($block['version'], $fromVersion);
            $blockVersion = $block['version'];
            $withinManifest = $this->versionLte($blockVersion, $manifest->version);

            if ($skip) {
                foreach ($block['steps'] as $index => $step) {
                    $this->assertStepBasics($step, $blockVersion, $index, $stepsWhitelist);

                    if (($step['type'] ?? null) === 'add_column') {
                        $entity = $step['entity'] ?? null;
                        $field = $step['field'] ?? null;
                        $fieldKey = is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : null;

                        // Target manifests carry the final schema; add_column steps at or below
                        // the manifest version describe fields already part of that schema.
                        if ($withinManifest && is_string($entity) && $fieldKey !== null
                            && isset($manifestColumns[$entity][$fieldKey])) {
                            $migrated[$entity][$fieldKey] = true;

                            continue;
                        }

                        $this->validator->recordSkippedAddColumn($step, $tables, $validationColumns);
                    }
                }

                continue;
            }

            foreach ($block['steps'] as $index => $step) {
                $type = $this->assertStepBasics($step, $blockVersion, $index, $stepsWhitelist);

                if ($type === 'add_column' && $withinManifest) {
                    $entity = $step['entity'] ?? null;
                    $field = $step['field'] ?? null;
                    $fieldKey = is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : null;

                    if (is_string($entity) && $fieldKey !== null
                        && isset($manifestColumns[$entity][$fieldKey])
                        && ! isset($migrated[$entity][$fieldKey])) {
                        unset($validationColumns[$entity][$fieldKey]);
                        $migrated[$entity][$fieldKey] = true;
                    }
                }

                $this->validator->validate(
                    $type,
                    $step,
                    $blockVersion,
                    $index,
                    $tables,
                    $validationColumns,
                    $tablesByName,
                    $manifest->packId,
                );
            }

            $executable[] = $block;
        }

        foreach ($tables as $table) {
            SqlNaming::assertTableFits($table, $connection);
        }

        return [
            'tables' => $tables,
            'columns' => $columns,
            'executable' => $executable,
        ];
    }

    /**
     * @return array{
     *     tables: array<string, string>,
     *     columns: array<string, array<string, true>>,
     *     tablesByName: array<string, string>
     * }
     */
    private function entities(PackManifest $manifest): array
    {
        $tables = [];
        $columns = [];
        $tablesByName = [];

        foreach ($manifest->entities() as $index => $raw) {
            $key = $raw['key'] ?? null;

            if (! is_string($key)) {
                throw new InvalidArgumentException("Entity at index [{$index}] must declare a string key.");
            }

            SchemaManager::assertIdentifier($key, 'entity key');

            if (isset($tables[$key])) {
                throw new InvalidArgumentException("Duplicate entity key [{$key}].");
            }

            $table = array_key_exists('table_name', $raw) ? $raw['table_name'] : $key;

            if (! is_string($table)) {
                throw new InvalidArgumentException("Entity [{$key}] table_name must be a string.");
            }

            SchemaManager::assertIdentifier($table, 'table name');

            if (isset($tablesByName[$table])) {
                throw new InvalidArgumentException("Duplicate table name [{$table}].");
            }

            $fields = $raw['fields'] ?? null;

            if (! is_array($fields) || ! array_is_list($fields)) {
                throw new InvalidArgumentException("Entity [{$key}] fields must be a list.");
            }

            $fieldColumns = [];

            foreach ($fields as $fieldIndex => $field) {
                if (! is_array($field)) {
                    throw new InvalidArgumentException(
                        "Entity [{$key}] field at index [{$fieldIndex}] must be an array."
                    );
                }

                $column = $field['key'] ?? null;

                if (! is_string($column)) {
                    throw new InvalidArgumentException(
                        "Entity [{$key}] field at index [{$fieldIndex}] must declare a string key."
                    );
                }

                SchemaManager::assertColumnIdentifier($column);

                if (isset($fieldColumns[$column])) {
                    throw new InvalidArgumentException("Duplicate field [{$column}] in entity [{$key}].");
                }

                if (in_array($column, EntityDefinition::SYSTEM_COLUMNS, true)) {
                    continue;
                }

                if (! $this->fieldTypes->isPersisted($field)) {
                    continue;
                }

                $fieldColumns[$column] = true;
            }

            foreach (EntityDefinition::SYSTEM_COLUMNS as $systemColumn) {
                $fieldColumns[$systemColumn] = true;
            }

            $tables[$key] = $table;
            $tablesByName[$table] = $key;
            $columns[$key] = $fieldColumns;
        }

        return ['tables' => $tables, 'columns' => $columns, 'tablesByName' => $tablesByName];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  list<string>  $whitelist
     */
    private function assertStepBasics(array $step, string $version, int $index, array $whitelist): string
    {
        $type = $step['type'] ?? null;

        if (! is_string($type) || ! in_array($type, $whitelist, true)) {
            $label = is_string($type) ? $type : gettype($type);
            throw new InvalidArgumentException(
                "migration [{$version}] step [{$index}]: Step type [{$label}] is not whitelisted."
            );
        }

        if (array_key_exists('sql', $step)) {
            throw new InvalidArgumentException(
                "migration [{$version}] step [{$index}]: Raw SQL is not allowed in migration steps."
            );
        }

        return $type;
    }

    /**
     * @return list<string>
     */
    private function stepsWhitelist(): array
    {
        $configured = config('pack.migration_steps', []);

        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter($configured, 'is_string'));
    }

    private function versionLte(string $left, string $right): bool
    {
        if (preg_match(PackManifestValidator::SEMVER_PATTERN, $left) !== 1
            || preg_match(PackManifestValidator::SEMVER_PATTERN, $right) !== 1) {
            return false;
        }

        return Comparator::lessThanOrEqualTo($left, $right);
    }

    private function elapsedMs(int $started): int
    {
        return (int) intdiv(hrtime(true) - $started, 1_000_000);
    }
}
