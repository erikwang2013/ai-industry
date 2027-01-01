<?php

namespace App\Domain\Pack;

use App\Domain\Query\QueryValue;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\SchemaManager;
use Composer\Semver\Comparator;
use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use JsonException;
use Throwable;

/**
 * Aggregating industry-pack manifest validator (PK-001..PK-020).
 *
 * All errors are collected rather than failing fast so a single run reports
 * every problem in the manifest and referenced files. File loading problems
 * arrive as ValidationIssues from PackLoader; raw parser exceptions never
 * reach callers. Identifier patterns: pack_id ^[A-Z][A-Z0-9_]{1,15}$,
 * entities/tables via SchemaManager ^[a-z][a-z0-9_]{2,62}$, columns/fields via
 * ^[a-z][a-z0-9_]{1,62}$ (system columns are appended, not redeclared).
 */
class PackManifestValidator
{
    public const PACK_ID_PATTERN = '/^[A-Z][A-Z0-9_]{1,15}$/';

    public const ROLE_CODE_PATTERN = '/^R[0-9]{1,4}$/';

    public const FORM_CODE_PATTERN = '/^F[0-9]{1,4}$/';

    public const AUTOMATION_CODE_PATTERN = '/^A[0-9]{1,4}$/';

    public const AGENT_CODE_PATTERN = '/^G[0-9]{1,4}$/';

    public const DASHBOARD_CODE_PATTERN = '/^DB[0-9]{1,4}$/';

    public const POKA_YOKE_CODE_PATTERN = '/^PY[0-9]{1,4}$/';

    public const ENTITY_CODE_PATTERN = '/^D[0-9]{1,4}$/';

    public const STATE_CODE_PATTERN = '/^[a-z][a-z0-9_]{1,62}$/';

    public const DICTIONARY_CODE_PATTERN = '/^[A-Z][A-Z0-9_]{1,15}\.[a-z][a-z0-9_]{1,62}$/';

    public const ROLE_ACTION_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/';

    public const SEMVER_PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    private const MANIFEST_KEYS = [
        'pack_id', 'name', 'version', 'core_version', 'description', 'main_object', 'counts',
        'entrypoints', 'capabilities_required', 'schema_compat', 'signature',
    ];

    private const COUNT_KEYS = ['tables', 'roles', 'forms', 'automations', 'agents', 'dashboards'];

    private const ENTITY_PERMISSIONS = [
        'read', 'create', 'update', 'delete', 'export', 'approve', 'assign', 'transition', 'import',
    ];

    private const AGENT_TRIGGER_TYPES = ['schedule', 'qa', 'event', 'manual'];

    private const FORBIDDEN_AGENT_TOKEN_PATTERN = '/(^|_)(status|state|states|approval|approvals|approve|approved|approver|quantity|quantities|qty)(_|$)/';

    public function __construct(private readonly PackLoader $loader) {}

    public function validate(string $path): ValidationResult
    {
        return $this->validateSource($this->loader->loadSource($path));
    }

    public function validateSource(PackSource $source): ValidationResult
    {
        $errors = $source->issues;
        /** @var list<ValidationIssue> $warnings */
        $warnings = [];

        if ($source->manifest === null) {
            if ($errors === []) {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.yaml', 'manifest.yaml must contain a mapping.');
            }

            return new ValidationResult($errors, $warnings);
        }

        $beforeManifest = count($errors);
        $meta = $this->validateManifestShape($source->manifest, $errors, $warnings);
        $shapeValid = count($errors) === $beforeManifest;

        if ($meta['coreVersion'] !== null) {
            $this->validateCoreCompatibility($meta['coreVersion'], $errors);
        }

        $settings = $this->settings();
        $packId = $meta['packId'];

        $dictList = $this->nodes($source->files, 'dictionaries', 'dictionaries', 'PK-010', $errors);
        $dictionaries = $this->validateDictionaries($dictList, $packId, $errors);

        $codingRuleList = $this->nodes($source->files, 'coding_rules', 'coding_rules', 'PK-CODING-001', $errors);
        $codingRules = $this->validateCodingRules($codingRuleList, $errors);

        $entityList = $this->nodes($source->files, 'entities', 'entities', 'PK-005', $errors);
        $entities = $this->validateEntities($entityList, $dictionaries, $codingRules, $settings, $errors);
        $this->validateMainObject($meta['mainObject'], $entities, $errors);

        $roleList = $this->nodes($source->files, 'roles', 'roles', 'PK-012', $errors);
        $rolePendingFormRefs = [];
        $roles = $this->validateRoles($roleList, $entities, $settings, $errors, $rolePendingFormRefs);

        $statePendingAutomationRefs = [];
        $statePendingFormRefs = [];
        [$transitions, $stateStatusFields] = $this->validateStates(
            $source->files,
            $meta,
            $entities,
            $settings,
            $errors,
            $statePendingAutomationRefs,
            $statePendingFormRefs,
        );

        $agentList = $this->nodes($source->files, 'agents', 'agents', 'PK-015', $errors);
        $agents = $this->validateAgents(
            $agentList,
            $entities,
            $settings,
            $stateStatusFields,
            $source->directory,
            $errors,
            $warnings,
        );

        $automationList = $this->nodes($source->files, 'automations', 'automations', 'PK-014', $errors);
        $automations = $this->validateAutomations(
            $automationList,
            $entities,
            $roles,
            $agents,
            $transitions,
            $settings,
            $errors,
        );

        foreach ($statePendingAutomationRefs as $ref) {
            if (! isset($automations[$ref['code']])) {
                $this->err(
                    $errors,
                    'PK-014',
                    $ref['path'],
                    "Transition trigger references unknown automation [{$ref['code']}].",
                );
            }
        }

        $formList = $this->nodes($source->files, 'forms', 'forms', 'PK-013', $errors);
        $forms = $this->validateForms(
            $formList,
            $entities,
            $roles,
            $automations,
            $errors,
            $statePendingFormRefs,
        );

        foreach ($rolePendingFormRefs as $ref) {
            if (! isset($forms[$ref['code']])) {
                $this->err($errors, 'PK-012', $ref['path'], "Role references unknown form [{$ref['code']}].");
            }
        }

        foreach ($statePendingFormRefs as $ref) {
            if (! isset($forms[$ref['code']])) {
                $this->err($errors, 'PK-013', $ref['path'], "Transition trigger references unknown form [{$ref['code']}].");
            }
        }

        $dashboardList = $this->nodes($source->files, 'dashboards', 'dashboards', 'PK-016', $errors);
        $this->validateDashboards($dashboardList, $entities, $roles, $settings, $errors);

        $pokaYokeList = $this->nodes($source->files, 'poka_yoke', 'poka_yoke', 'PK-018', $errors);
        if ($pokaYokeList === []) {
            $pokaYokeList = $this->nodes($source->files, 'poka_yoke', 'rules', 'PK-018', $errors);
        }
        $this->validatePokaYoke(
            $pokaYokeList,
            $entities,
            $forms,
            $automations,
            $settings,
            $errors,
        );

        $this->validateMigrations($source->migrations, $entities, $packId, $settings, $errors, $meta['version']);

        $counts = [
            'tables' => count($entityList),
            'roles' => count($roleList),
            'forms' => count($formList),
            'automations' => count($automationList),
            'agents' => count($agentList),
            'dashboards' => count($dashboardList),
        ];
        $this->validateCounts($counts, $meta['declaredCounts'], $settings, $errors, $warnings);

        $manifest = null;

        if ($shapeValid && $source->issues === []) {
            $manifest = $this->buildManifest($source, $meta, $counts, $errors);
        }

        return new ValidationResult($errors, $warnings, $manifest);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(): array
    {
        return [
            'schema_compat' => config('pack.schema_compat', ['postgres16']),
            'limits' => config('pack.limits', [
                'tables' => 80, 'forms' => 200, 'automations' => 200, 'agents' => 20, 'dashboards' => 50,
            ]),
            'capabilities' => config('pack.capabilities', []),
            'archetypes' => config('pack.archetypes', []),
            'entries' => config('pack.entries', []),
            'field_types' => config('pack.field_types', []),
            'automation_triggers' => config('pack.automation_triggers', []),
            'automation_actions' => config('pack.automation_actions', []),
            'allow_webhook_automation' => (bool) config('pack.allow_webhook_automation', false),
            'dashboard_query_keys' => config('pack.dashboard_query_keys', []),
            'migration_steps' => config('pack.migration_steps', []),
            'agent_write_tools' => config('pack.agent_write_tools', []),
            'builtin_validations' => config('pack.builtin_validations', []),
            'builtin_guards' => config('pack.builtin_guards', []),
        ];
    }

    /**
     * @param  array<mixed>  $manifest
     * @param  list<ValidationIssue>  $errors
     * @param  list<ValidationIssue>  $warnings
     * @return array<string, mixed>
     */
    private function validateManifestShape(array $manifest, array &$errors, array &$warnings): array
    {
        $settings = $this->settings();
        $meta = [
            'packId' => null,
            'name' => null,
            'version' => null,
            'coreVersion' => null,
            'description' => '',
            'mainObject' => null,
            'declaredCounts' => [],
            'entrypoints' => [],
            'capabilities' => [],
            'schemaCompat' => (string) ($settings['schema_compat'][0] ?? 'postgres16'),
            'signature' => null,
        ];

        foreach ($manifest as $key => $unused) {
            if (! is_string($key) || ! in_array($key, self::MANIFEST_KEYS, true)) {
                $this->err($errors, 'PK-MANIFEST-001', "manifest.{$key}", "Unknown manifest key [{$key}].");
            }
        }

        $packId = $manifest['pack_id'] ?? null;

        if (! is_string($packId) || $packId === '') {
            $this->err($errors, 'PK-MANIFEST-001', 'manifest.pack_id', 'pack_id is required and must be a string.');
        } elseif (preg_match(self::PACK_ID_PATTERN, $packId) !== 1) {
            $this->err(
                $errors,
                'PK-001',
                'manifest.pack_id',
                "pack_id [{$packId}] must match ^[A-Z][A-Z0-9_]{1,15}$.",
            );
        } else {
            $meta['packId'] = $packId;
        }

        $name = $manifest['name'] ?? null;

        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 64) {
            $this->err($errors, 'PK-MANIFEST-001', 'manifest.name', 'name is required and must be 1-64 characters.');
        } else {
            $meta['name'] = $name;
        }

        $version = $manifest['version'] ?? null;

        if (! is_string($version) || $version === '') {
            $this->err($errors, 'PK-003', 'manifest.version', 'version is required and must be a SemVer string.');
        } elseif (strlen($version) > 20 || preg_match(self::SEMVER_PATTERN, $version) !== 1) {
            $this->err($errors, 'PK-003', 'manifest.version', "version [{$version}] must be valid SemVer (e.g. 1.0.0).");
        } else {
            try {
                (new VersionParser)->normalize($version);
                $meta['version'] = $version;
            } catch (Throwable) {
                $this->err($errors, 'PK-003', 'manifest.version', "version [{$version}] must be valid SemVer.");
            }
        }

        $coreVersion = $manifest['core_version'] ?? null;

        if (! is_string($coreVersion) || trim($coreVersion) === '') {
            $this->err($errors, 'PK-003', 'manifest.core_version', 'core_version is required.');
        } elseif (strlen($coreVersion) > 64) {
            $this->err($errors, 'PK-003', 'manifest.core_version', 'core_version must be at most 64 characters.');
        } else {
            try {
                (new VersionParser)->parseConstraints($coreVersion);
                $meta['coreVersion'] = $coreVersion;
            } catch (Throwable) {
                $this->err(
                    $errors,
                    'PK-003',
                    'manifest.core_version',
                    "core_version [{$coreVersion}] is not a valid Composer version constraint.",
                );
            }
        }

        if (array_key_exists('description', $manifest)) {
            if (is_string($manifest['description'])) {
                $meta['description'] = $manifest['description'];
            } else {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.description', 'description must be a string.');
            }
        }

        $mainObject = $manifest['main_object'] ?? null;

        if (! $this->isMap($mainObject)) {
            $this->err($errors, 'PK-004', 'manifest.main_object', 'main_object is required and must be a mapping.');
        } else {
            $key = $mainObject['key'] ?? null;
            $entity = $mainObject['entity'] ?? null;
            $label = $mainObject['label'] ?? '';

            if (! is_string($key) || $key === '') {
                $this->err($errors, 'PK-004', 'manifest.main_object.key', 'main_object.key is required.');
            } elseif (! SchemaManager::isValidColumnIdentifier($key)) {
                $this->err($errors, 'PK-001', 'manifest.main_object.key', "main_object.key [{$key}] must be a valid column identifier.");
            }

            if (! is_string($entity) || $entity === '') {
                $this->err($errors, 'PK-004', 'manifest.main_object.entity', 'main_object.entity is required.');
            } elseif (! SchemaManager::isValidIdentifier($entity)) {
                $this->err($errors, 'PK-001', 'manifest.main_object.entity', "main_object.entity [{$entity}] must match ^[a-z][a-z0-9_]{2,62}$.");
            }

            if (! is_string($label)) {
                $this->err($errors, 'PK-004', 'manifest.main_object.label', 'main_object.label must be a string.');
            } elseif (is_string($key) && $key !== '' && is_string($entity) && $entity !== '') {
                $meta['mainObject'] = ['key' => $key, 'label' => $label, 'entity' => $entity];
            }
        }

        if (array_key_exists('counts', $manifest)) {
            $declared = $manifest['counts'];

            if (! $this->isMap($declared)) {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.counts', 'counts must be a mapping.');
            } else {
                foreach ($declared as $key => $value) {
                    if (! is_string($key) || ! in_array($key, self::COUNT_KEYS, true)) {
                        $this->err($errors, 'PK-MANIFEST-001', "manifest.counts.{$key}", "Unknown count key [{$key}].");
                    } elseif (! is_int($value) || $value < 0) {
                        $this->err($errors, 'PK-MANIFEST-001', "manifest.counts.{$key}", 'Count values must be non-negative integers.');
                    } else {
                        $meta['declaredCounts'][$key] = $value;
                    }
                }
            }
        }

        $entrypoints = $manifest['entrypoints'] ?? null;

        if (! $this->isMap($entrypoints)) {
            $this->err($errors, 'PK-MANIFEST-001', 'manifest.entrypoints', 'entrypoints is required and must be a mapping.');
        } else {
            foreach ($entrypoints as $key => $relative) {
                if (! is_string($key) || ! in_array($key, PackLoader::ENTRYPOINTS, true)) {
                    $this->err($errors, 'PK-MANIFEST-001', "manifest.entrypoints.{$key}", "Unknown entrypoint key [{$key}].");
                } elseif (! is_string($relative) || trim($relative) === '') {
                    $this->err($errors, 'PK-MANIFEST-001', "manifest.entrypoints.{$key}", 'Entrypoint path must be a non-empty string.');
                } elseif (! PackPath::isSafeRelative($relative)) {
                    // The loader also reports unsafe paths; keep this check for hand-built sources.
                    if (! $this->hasIssue($errors, 'PK-PATH-001', "entrypoints.{$key}")) {
                        $this->err(
                            $errors,
                            'PK-PATH-001',
                            "manifest.entrypoints.{$key}",
                            "Unsafe entrypoint path [{$relative}].",
                        );
                    }
                } else {
                    $meta['entrypoints'][$key] = $relative;
                }
            }
            ksort($meta['entrypoints']);
        }

        if (array_key_exists('capabilities_required', $manifest)) {
            $capabilities = $manifest['capabilities_required'];

            if (! is_array($capabilities) || ! array_is_list($capabilities)) {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.capabilities_required', 'capabilities_required must be a list.');
            } else {
                foreach ($capabilities as $index => $capability) {
                    if (! is_string($capability) || $capability === '') {
                        $this->err($errors, 'PK-MANIFEST-001', "manifest.capabilities_required[{$index}]", 'Capabilities must be non-empty strings.');
                    } elseif (! in_array($capability, $settings['capabilities'], true)) {
                        $this->err(
                            $errors,
                            'PK-003',
                            "manifest.capabilities_required[{$index}]",
                            "Base capability [{$capability}] is not supported.",
                        );
                    } else {
                        $meta['capabilities'][] = $capability;
                    }
                }
            }
        }

        if (array_key_exists('schema_compat', $manifest)) {
            $schema = $manifest['schema_compat'];

            if (is_array($schema) && array_is_list($schema) && count($schema) === 1) {
                $schema = $schema[0];
            }

            if (! is_string($schema) || $schema === '') {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.schema_compat', 'schema_compat must be a string or single-item list.');
            } elseif (! in_array($schema, $settings['schema_compat'], true)) {
                $this->err($errors, 'PK-003', 'manifest.schema_compat', "Unsupported schema_compat [{$schema}].");
            } else {
                $meta['schemaCompat'] = $schema;
            }
        }

        if (array_key_exists('signature', $manifest)) {
            $signature = $manifest['signature'];

            if ($signature !== null && ! is_string($signature)) {
                $this->err($errors, 'PK-MANIFEST-001', 'manifest.signature', 'signature must be null or a string.');
            } else {
                $meta['signature'] = $signature;
            }
        }

        return $meta;
    }

    /**
     * @param  list<ValidationIssue>  $errors
     */
    private function validateCoreCompatibility(string $constraint, array &$errors): void
    {
        $coreVersion = (string) config('app.core_version', '1.0.0');

        try {
            $ok = Semver::satisfies($coreVersion, $constraint);
        } catch (Throwable) {
            $ok = false;
        }

        if (! $ok) {
            $this->err(
                $errors,
                'PK-003',
                'manifest.core_version',
                "core_version [{$constraint}] is not compatible with current core version [{$coreVersion}].",
            );
        }
    }

    /**
     * @param  array<string, mixed>  $files
     * @param  list<ValidationIssue>  $errors
     * @return list<mixed>
     */
    private function nodes(array $files, string $file, string $key, string $code, array &$errors): array
    {
        if (! array_key_exists($file, $files)) {
            return [];
        }

        $doc = $files[$file];

        if ($doc === null) {
            return [];
        }

        if (! $this->isMap($doc)) {
            $this->err($errors, $code, "files.{$file}", "{$file} must contain a mapping.");

            return [];
        }

        if (! array_key_exists($key, $doc)) {
            return [];
        }

        $list = $doc[$key];

        if ($list === null) {
            return [];
        }

        if (! is_array($list) || ! array_is_list($list)) {
            $this->err($errors, $code, "files.{$file}.{$key}", "{$key} must be a list.");

            return [];
        }

        return $list;
    }

    /**
     * @param  list<mixed>  $list
     * @param  list<ValidationIssue>  $errors
     * @return array<string, list<string>> dict code => item codes
     */
    private function validateDictionaries(array $list, ?string $packId, array &$errors): array
    {
        $map = [];

        foreach ($list as $i => $entry) {
            $path = "dictionaries[{$i}]";

            if (! $this->isMap($entry)) {
                $this->err($errors, 'PK-010', $path, 'Dictionary entry must be a mapping.');

                continue;
            }

            $code = $entry['code'] ?? $entry['dict_code'] ?? null;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-010', "{$path}.code", 'Dictionary code is required.');

                continue;
            }

            if (preg_match(self::DICTIONARY_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Dictionary code [{$code}] must match <PACK>.<name>.");

                continue;
            }

            if ($packId !== null && ! str_starts_with($code, $packId.'.')) {
                $this->err($errors, 'PK-010', "{$path}.code", "Dictionary code [{$code}] must be namespaced under {$packId}.");
            }

            if (isset($map[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate dictionary code [{$code}].");

                continue;
            }

            $items = $entry['items'] ?? null;

            if (! is_array($items) || ! array_is_list($items) || $items === []) {
                $this->err($errors, 'PK-010', "{$path}.items", "Dictionary [{$code}] must declare a non-empty items list.");
                $map[$code] = [];

                continue;
            }

            $codes = [];

            foreach ($items as $j => $item) {
                $itemPath = "{$path}.items[{$j}]";

                if (! $this->isMap($item)) {
                    $this->err($errors, 'PK-010', $itemPath, 'Dictionary item must be a mapping.');

                    continue;
                }

                $itemCode = $item['code'] ?? $item['item_code'] ?? null;

                if (! is_string($itemCode) || preg_match('/^[A-Za-z0-9_.-]+$/', $itemCode) !== 1) {
                    $this->err($errors, 'PK-010', "{$itemPath}.code", 'Dictionary item code is required.');

                    continue;
                }

                if (isset($codes[$itemCode])) {
                    $this->err($errors, 'PK-002', "{$itemPath}.code", "Duplicate item code [{$itemCode}] in dictionary [{$code}].");

                    continue;
                }

                $codes[$itemCode] = true;
            }

            $map[$code] = array_keys($codes);
        }

        return $map;
    }

    /**
     * @param  list<mixed>  $list
     * @param  list<ValidationIssue>  $errors
     * @return array<string, array<string, mixed>>
     */
    private function validateCodingRules(array $list, array &$errors): array
    {
        $map = [];

        foreach ($list as $i => $rule) {
            $path = "coding_rules[{$i}]";

            if (! $this->isMap($rule)) {
                $this->err($errors, 'PK-CODING-001', $path, 'Coding rule must be a mapping.');

                continue;
            }

            $key = $rule['key'] ?? null;

            if (! is_string($key) || $key === '') {
                $this->err($errors, 'PK-CODING-001', "{$path}.key", 'Coding rule key is required.');

                continue;
            }

            if (! SchemaManager::isValidIdentifier($key)) {
                $this->err($errors, 'PK-001', "{$path}.key", "Coding rule key [{$key}] must match ^[a-z][a-z0-9_]{2,62}$.");

                continue;
            }

            if (isset($map[$key])) {
                $this->err($errors, 'PK-002', "{$path}.key", "Duplicate coding rule [{$key}].");

                continue;
            }

            $prefix = $rule['prefix'] ?? null;

            if (! is_string($prefix) || trim($prefix) === '') {
                $this->err($errors, 'PK-CODING-001', "{$path}.prefix", 'Coding rule prefix is required.');
            }

            $sequenceLength = $rule['sequence_length'] ?? null;

            if (! is_int($sequenceLength) || $sequenceLength < 1 || $sequenceLength > 12) {
                $this->err($errors, 'PK-CODING-001', "{$path}.sequence_length", 'sequence_length must be an integer between 1 and 12.');
            }

            if (array_key_exists('reset_period', $rule)
                && (! is_string($rule['reset_period']) || ! in_array($rule['reset_period'], ['never', 'day', 'daily', 'month', 'monthly', 'year', 'yearly'], true))) {
                $this->err($errors, 'PK-CODING-001', "{$path}.reset_period", 'reset_period must be never/day/month/year.');
            }

            if (array_key_exists('dedupe', $rule)
                && (! is_string($rule['dedupe']) || ! in_array($rule['dedupe'], ['reject', 'warn', 'reuse'], true))) {
                $this->err($errors, 'PK-CODING-001', "{$path}.dedupe", 'dedupe must be reject/warn/reuse.');
            }

            if (array_key_exists('date_format', $rule) && ! is_string($rule['date_format'])) {
                $this->err($errors, 'PK-CODING-001', "{$path}.date_format", 'date_format must be a string.');
            }

            $map[$key] = $rule;
        }

        return $map;
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, list<string>>  $dictionaries
     * @param  array<string, array<string, mixed>>  $codingRules
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @return array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>
     */
    private function validateEntities(
        array $list,
        array $dictionaries,
        array $codingRules,
        array $settings,
        array &$errors,
    ): array {
        $entities = [];
        $tableOwners = [];
        $pendingReferences = [];
        $pendingCodingRules = [];

        foreach ($list as $i => $entity) {
            $path = "entities[{$i}]";

            if (! $this->isMap($entity)) {
                $this->err($errors, 'PK-005', $path, 'Entity must be a mapping.');

                continue;
            }

            $key = $entity['key'] ?? null;

            if (! is_string($key) || $key === '') {
                $this->err($errors, 'PK-005', "{$path}.key", 'Entity key is required.');

                continue;
            }

            if (! SchemaManager::isValidIdentifier($key)) {
                $this->err($errors, 'PK-001', "{$path}.key", "Entity key [{$key}] must match ^[a-z][a-z0-9_]{2,62}$.");
                $store = false;
            } else {
                $store = true;
            }

            if ($store && isset($entities[$key])) {
                $this->err($errors, 'PK-002', "{$path}.key", "Duplicate entity key [{$key}].");
                $store = false;
            }

            $table = array_key_exists('table_name', $entity) ? $entity['table_name'] : $key;

            if (! is_string($table) || $table === '') {
                $this->err($errors, 'PK-005', "{$path}.table_name", 'Table name must be a non-empty string.');
                $table = null;
            } elseif (! SchemaManager::isValidIdentifier($table)) {
                $this->err($errors, 'PK-001', "{$path}.table_name", "Table name [{$table}] must match ^[a-z][a-z0-9_]{2,62}$.");
                $table = null;
            } elseif (strlen(SqlNaming::physicalTable($table)) > SqlNaming::MAX_BYTES) {
                $prefix = SqlNaming::tablePrefix();
                $this->err($errors, 'PK-001', "{$path}.table_name", "Table name [{$table}] with prefix [{$prefix}] exceeds PostgreSQL's 63-byte identifier limit.");
                $table = null;
            } elseif (isset($tableOwners[$table]) && $tableOwners[$table] !== $key) {
                $this->err($errors, 'PK-005', "{$path}.table_name", "Duplicate table name [{$table}].");
                $store = false;
            } elseif ($table !== null) {
                $tableOwners[$table] = $key;
            }

            if (array_key_exists('code', $entity)
                && (! is_string($entity['code']) || preg_match(self::ENTITY_CODE_PATTERN, $entity['code']) !== 1)) {
                $this->err($errors, 'PK-001', "{$path}.code", 'Entity code must match ^D[0-9]+$.');
            }

            $fields = $entity['fields'] ?? null;

            if (! is_array($fields) || ! array_is_list($fields) || $fields === []) {
                $this->err($errors, 'PK-007', "{$path}.fields", "Entity [{$key}] must declare a non-empty fields list.");
                $fields = [];
            }

            $fieldMap = [];
            $enums = [];

            foreach ($fields as $j => $field) {
                $fieldPath = "{$path}.fields[{$j}]";

                if (! $this->isMap($field)) {
                    $this->err($errors, 'PK-006', $fieldPath, 'Field must be a mapping.');

                    continue;
                }

                $fieldKey = $field['key'] ?? null;

                if (! is_string($fieldKey) || $fieldKey === '') {
                    $this->err($errors, 'PK-006', "{$fieldPath}.key", 'Field key is required.');

                    continue;
                }

                if (! SchemaManager::isValidColumnIdentifier($fieldKey)) {
                    $this->err($errors, 'PK-001', "{$fieldPath}.key", "Field key [{$fieldKey}] must match ^[a-z][a-z0-9_]{1,62}$.");

                    continue;
                }

                if (in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true)) {
                    $this->err($errors, 'PK-006', "{$fieldPath}.key", "Field [{$fieldKey}] must not redefine a system column.");

                    continue;
                }

                if (isset($fieldMap[$fieldKey])) {
                    $this->err($errors, 'PK-002', "{$fieldPath}.key", "Duplicate field [{$fieldKey}] in entity [{$key}].");

                    continue;
                }

                $type = $field['type'] ?? null;

                if (! is_string($type) || ! in_array($type, $settings['field_types'], true)) {
                    $typeLabel = is_string($type) ? $type : gettype($type);
                    $this->err($errors, 'PK-006', "{$fieldPath}.type", "Field [{$fieldKey}] type [{$typeLabel}] is not whitelisted.");

                    continue;
                }

                $this->validateFieldAttributes($field, $type, $fieldPath, $fieldKey, $errors);

                if ($type === 'enum') {
                    $domain = $this->validateEnumField($field, $fieldPath, $fieldKey, $dictionaries, $errors);

                    if ($domain !== null) {
                        $enums[$fieldKey] = $domain;
                    }
                }

                if ($type === 'reference') {
                    $ref = $field['ref'] ?? null;

                    if (! is_string($ref) || $ref === '') {
                        $this->err($errors, 'PK-006', "{$fieldPath}.ref", "Reference field [{$fieldKey}] must declare ref.");
                    } elseif (! $this->isValidReferenceIdentifier($ref)) {
                        $this->err($errors, 'PK-006', "{$fieldPath}.ref", "Reference target [{$ref}] must be an entity key or valid sys_/core_ identifier.");
                    } elseif (! $this->isCoreReference($ref)) {
                        $pendingReferences[] = ['path' => "{$fieldPath}.ref", 'ref' => $ref];
                    }
                }

                if (array_key_exists('coding_rule', $field)) {
                    $ruleKey = $field['coding_rule'];

                    if (! is_string($ruleKey) || $ruleKey === '') {
                        $this->err($errors, 'PK-006', "{$fieldPath}.coding_rule", 'coding_rule must be a non-empty string.');
                    } else {
                        $pendingCodingRules[] = ['path' => "{$fieldPath}.coding_rule", 'key' => $ruleKey];
                    }
                }

                $fieldMap[$fieldKey] = $field;
            }

            $primaryKey = $entity['primary_key'] ?? $entity['pk'] ?? 'id';

            if (! is_string($primaryKey) || (! SchemaManager::isValidColumnIdentifier($primaryKey) && $primaryKey !== 'id')) {
                $this->err($errors, 'PK-007', "{$path}.primary_key", 'primary_key must be a valid column identifier.');
            } elseif ($primaryKey !== 'id' && ! isset($fieldMap[$primaryKey])) {
                $this->err($errors, 'PK-007', "{$path}.primary_key", "Primary key [{$primaryKey}] is not a field of entity [{$key}].");
            }

            if (array_key_exists('business_keys', $entity)) {
                $businessKeys = $entity['business_keys'];

                if (! is_array($businessKeys) || ! array_is_list($businessKeys)) {
                    $this->err($errors, 'PK-007', "{$path}.business_keys", 'business_keys must be a list.');
                } else {
                    foreach ($businessKeys as $k => $businessKey) {
                        if (! is_string($businessKey)
                            || (! isset($fieldMap[$businessKey]) && ! in_array($businessKey, EntityDefinition::SYSTEM_COLUMNS, true))) {
                            $this->err($errors, 'PK-007', "{$path}.business_keys[{$k}]", 'business_keys must reference entity fields.');
                        }
                    }
                }
            }

            $this->validateEntityValidations($entity, $path, $settings, $errors);
            $this->validateEntityIndexes($entity, $path, $key, $fieldMap, $errors);
            $this->validateEntityUniqueKeys($entity, $path, $key, $fieldMap, $errors);

            if ($store && $table !== null) {
                $entities[$key] = ['table' => $table, 'fields' => $fieldMap, 'enums' => $enums];
            }
        }

        foreach ($pendingReferences as $reference) {
            $ref = $reference['ref'];

            if (! $this->referenceEntityExists($ref, $entities)) {
                $this->err($errors, 'PK-006', $reference['path'], "Reference target [{$ref}] is not declared in entities.");
            }
        }

        foreach ($pendingCodingRules as $reference) {
            if (! isset($codingRules[$reference['key']])) {
                $this->err(
                    $errors,
                    'PK-CODING-001',
                    $reference['path'],
                    "Coding rule [{$reference['key']}] is not declared in coding_rules.yaml.",
                );
            }
        }

        return $entities;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<ValidationIssue>  $errors
     */
    private function validateFieldAttributes(array $field, string $type, string $path, string $fieldKey, array &$errors): void
    {
        foreach (['required', 'unique', 'sensitive', 'audit_read', 'ai'] as $flag) {
            if (array_key_exists($flag, $field) && ! is_bool($field[$flag])) {
                $this->err($errors, 'PK-006', "{$path}.{$flag}", "{$flag} must be a boolean.");
            }
        }

        if ($type === 'string' && array_key_exists('length', $field)
            && (! is_int($field['length']) || $field['length'] < 1 || $field['length'] > 4000)) {
            $this->err($errors, 'PK-006', "{$path}.length", 'string length must be an integer between 1 and 4000.');
        }

        if ($type === 'decimal') {
            $precision = $field['precision'] ?? null;
            $scale = $field['scale'] ?? null;

            if (! is_int($precision) || $precision < 1 || $precision > 38) {
                $this->err($errors, 'PK-006', "{$path}.precision", 'decimal precision is required (1-38).');
            }

            if (! is_int($scale) || $scale < 0 || (is_int($precision) && $scale > $precision)) {
                $this->err($errors, 'PK-006', "{$path}.scale", 'decimal scale is required and must be <= precision.');
            }
        }

        if (($field['unique'] ?? false) === true && in_array($type, ['json', 'attachment', 'computed'], true)) {
            $this->err($errors, 'PK-006', "{$path}.unique", "unique is not supported for [{$fieldKey}] of type [{$type}].");
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, list<string>>  $dictionaries
     * @param  list<ValidationIssue>  $errors
     * @return list<string>|null enum domain when determinable
     */
    private function validateEnumField(
        array $field,
        string $path,
        string $fieldKey,
        array $dictionaries,
        array &$errors,
    ): ?array {
        $dictionary = $field['dictionary'] ?? null;
        $values = $field['values'] ?? null;

        if ($dictionary !== null) {
            if (! is_string($dictionary) || $dictionary === '') {
                $this->err($errors, 'PK-010', "{$path}.dictionary", "Enum field [{$fieldKey}] dictionary must be a string.");

                return null;
            }

            if (! isset($dictionaries[$dictionary])) {
                $this->err($errors, 'PK-010', "{$path}.dictionary", "Enum field [{$fieldKey}] references unknown dictionary [{$dictionary}].");

                return null;
            }

            return $dictionaries[$dictionary];
        }

        if ($values !== null) {
            if (! is_array($values) || ! array_is_list($values) || $values === []) {
                $this->err($errors, 'PK-010', "{$path}.values", "Enum field [{$fieldKey}] values must be a non-empty list.");

                return null;
            }

            $clean = [];

            foreach ($values as $k => $value) {
                if (! is_string($value) || $value === '') {
                    $this->err($errors, 'PK-010', "{$path}.values[{$k}]", 'Enum values must be non-empty strings.');

                    continue;
                }

                if (in_array($value, $clean, true)) {
                    $this->err($errors, 'PK-002', "{$path}.values[{$k}]", "Duplicate enum value [{$value}].");

                    continue;
                }

                $clean[] = $value;
            }

            return $clean;
        }

        $this->err($errors, 'PK-010', $path, "Enum field [{$fieldKey}] must declare dictionary or values.");

        return null;
    }

    /**
     * @param  array<mixed>  $entity
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     */
    private function validateEntityValidations(array $entity, string $path, array $settings, array &$errors): void
    {
        if (! array_key_exists('validations', $entity)) {
            return;
        }

        $validations = $entity['validations'];

        if (! is_array($validations) || ! array_is_list($validations)) {
            $this->err($errors, 'PK-006', "{$path}.validations", 'validations must be a list.');

            return;
        }

        foreach ($validations as $k => $validation) {
            $vpath = "{$path}.validations[{$k}]";

            if (! $this->isMap($validation)) {
                $this->err($errors, 'PK-006', $vpath, 'Validation rule must be a mapping.');

                continue;
            }

            $rule = $validation['rule'] ?? null;

            if (! is_string($rule) || preg_match(self::STATE_CODE_PATTERN, $rule) !== 1) {
                $this->err($errors, 'PK-001', "{$vpath}.rule", 'Validation rule name must be a snake_case identifier.');
            }

            $expr = $validation['expr'] ?? null;

            if (! is_string($expr)) {
                $this->err($errors, 'PK-006', "{$vpath}.expr", 'Validation expr must be a string.');

                continue;
            }

            $guardError = GuardExpressionValidator::validate($expr, $settings['builtin_guards']);

            if ($guardError !== null) {
                $this->err($errors, 'PK-011', "{$vpath}.expr", $guardError);
            }
        }
    }

    /**
     * @param  array<mixed>  $entity
     * @param  array<string, array<string, mixed>>  $fieldMap
     * @param  list<ValidationIssue>  $errors
     */
    private function validateEntityIndexes(
        array $entity,
        string $path,
        string $key,
        array $fieldMap,
        array &$errors,
    ): void {
        if (! array_key_exists('indexes', $entity)) {
            return;
        }

        $indexes = $entity['indexes'];

        if (! is_array($indexes) || ! array_is_list($indexes)) {
            $this->err($errors, 'PK-008', "{$path}.indexes", 'indexes must be a list.');

            return;
        }

        foreach ($indexes as $k => $index) {
            $ipath = "{$path}.indexes[{$k}]";

            if (! is_array($index)) {
                $this->err($errors, 'PK-008', $ipath, 'Index must be a mapping with columns.');

                continue;
            }

            if ($this->isMap($index)) {
                if (array_key_exists('name', $index)
                    && (! is_string($index['name']) || ! SchemaManager::isValidIdentifier($index['name']))) {
                    $this->err($errors, 'PK-001', "{$ipath}.name", 'Index name must match ^[a-z][a-z0-9_]{2,62}$.');
                }

                if (array_key_exists('unique', $index) && ! is_bool($index['unique'])) {
                    $this->err($errors, 'PK-008', "{$ipath}.unique", 'unique must be a boolean.');
                }

                $columns = $index['columns'] ?? null;
            } else {
                $columns = $index;
            }

            if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
                $this->err($errors, 'PK-008', "{$ipath}.columns", 'Index must declare a non-empty columns list.');

                continue;
            }

            foreach ($columns as $c => $column) {
                if (! is_string($column)) {
                    $this->err($errors, 'PK-008', "{$ipath}.columns[{$c}]", 'Index columns must be strings.');

                    continue;
                }

                if (! isset($fieldMap[$column]) && ! in_array($column, EntityDefinition::SYSTEM_COLUMNS, true)) {
                    $this->err($errors, 'PK-008', "{$ipath}.columns[{$c}]", "Index column [{$column}] does not exist on entity [{$key}].");
                }
            }
        }
    }

    /**
     * @param  array<mixed>  $entity
     * @param  array<string, array<string, mixed>>  $fieldMap
     * @param  list<ValidationIssue>  $errors
     */
    private function validateEntityUniqueKeys(
        array $entity,
        string $path,
        string $key,
        array $fieldMap,
        array &$errors,
    ): void {
        if (! array_key_exists('unique_keys', $entity)) {
            return;
        }

        $uniqueKeys = $entity['unique_keys'];

        if (! is_array($uniqueKeys) || ! array_is_list($uniqueKeys)) {
            $this->err($errors, 'PK-009', "{$path}.unique_keys", 'unique_keys must be a list.');

            return;
        }

        foreach ($uniqueKeys as $k => $unique) {
            $upath = "{$path}.unique_keys[{$k}]";

            if (! is_array($unique)) {
                $this->err($errors, 'PK-009', $upath, 'Unique key must be a column list or {columns: [...]}.');

                continue;
            }

            $columns = $this->isMap($unique) ? ($unique['columns'] ?? null) : $unique;

            if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
                $this->err($errors, 'PK-009', "{$upath}.columns", 'Unique key must declare a non-empty columns list.');

                continue;
            }

            foreach ($columns as $c => $column) {
                if (! is_string($column) || ! isset($fieldMap[$column])) {
                    $columnLabel = is_string($column) ? $column : gettype($column);
                    $this->err($errors, 'PK-009', "{$upath}.columns[{$c}]", "Unique key column [{$columnLabel}] does not exist on entity [{$key}].");
                }
            }
        }
    }

    /**
     * @param  array{key: string, label: string, entity: string}|null  $mainObject
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  list<ValidationIssue>  $errors
     */
    private function validateMainObject(?array $mainObject, array $entities, array &$errors): void
    {
        if ($mainObject === null) {
            return;
        }

        $entity = $entities[$mainObject['entity']] ?? null;

        if ($entity === null) {
            $this->err(
                $errors,
                'PK-004',
                'manifest.main_object.entity',
                "Main object entity [{$mainObject['entity']}] is not declared in entities.",
            );

            return;
        }

        $field = $entity['fields'][$mainObject['key']] ?? null;

        if ($field === null) {
            $this->err(
                $errors,
                'PK-004',
                'manifest.main_object.key',
                "Main object key [{$mainObject['key']}] is not a field of entity [{$mainObject['entity']}].",
            );

            return;
        }

        if (($field['unique'] ?? false) !== true) {
            $this->err(
                $errors,
                'PK-004',
                'manifest.main_object.key',
                "Main object key [{$mainObject['key']}] must be declared unique.",
            );
        }
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @param  list<array{path: string, code: string}>  $pendingFormRefs
     * @return array<string, array<string, mixed>>
     */
    private function validateRoles(
        array $list,
        array $entities,
        array $settings,
        array &$errors,
        array &$pendingFormRefs,
    ): array {
        $map = [];

        foreach ($list as $i => $role) {
            $path = "roles[{$i}]";

            if (! $this->isMap($role)) {
                $this->err($errors, 'PK-012', $path, 'Role must be a mapping.');

                continue;
            }

            $code = $role['code'] ?? null;
            $store = true;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-012', "{$path}.code", 'Role code is required.');
                $store = false;
            } elseif (preg_match(self::ROLE_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Role code [{$code}] must match ^R[0-9]+$.");
                $store = false;
            } elseif (isset($map[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate role code [{$code}].");
                $store = false;
            }

            $name = $role['name'] ?? null;

            if (! is_string($name) || trim($name) === '') {
                $this->err($errors, 'PK-012', "{$path}.name", 'Role name is required.');
            }

            if (array_key_exists('archetype', $role)
                && (! is_string($role['archetype']) || ! in_array($role['archetype'], $settings['archetypes'], true))) {
                $this->err($errors, 'PK-012', "{$path}.archetype", 'Role archetype is not whitelisted.');
            }

            if (array_key_exists('entries', $role)) {
                $entries = $role['entries'];

                if (! is_array($entries) || ! array_is_list($entries)) {
                    $this->err($errors, 'PK-012', "{$path}.entries", 'Role entries must be a list.');
                } else {
                    foreach ($entries as $k => $entry) {
                        if (! is_string($entry) || ! in_array($entry, $settings['entries'], true)) {
                            $this->err($errors, 'PK-012', "{$path}.entries[{$k}]", "Unknown role entry [{$entry}].");
                        }
                    }
                }
            }

            if (array_key_exists('data_scope', $role) && ! $this->isMap($role['data_scope'])) {
                $this->err($errors, 'PK-012', "{$path}.data_scope", 'data_scope must be a mapping.');
            }

            if (array_key_exists('permissions', $role)) {
                $permissions = $role['permissions'];

                if (! $this->isMap($permissions)) {
                    $this->err($errors, 'PK-012', "{$path}.permissions", 'permissions must be a mapping.');
                } else {
                    if (array_key_exists('entities', $permissions)) {
                        $entitiesPerm = $permissions['entities'];

                        if (! $this->isMap($entitiesPerm)) {
                            $this->err($errors, 'PK-012', "{$path}.permissions.entities", 'permissions.entities must be a mapping.');
                        } else {
                            foreach ($entitiesPerm as $entityKey => $actions) {
                                if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                                    $label = is_string($entityKey) ? $entityKey : (string) $entityKey;
                                    $this->err($errors, 'PK-012', "{$path}.permissions.entities.{$label}", "Role references unknown entity [{$label}].");
                                }

                                if (! is_array($actions) || ! array_is_list($actions)) {
                                    $label = is_string($entityKey) ? $entityKey : (string) $entityKey;
                                    $this->err($errors, 'PK-012', "{$path}.permissions.entities.{$label}", 'Entity permissions must be a list.');
                                } else {
                                    foreach ($actions as $k => $action) {
                                        if (! is_string($action) || ! in_array($action, self::ENTITY_PERMISSIONS, true)) {
                                            $this->err($errors, 'PK-012', "{$path}.permissions.entities.{$entityKey}[{$k}]", 'Unknown entity permission.');
                                        }
                                    }
                                }
                            }
                        }
                    }

                    if (array_key_exists('forms', $permissions)) {
                        $formPerms = $permissions['forms'];

                        if (! is_array($formPerms) || ! array_is_list($formPerms)) {
                            $this->err($errors, 'PK-012', "{$path}.permissions.forms", 'permissions.forms must be a list.');
                        } else {
                            foreach ($formPerms as $k => $formCode) {
                                $fpath = "{$path}.permissions.forms[{$k}]";

                                if (! is_string($formCode) || preg_match(self::FORM_CODE_PATTERN, $formCode) !== 1) {
                                    $this->err($errors, 'PK-001', $fpath, 'Form code must match ^F[0-9]+$.');
                                } else {
                                    $pendingFormRefs[] = ['path' => $fpath, 'code' => $formCode];
                                }
                            }
                        }
                    }

                    if (array_key_exists('actions', $permissions)) {
                        $actionPerms = $permissions['actions'];

                        if (! is_array($actionPerms) || ! array_is_list($actionPerms)) {
                            $this->err($errors, 'PK-012', "{$path}.permissions.actions", 'permissions.actions must be a list.');
                        } else {
                            foreach ($actionPerms as $k => $action) {
                                if (! is_string($action) || preg_match(self::ROLE_ACTION_PATTERN, $action) !== 1) {
                                    $this->err($errors, 'PK-012', "{$path}.permissions.actions[{$k}]", 'Action must match <group>.<name>.');
                                }
                            }
                        }
                    }
                }
            }

            if ($store) {
                $map[$code] = $role;
            }
        }

        return $map;
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $settings
     * @param  array<string, string>  $stateStatusFields
     * @param  list<ValidationIssue>  $errors
     * @param  list<ValidationIssue>  $warnings
     * @return array<string, array<string, mixed>>
     */
    private function validateAgents(
        array $list,
        array $entities,
        array $settings,
        array $stateStatusFields,
        string $directory,
        array &$errors,
        array &$warnings,
    ): array {
        $map = [];

        foreach ($list as $i => $agent) {
            $path = "agents[{$i}]";

            if (! $this->isMap($agent)) {
                $this->err($errors, 'PK-015', $path, 'Agent must be a mapping.');

                continue;
            }

            $code = $agent['code'] ?? null;
            $store = true;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-015', "{$path}.code", 'Agent code is required.');
                $store = false;
            } elseif (preg_match(self::AGENT_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Agent code [{$code}] must match ^G[0-9]+$.");
                $store = false;
            } elseif (isset($map[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate agent code [{$code}].");
                $store = false;
            }

            if (! is_string($agent['name'] ?? null) || trim((string) $agent['name']) === '') {
                $this->err($errors, 'PK-015', "{$path}.name", 'Agent name is required.');
            }

            if (array_key_exists('sql', $agent)) {
                $this->err($errors, 'PK-015', "{$path}.sql", 'SQL is not allowed in agent definitions.');
            }

            if (array_key_exists('triggers', $agent)) {
                $triggers = $agent['triggers'];

                if (! is_array($triggers) || ! array_is_list($triggers)) {
                    $this->err($errors, 'PK-015', "{$path}.triggers", 'triggers must be a list.');
                } else {
                    foreach ($triggers as $k => $trigger) {
                        $tpath = "{$path}.triggers[{$k}]";

                        if (! $this->isMap($trigger)) {
                            $this->err($errors, 'PK-015', $tpath, 'Agent trigger must be a mapping.');

                            continue;
                        }

                        $type = $trigger['type'] ?? null;

                        if (! is_string($type) || ! in_array($type, self::AGENT_TRIGGER_TYPES, true)) {
                            $this->err($errors, 'PK-015', "{$tpath}.type", 'Agent trigger type must be schedule/qa/event/manual.');

                            continue;
                        }

                        if ($type === 'schedule' && (! is_string($trigger['cron'] ?? null) || trim($trigger['cron']) === '')) {
                            $this->err($errors, 'PK-015', "{$tpath}.cron", 'Scheduled agent trigger requires cron.');
                        }

                        if ($type === 'event' && (! is_string($trigger['event'] ?? null) || trim($trigger['event']) === '')) {
                            $this->err($errors, 'PK-015', "{$tpath}.event", 'Event agent trigger requires event.');
                        }
                    }
                }
            }

            if (array_key_exists('read', $agent)) {
                $read = $agent['read'];

                if (! is_array($read) || ! array_is_list($read)) {
                    $this->err($errors, 'PK-015', "{$path}.read", 'read must be a list of entity keys.');
                } else {
                    foreach ($read as $k => $entityKey) {
                        if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                            $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
                            $this->err($errors, 'PK-015', "{$path}.read[{$k}]", "Agent reads unknown entity [{$label}].");
                        }
                    }
                }
            }

            foreach (['output_schema', 'prompt'] as $assetKey) {
                if (! array_key_exists($assetKey, $agent)) {
                    continue;
                }

                $relative = $agent[$assetKey];

                if (! is_string($relative) || ! PackPath::isSafeRelative($relative)) {
                    $this->err($errors, 'PK-015', "{$path}.{$assetKey}", "Agent {$assetKey} must be a safe pack-relative path.");
                } else {
                    $status = $this->packAssetStatus($directory, $relative);

                    if ($status === 'escape') {
                        $this->err($errors, 'PK-PATH-001', "{$path}.{$assetKey}", "Agent asset [{$relative}] resolves outside the pack directory.");
                    } elseif ($status === 'missing') {
                        $this->warn($warnings, 'PK-W-AGENT-ASSET', "{$path}.{$assetKey}", "Agent asset [{$relative}] was not found in the pack.");
                    }
                }
            }

            if (array_key_exists('write_tools', $agent)) {
                $writeTools = $agent['write_tools'];

                if (! is_array($writeTools) || ! array_is_list($writeTools)) {
                    $this->err($errors, 'PK-017', "{$path}.write_tools", 'write_tools must be a list.');
                } else {
                    foreach ($writeTools as $k => $tool) {
                        $tpath = "{$path}.write_tools[{$k}]";

                        if (! is_string($tool) || preg_match('/^[a-z][a-z0-9_]{1,62}$/', $tool) !== 1) {
                            $this->err($errors, 'PK-017', $tpath, 'Write tool must be a snake_case identifier.');

                            continue;
                        }

                        $toolTarget = preg_match('/^update_(.+)$/', $tool, $matches) === 1 ? $matches[1] : null;

                        if ($this->isForbiddenAgentField($tool, $stateStatusFields)
                            || ($toolTarget !== null && $this->isForbiddenAgentField($toolTarget, $stateStatusFields))) {
                            $this->err($errors, 'PK-017', $tpath, "Write tool [{$tool}] targets a forbidden status/state/approval/quantity/system field.");

                            continue;
                        }

                        if (in_array($tool, $settings['agent_write_tools'], true)) {
                            continue;
                        }

                        if ($toolTarget !== null && $this->isDeclaredAiField($entities, $toolTarget, $stateStatusFields)) {
                            continue;
                        }

                        $this->err(
                            $errors,
                            'PK-017',
                            $tpath,
                            "Write tool [{$tool}] is not in the base whitelist and does not reference a declared ai: true field.",
                        );
                    }
                }
            }

            if (array_key_exists('write_fields', $agent)) {
                $writeFields = $agent['write_fields'];

                if (! is_array($writeFields) || ! array_is_list($writeFields)) {
                    $this->err($errors, 'PK-017', "{$path}.write_fields", 'write_fields must be a list.');
                } else {
                    foreach ($writeFields as $k => $wf) {
                        $wfPath = "{$path}.write_fields[{$k}]";
                        $entityKey = null;
                        $fieldKey = null;

                        if (is_string($wf) && str_contains($wf, '.')) {
                            [$entityKey, $fieldKey] = explode('.', $wf, 2);
                        } elseif ($this->isMap($wf)) {
                            $entityKey = $wf['entity'] ?? null;
                            $fieldKey = $wf['field'] ?? null;
                        }

                        if (! is_string($entityKey) || ! is_string($fieldKey) || $entityKey === '' || $fieldKey === '') {
                            $this->err($errors, 'PK-017', $wfPath, 'write_fields entry must be entity.field or {entity, field}.');

                            continue;
                        }

                        if ($this->isForbiddenAgentField($fieldKey, $stateStatusFields)) {
                            $this->err($errors, 'PK-017', $wfPath, "Field [{$fieldKey}] is a forbidden status/state/approval/quantity/system field.");

                            continue;
                        }

                        $field = $entities[$entityKey]['fields'][$fieldKey] ?? null;

                        if ($field === null) {
                            $this->err($errors, 'PK-017', $wfPath, "Field [{$entityKey}.{$fieldKey}] is not declared.");

                            continue;
                        }

                        if (($field['ai'] ?? false) !== true) {
                            $this->err($errors, 'PK-017', $wfPath, "Field [{$entityKey}.{$fieldKey}] must be declared ai: true for agent writes.");
                        }
                    }
                }
            }

            if (array_key_exists('human_gate', $agent)) {
                $gates = $agent['human_gate'];

                if (! is_array($gates) || ! array_is_list($gates)) {
                    $this->err($errors, 'PK-015', "{$path}.human_gate", 'human_gate must be a list.');
                } else {
                    foreach ($gates as $k => $gate) {
                        if (! is_string($gate) || preg_match(self::STATE_CODE_PATTERN, $gate) !== 1) {
                            $this->err($errors, 'PK-015', "{$path}.human_gate[{$k}]", 'human_gate entries must be snake_case identifiers.');
                        }
                    }
                }
            }

            if ($store) {
                $map[$code] = $agent;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, string>  $stateStatusFields
     */
    private function isDeclaredAiField(array $entities, string $fieldKey, array $stateStatusFields): bool
    {
        if ($this->isForbiddenAgentField($fieldKey, $stateStatusFields)) {
            return false;
        }

        foreach ($entities as $entity) {
            if (($entity['fields'][$fieldKey]['ai'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $stateStatusFields
     */
    private function isForbiddenAgentField(string $name, array $stateStatusFields = []): bool
    {
        $lower = strtolower($name);

        if (preg_match(self::FORBIDDEN_AGENT_TOKEN_PATTERN, $lower) === 1) {
            return true;
        }

        if (in_array($lower, EntityDefinition::SYSTEM_COLUMNS, true)) {
            return true;
        }

        foreach ($stateStatusFields as $field) {
            if ($lower === strtolower($field)) {
                return true;
            }
        }

        return false;
    }

    private function packAssetStatus(string $directory, string $relative): string
    {
        $candidate = $directory.'/'.$relative;
        $isLink = is_link($candidate);
        $real = realpath($candidate);

        if ($real === false) {
            return $isLink ? 'escape' : 'missing';
        }

        $realDirectory = realpath($directory);

        if ($realDirectory === false || ($real !== $realDirectory && ! str_starts_with($real, $realDirectory.'/'))) {
            return 'escape';
        }

        return is_file($real) ? 'ok' : 'missing';
    }

    private function isCoreReference(string $ref): bool
    {
        return str_starts_with($ref, 'sys_') || str_starts_with($ref, 'core_');
    }

    private function isValidReferenceIdentifier(string $ref): bool
    {
        if (! SchemaManager::isValidIdentifier($ref)) {
            return false;
        }

        return ! $this->isCoreReference($ref) || preg_match('/^(sys|core)_[a-z][a-z0-9_]{1,62}$/', $ref) === 1;
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     */
    private function referenceEntityExists(string $ref, array $entities): bool
    {
        if (isset($entities[$ref])) {
            return true;
        }

        foreach ($entities as $entity) {
            if ($entity['table'] === $ref) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     */
    private function entityKeyForTable(string $table, array $entities): ?string
    {
        foreach ($entities as $key => $entity) {
            if ($entity['table'] === $table) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $meta
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @param  list<array{path: string, code: string}>  $pendingAutomationRefs
     * @param  list<array{path: string, code: string}>  $pendingFormRefs
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
     */
    private function validateStates(
        array $files,
        array $meta,
        array $entities,
        array $settings,
        array &$errors,
        array &$pendingAutomationRefs,
        array &$pendingFormRefs,
    ): array {
        if (! array_key_exists('states', $files) || $files['states'] === null) {
            return [[], []];
        }

        $doc = $files['states'];

        if (! $this->isMap($doc)) {
            $this->err($errors, 'PK-011', 'files.states', 'states file must contain a mapping.');

            return [[], []];
        }

        $mainEntity = $doc['main_entity'] ?? null;
        $mainEntityValid = false;

        if (! is_string($mainEntity) || $mainEntity === '') {
            $this->err($errors, 'PK-011', 'states.main_entity', 'main_entity is required.');
        } elseif (! SchemaManager::isValidIdentifier($mainEntity)) {
            $this->err($errors, 'PK-001', 'states.main_entity', 'main_entity must be a valid entity key.');
        } elseif (! isset($entities[$mainEntity])) {
            $this->err($errors, 'PK-011', 'states.main_entity', "main_entity [{$mainEntity}] is not declared in entities.");
        } else {
            $mainEntityValid = true;

            if ($meta['mainObject'] !== null && $meta['mainObject']['entity'] !== $mainEntity) {
                $this->err(
                    $errors,
                    'PK-011',
                    'states.main_entity',
                    "states.main_entity [{$mainEntity}] must match manifest main_object.entity [{$meta['mainObject']['entity']}].",
                );
            }
        }

        $statusField = $doc['status_field'] ?? null;
        $statusFieldName = null;
        $enumDomain = null;
        $stateStatusFields = [];

        if (! is_string($statusField) || $statusField === '') {
            $this->err($errors, 'PK-011', 'states.status_field', 'status_field is required.');
        } elseif (! SchemaManager::isValidColumnIdentifier($statusField)) {
            $this->err($errors, 'PK-001', 'states.status_field', 'status_field must be a valid column identifier.');
        } else {
            $statusFieldName = $statusField;

            if ($mainEntityValid) {
                $field = $entities[$mainEntity]['fields'][$statusField] ?? null;

                if ($field === null) {
                    $this->err($errors, 'PK-011', 'states.status_field', "status_field [{$statusField}] is not a field of entity [{$mainEntity}].");
                } elseif (($field['type'] ?? null) !== 'enum') {
                    $this->err($errors, 'PK-010', 'states.status_field', "status_field [{$statusField}] must be an enum field.");
                } else {
                    $enumDomain = $entities[$mainEntity]['enums'][$statusField] ?? null;
                }
            }
        }

        if (is_string($mainEntity) && $mainEntity !== '' && $statusFieldName !== null) {
            $stateStatusFields[$mainEntity] = $statusFieldName;
        }

        $stateCodes = [];
        $stateDefs = [];
        $initialFlags = [];
        $terminalCount = 0;
        $statesRaw = $doc['states'] ?? null;

        if (! is_array($statesRaw) || ! array_is_list($statesRaw) || $statesRaw === []) {
            $this->err($errors, 'PK-011', 'states.states', 'states must be a non-empty list.');
            $statesRaw = [];
        }

        foreach ($statesRaw as $i => $state) {
            $path = "states.states[{$i}]";

            if (! $this->isMap($state)) {
                $this->err($errors, 'PK-011', $path, 'State must be a mapping.');

                continue;
            }

            $code = $state['code'] ?? null;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-011', "{$path}.code", 'State code is required.');

                continue;
            }

            if (preg_match(self::STATE_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "State code [{$code}] must match ^[a-z][a-z0-9_]{1,62}$.");

                continue;
            }

            if (isset($stateCodes[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate state code [{$code}].");

                continue;
            }

            foreach (['is_terminal', 'is_exception', 'allows_edit', 'sensitive', 'initial'] as $flag) {
                if (array_key_exists($flag, $state) && ! is_bool($state[$flag])) {
                    $this->err($errors, 'PK-011', "{$path}.{$flag}", "{$flag} must be a boolean.");
                }
            }

            if (array_key_exists('label', $state) && ! is_string($state['label'])) {
                $this->err($errors, 'PK-011', "{$path}.label", 'label must be a string.');
            }

            if (($state['is_terminal'] ?? false) === true) {
                $terminalCount++;
            }

            if (($state['initial'] ?? false) === true) {
                $initialFlags[] = $code;
            }

            if ($enumDomain !== null && ! in_array($code, $enumDomain, true)) {
                $this->err($errors, 'PK-010', "{$path}.code", "State [{$code}] is not in the status enum domain.");
            }

            $stateCodes[$code] = true;
            $stateDefs[$code] = $state;
        }

        $initial = $doc['initial'] ?? null;

        if ($initial !== null) {
            if (! is_string($initial) || $initial === '') {
                $this->err($errors, 'PK-011', 'states.initial', 'initial must be a state code.');
            } elseif (! isset($stateCodes[$initial])) {
                $this->err($errors, 'PK-011', 'states.initial', "initial state [{$initial}] is not declared in states.");
            }

            if (count($initialFlags) > 1) {
                $this->err($errors, 'PK-011', 'states.initial', 'Initial state must be unique; multiple states are marked initial: true.');
            } elseif (count($initialFlags) === 1 && is_string($initial) && $initialFlags[0] !== $initial) {
                $this->err($errors, 'PK-011', 'states.initial', 'Initial state is ambiguous: initial differs from the state marked initial: true.');
            }
        } elseif (count($initialFlags) === 0) {
            $this->err($errors, 'PK-011', 'states.initial', 'An initial state is required.');
        } elseif (count($initialFlags) > 1) {
            $this->err($errors, 'PK-011', 'states.initial', 'Initial state must be unique; multiple states are marked initial: true.');
        }

        if ($statesRaw !== [] && $terminalCount === 0) {
            $this->err($errors, 'PK-011', 'states.states', 'At least one terminal state (is_terminal: true) must be declared.');
        }

        $transitions = [];
        $transitionsRaw = $doc['transitions'] ?? [];

        if (! is_array($transitionsRaw) || ! array_is_list($transitionsRaw)) {
            $this->err($errors, 'PK-011', 'states.transitions', 'transitions must be a list.');
            $transitionsRaw = [];
        }

        foreach ($transitionsRaw as $i => $transition) {
            $path = "states.transitions[{$i}]";

            if (! $this->isMap($transition)) {
                $this->err($errors, 'PK-011', $path, 'Transition must be a mapping.');

                continue;
            }

            $code = $transition['code'] ?? null;
            $store = true;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-011', "{$path}.code", 'Transition code is required.');
                $store = false;
            } elseif (preg_match(self::STATE_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Transition code [{$code}] must be a snake_case identifier.");
                $store = false;
            } elseif (isset($transitions[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate transition code [{$code}].");
                $store = false;
            }

            $fromRaw = $transition['from'] ?? null;
            $from = is_string($fromRaw) ? [$fromRaw] : $fromRaw;

            if (! is_array($from) || ! array_is_list($from) || $from === []) {
                $this->err($errors, 'PK-011', "{$path}.from", 'from must be a non-empty list of states or ["*"].');
            } else {
                foreach ($from as $k => $stateCode) {
                    if ($stateCode === '*') {
                        continue;
                    }

                    if (! is_string($stateCode) || ! isset($stateCodes[$stateCode])) {
                        $label = is_string($stateCode) ? $stateCode : gettype($stateCode);
                        $this->err($errors, 'PK-011', "{$path}.from[{$k}]", "Transition source state [{$label}] does not exist.");
                    }
                }
            }

            $to = $transition['to'] ?? null;

            if (! is_string($to) || $to === '') {
                $this->err($errors, 'PK-011', "{$path}.to", 'to is required.');
            } elseif ($to !== 'same' && ! isset($stateCodes[$to])) {
                $this->err($errors, 'PK-011', "{$path}.to", "Transition target state [{$to}] does not exist.");
            } else {
                $requiresApproval = $transition['requires_approval'] ?? false;

                if (array_key_exists('requires_approval', $transition) && ! is_bool($requiresApproval)) {
                    $this->err($errors, 'PK-011', "{$path}.requires_approval", 'requires_approval must be a boolean.');
                }

                $target = $stateDefs[$to] ?? null;

                if ($target !== null && $requiresApproval !== true
                    && (($target['sensitive'] ?? false) === true || ($target['requires_approval'] ?? false) === true)) {
                    $this->err(
                        $errors,
                        'PK-011',
                        "{$path}.to",
                        "Transition into sensitive state [{$to}] requires requires_approval: true.",
                    );
                }
            }

            if (array_key_exists('guard', $transition)) {
                $guard = $transition['guard'];

                if (! is_string($guard)) {
                    $this->err($errors, 'PK-011', "{$path}.guard", 'guard must be a string.');
                } else {
                    $guardError = GuardExpressionValidator::validate($guard, $settings['builtin_guards']);

                    if ($guardError !== null) {
                        $this->err($errors, 'PK-011', "{$path}.guard", $guardError);
                    }
                }
            }

            if (array_key_exists('trigger', $transition)) {
                $trigger = $transition['trigger'];

                if (! is_string($trigger) || $trigger === '') {
                    $this->err($errors, 'PK-011', "{$path}.trigger", 'trigger must be a string.');
                } elseif (str_starts_with($trigger, 'automation:')) {
                    $autoCode = substr($trigger, strlen('automation:'));

                    if ($autoCode === '') {
                        $this->err($errors, 'PK-011', "{$path}.trigger", 'trigger automation code is required.');
                    } else {
                        $pendingAutomationRefs[] = ['path' => "{$path}.trigger", 'code' => $autoCode];
                    }
                } elseif (str_starts_with($trigger, 'form:')) {
                    $formCode = substr($trigger, strlen('form:'));

                    if ($formCode === '') {
                        $this->err($errors, 'PK-011', "{$path}.trigger", 'trigger form code is required.');
                    } else {
                        $pendingFormRefs[] = ['path' => "{$path}.trigger", 'code' => $formCode];
                    }
                } elseif (! in_array($trigger, ['manual', 'timer', 'user'], true) && ! str_starts_with($trigger, 'schedule:')) {
                    $this->err($errors, 'PK-011', "{$path}.trigger", "Unsupported transition trigger [{$trigger}].");
                }
            }

            if (array_key_exists('actions', $transition)) {
                $actions = $transition['actions'];

                if (! is_array($actions) || ! array_is_list($actions)) {
                    $this->err($errors, 'PK-011', "{$path}.actions", 'actions must be a list.');
                } else {
                    foreach ($actions as $k => $action) {
                        if (! is_string($action) || preg_match('/^[a-z][a-z0-9_]*:[A-Za-z0-9_.\-]+$/', $action) !== 1) {
                            $this->err($errors, 'PK-011', "{$path}.actions[{$k}]", 'Transition action must match type:target.');
                        }
                    }
                }
            }

            if ($store) {
                $transitions[$code] = $transition;
            }
        }

        return [$transitions, $stateStatusFields];
    }

    private const BUILTIN_SCANS = [
        'purchase_due' => ['purchase_order', 'plan_delivery_date'],
        'task_overdue' => ['design_task', 'plan_finish'],
        'no_clock_in' => ['work_time_record', 'start_time'],
        'delivery_due' => ['delivery_acceptance', 'delivery_date'],
    ];

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, array<string, mixed>>  $roles
     * @param  array<string, array<string, mixed>>  $agents
     * @param  array<string, array<string, mixed>>  $transitions
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @return array<string, array<string, mixed>>
     */
    private function validateAutomations(
        array $list,
        array $entities,
        array $roles,
        array $agents,
        array $transitions,
        array $settings,
        array &$errors,
    ): array {
        $map = [];

        foreach ($list as $i => $automation) {
            $path = "automations[{$i}]";

            if (! $this->isMap($automation)) {
                $this->err($errors, 'PK-014', $path, 'Automation must be a mapping.');

                continue;
            }

            $code = $automation['code'] ?? null;
            $store = true;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-014', "{$path}.code", 'Automation code is required.');
                $store = false;
            } elseif (preg_match(self::AUTOMATION_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Automation code [{$code}] must match ^A[0-9]+$.");
                $store = false;
            } elseif (isset($map[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate automation code [{$code}].");
                $store = false;
            }

            if (! is_string($automation['name'] ?? null) || trim((string) $automation['name']) === '') {
                $this->err($errors, 'PK-014', "{$path}.name", 'Automation name is required.');
            }

            $trigger = $automation['trigger'] ?? null;

            if (! $this->isMap($trigger)) {
                $this->err($errors, 'PK-014', "{$path}.trigger", 'trigger is required and must be a mapping.');
            } else {
                $type = $trigger['type'] ?? null;

                if (! is_string($type) || ! in_array($type, $settings['automation_triggers'], true)) {
                    $this->err($errors, 'PK-014', "{$path}.trigger.type", 'Automation trigger type must be event/schedule/manual.');
                } elseif ($type === 'event') {
                    $event = $trigger['event'] ?? null;

                    if (! is_string($event) || preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$/', $event) !== 1) {
                        $this->err($errors, 'PK-014', "{$path}.trigger.event", 'Event trigger must be <entity>.<event>.');
                    } else {
                        $eventEntity = explode('.', $event, 2)[0];

                        if (! isset($entities[$eventEntity])) {
                            $this->err($errors, 'PK-014', "{$path}.trigger.event", "Event trigger references unknown entity [{$eventEntity}].");
                        }
                    }
                } elseif ($type === 'schedule') {
                    $cron = $trigger['cron'] ?? null;

                    if (! is_string($cron) || trim($cron) === '') {
                        $this->err($errors, 'PK-014', "{$path}.trigger.cron", 'Schedule trigger requires cron.');
                    } else {
                        $parts = preg_split('/\s+/', trim($cron)) ?: [];

                        if (count($parts) < 5 || count($parts) > 6) {
                            $this->err($errors, 'PK-014', "{$path}.trigger.cron", 'cron must have 5 (or 6) whitespace-separated fields.');
                        }
                    }

                    if (array_key_exists('scan', $trigger)) {
                        $this->validateScheduleScan($trigger['scan'], $entities, "{$path}.trigger.scan", $errors);
                    }
                }
            }

            if (array_key_exists('conditions', $automation)) {
                $conditions = $automation['conditions'];

                if (! is_array($conditions) || ! array_is_list($conditions)) {
                    $this->err($errors, 'PK-014', "{$path}.conditions", 'conditions must be a list.');
                } else {
                    foreach ($conditions as $k => $condition) {
                        if (! is_string($condition)) {
                            $this->err($errors, 'PK-014', "{$path}.conditions[{$k}]", 'Condition must be a string.');

                            continue;
                        }

                        $guardError = GuardExpressionValidator::validate($condition, $settings['builtin_guards']);

                        if ($guardError !== null) {
                            $this->err($errors, 'PK-014', "{$path}.conditions[{$k}]", $guardError);
                        }
                    }
                }
            }

            $actions = $automation['actions'] ?? null;

            if (! is_array($actions) || ! array_is_list($actions) || $actions === []) {
                $this->err($errors, 'PK-014', "{$path}.actions", 'actions must be a non-empty list.');
                $actions = [];
            }

            foreach ($actions as $k => $action) {
                $apath = "{$path}.actions[{$k}]";

                if (! $this->isMap($action)) {
                    $this->err($errors, 'PK-014', $apath, 'Action must be a mapping.');

                    continue;
                }

                if (array_key_exists('sql', $action)) {
                    $this->err($errors, 'PK-014', "{$apath}.sql", 'SQL is not allowed in automation actions.');
                }

                $type = $action['type'] ?? null;

                if (! is_string($type) || ! in_array($type, $settings['automation_actions'], true)) {
                    $this->err($errors, 'PK-014', "{$apath}.type", 'Action type is not whitelisted.');

                    continue;
                }

                if ($type === 'call_webhook' && ! $settings['allow_webhook_automation']) {
                    $this->err($errors, 'PK-014', "{$apath}.type", 'call_webhook is disabled by default.');

                    continue;
                }

                $entity = $action['entity'] ?? null;
                $needsEntity = in_array($type, ['create_record', 'update_record', 'transition', 'create_task', 'update_ai_field'], true);

                if ($needsEntity) {
                    if (! is_string($entity) || ! isset($entities[$entity])) {
                        $label = is_string($entity) ? $entity : gettype($entity);
                        $this->err($errors, 'PK-014', "{$apath}.entity", "Action references unknown entity [{$label}].");
                        $entity = null;
                    }
                }

                if ($type === 'transition') {
                    $transitionCode = $action['action'] ?? null;

                    if (! is_string($transitionCode) || ! isset($transitions[$transitionCode])) {
                        $label = is_string($transitionCode) ? $transitionCode : gettype($transitionCode);
                        $this->err($errors, 'PK-014', "{$apath}.action", "Transition action [{$label}] is not declared in states.yaml.");
                    }
                }

                if ($type === 'notify' && array_key_exists('recipients', $action)) {
                    $recipients = $action['recipients'];

                    if (! is_array($recipients) || ! array_is_list($recipients)) {
                        $this->err($errors, 'PK-014', "{$apath}.recipients", 'notify recipients must be a list.');
                    } else {
                        foreach ($recipients as $r => $recipient) {
                            if (! is_string($recipient) || preg_match(self::ROLE_CODE_PATTERN, $recipient) !== 1) {
                                $this->err($errors, 'PK-014', "{$apath}.recipients[{$r}]", 'notify recipient must be a role code (R#).');
                            } elseif (! isset($roles[$recipient])) {
                                $this->err($errors, 'PK-014', "{$apath}.recipients[{$r}]", "notify references unknown role [{$recipient}].");
                            }
                        }
                    }
                }

                if ($type === 'invoke_agent') {
                    $agentCode = $action['agent'] ?? $action['code'] ?? null;

                    if (! is_string($agentCode) || ! isset($agents[$agentCode])) {
                        $label = is_string($agentCode) ? $agentCode : gettype($agentCode);
                        $this->err($errors, 'PK-014', "{$apath}.agent", "invoke_agent references unknown agent [{$label}].");
                    }
                }

                if ($type === 'update_ai_field' && $entity !== null) {
                    $fieldKey = $action['field'] ?? null;
                    $field = is_string($fieldKey) ? ($entities[$entity]['fields'][$fieldKey] ?? null) : null;

                    if ($field === null) {
                        $label = is_string($fieldKey) ? $fieldKey : gettype($fieldKey);
                        $this->err($errors, 'PK-014', "{$apath}.field", "update_ai_field references unknown field [{$entity}.{$label}].");
                    } elseif (($field['ai'] ?? false) !== true) {
                        $this->err($errors, 'PK-014', "{$apath}.field", "update_ai_field target [{$entity}.{$fieldKey}] must be declared ai: true.");
                    }
                }

                if (in_array($type, ['create_record', 'update_record'], true) && array_key_exists('data', $action) && ! $this->isMap($action['data'])) {
                    $this->err($errors, 'PK-014', "{$apath}.data", 'Action data must be a mapping.');
                }
            }

            if (array_key_exists('idempotency', $automation) && ! is_string($automation['idempotency'])) {
                $this->err($errors, 'PK-014', "{$path}.idempotency", 'idempotency must be a string.');
            }

            if ($store) {
                $map[$code] = $automation;
            }
        }

        return $map;
    }

    /**
     * Schedule scan must either name a built-in scan whose target entity and
     * time field exist in this pack, or declare a generic scan mapping whose
     * entity/time_field/filters reference pack fields.
     *
     * @param  array<string, array<string, mixed>>  $entities
     * @param  list<ValidationIssue>  $errors
     */
    private function validateScheduleScan(mixed $scan, array $entities, string $path, array &$errors): void
    {
        if (is_string($scan)) {
            $name = trim($scan);
            $builtin = self::BUILTIN_SCANS[$name] ?? null;

            if ($builtin === null) {
                $this->err($errors, 'PK-014', $path, "Unknown scan [{$name}]; declare a generic scan mapping instead.");

                return;
            }

            [$entity, $timeField] = $builtin;

            if (! isset($entities[$entity])) {
                $this->err($errors, 'PK-014', $path, "Scan [{$name}] targets entity [{$entity}] which is not defined in this pack.");

                return;
            }

            if (! isset($entities[$entity]['fields'][$timeField])) {
                $this->err($errors, 'PK-014', $path, "Scan [{$name}] time_field [{$timeField}] is not defined on [{$entity}].");
            }

            return;
        }

        if (! $this->isMap($scan)) {
            $this->err($errors, 'PK-014', $path, 'scan must be a builtin scan name or a mapping.');

            return;
        }

        $entity = $scan['entity'] ?? null;

        if (! is_string($entity) || ! isset($entities[$entity])) {
            $this->err($errors, 'PK-014', $path.'.entity', 'scan entity must reference a pack entity.');

            return;
        }

        $timeField = $scan['time_field'] ?? null;

        if (! is_string($timeField) || ! $this->scanFieldExists($entities[$entity], $timeField)) {
            $this->err($errors, 'PK-014', $path.'.time_field', 'scan time_field must be a field of the scan entity.');
        }

        if (array_key_exists('filters', $scan)) {
            $filters = $scan['filters'];

            if ($filters !== [] && ! $this->isMap($filters)) {
                $this->err($errors, 'PK-014', $path.'.filters', 'scan filters must be a mapping.');
            } elseif (is_array($filters)) {
                foreach (array_keys($filters) as $filterField) {
                    if (! is_string($filterField) || ! $this->scanFieldExists($entities[$entity], $filterField)) {
                        $label = is_string($filterField) ? $filterField : (string) $filterField;
                        $this->err($errors, 'PK-014', $path.'.filters.'.$label, "scan filter references unknown field [{$label}].");
                    }
                }
            }
        }

        if (array_key_exists('overdue_only', $scan) && ! is_bool($scan['overdue_only'])) {
            $this->err($errors, 'PK-014', $path.'.overdue_only', 'scan overdue_only must be a boolean.');
        }

        if (array_key_exists('threshold_key', $scan) && ! is_string($scan['threshold_key'])) {
            $this->err($errors, 'PK-014', $path.'.threshold_key', 'scan threshold_key must be a string.');
        }

        if (array_key_exists('advance_days_expr', $scan)
            && ! is_string($scan['advance_days_expr'])
            && ! is_int($scan['advance_days_expr'])) {
            $this->err($errors, 'PK-014', $path.'.advance_days_expr', 'scan advance_days_expr must be a string or integer.');
        }
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function scanFieldExists(array $entity, string $field): bool
    {
        if (isset($entity['fields'][$field])) {
            return true;
        }

        return in_array($field, EntityDefinition::SYSTEM_COLUMNS, true);
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, array<string, mixed>>  $roles
     * @param  array<string, array<string, mixed>>  $automations
     * @param  list<ValidationIssue>  $errors
     * @param  list<array{path: string, code: string}>  $pendingFormRefs
     * @return array<string, array<string, mixed>>
     */
    private function validateForms(
        array $list,
        array $entities,
        array $roles,
        array $automations,
        array &$errors,
        array &$pendingFormRefs,
    ): array {
        $map = [];

        foreach ($list as $i => $form) {
            $path = "forms[{$i}]";

            if (! $this->isMap($form)) {
                $this->err($errors, 'PK-013', $path, 'Form must be a mapping.');

                continue;
            }

            $code = $form['code'] ?? null;
            $store = true;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-013', "{$path}.code", 'Form code is required.');
                $store = false;
            } elseif (preg_match(self::FORM_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Form code [{$code}] must match ^F[0-9]+$.");
                $store = false;
            } elseif (isset($map[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate form code [{$code}].");
                $store = false;
            }

            if (! is_string($form['name'] ?? null) || trim((string) $form['name']) === '') {
                $this->err($errors, 'PK-013', "{$path}.name", 'Form name is required.');
            }

            $entityKey = $form['entity'] ?? null;
            $allowedFields = null;

            if (! is_string($entityKey) || $entityKey === '') {
                $this->err($errors, 'PK-013', "{$path}.entity", 'Form entity is required.');
            } elseif (! isset($entities[$entityKey])) {
                $this->err($errors, 'PK-013', "{$path}.entity", "Form references unknown entity [{$entityKey}].");
            } else {
                $allowedFields = array_merge(
                    array_keys($entities[$entityKey]['fields']),
                    EntityDefinition::SYSTEM_COLUMNS,
                );
            }

            if (array_key_exists('mode', $form) && (! is_string($form['mode']) || trim($form['mode']) === '')) {
                $this->err($errors, 'PK-013', "{$path}.mode", 'mode must be a non-empty string.');
            }

            if (array_key_exists('roles', $form)) {
                $formRoles = $form['roles'];

                if (! is_array($formRoles) || ! array_is_list($formRoles)) {
                    $this->err($errors, 'PK-013', "{$path}.roles", 'roles must be a list.');
                } else {
                    foreach ($formRoles as $k => $roleCode) {
                        if (! is_string($roleCode) || preg_match(self::ROLE_CODE_PATTERN, $roleCode) !== 1) {
                            $this->err($errors, 'PK-001', "{$path}.roles[{$k}]", 'Form role must be a role code (R#).');
                        } elseif (! isset($roles[$roleCode])) {
                            $this->err($errors, 'PK-013', "{$path}.roles[{$k}]", "Form references unknown role [{$roleCode}].");
                        }
                    }
                }
            }

            if (array_key_exists('sections', $form)) {
                $sections = $form['sections'];

                if (! is_array($sections) || ! array_is_list($sections)) {
                    $this->err($errors, 'PK-013', "{$path}.sections", 'sections must be a list.');
                } else {
                    foreach ($sections as $s => $section) {
                        $spath = "{$path}.sections[{$s}]";

                        if (! $this->isMap($section)) {
                            $this->err($errors, 'PK-013', $spath, 'Form section must be a mapping.');

                            continue;
                        }

                        if (array_key_exists('fields', $section)) {
                            $this->validateFormFields($section['fields'], "{$spath}.fields", $allowedFields, $entityKey, $errors);
                        }
                    }
                }
            }

            if (array_key_exists('fields', $form)) {
                $this->validateFormFields($form['fields'], "{$path}.fields", $allowedFields, $entityKey, $errors);
            }

            if (array_key_exists('validations', $form)) {
                $validations = $form['validations'];

                if (! is_array($validations) || ! array_is_list($validations)) {
                    $this->err($errors, 'PK-013', "{$path}.validations", 'validations must be a list.');
                } else {
                    foreach ($validations as $v => $validation) {
                        $vpath = "{$path}.validations[{$v}]";

                        if (! $this->isMap($validation)) {
                            $this->err($errors, 'PK-013', $vpath, 'Form validation must be a mapping.');

                            continue;
                        }

                        $fieldKey = $validation['field'] ?? null;

                        if (! is_string($fieldKey) || ($allowedFields !== null && ! in_array($fieldKey, $allowedFields, true))) {
                            $label = is_string($fieldKey) ? $fieldKey : gettype($fieldKey);
                            $this->err($errors, 'PK-013', "{$vpath}.field", "Form validation references unknown field [{$label}].");
                        }

                        if (! is_string($validation['rule'] ?? null) || trim((string) $validation['rule']) === '') {
                            $this->err($errors, 'PK-013', "{$vpath}.rule", 'Form validation rule is required.');
                        }
                    }
                }
            }

            if (array_key_exists('actions', $form)) {
                $actions = $form['actions'];

                if (! is_array($actions) || ! array_is_list($actions)) {
                    $this->err($errors, 'PK-013', "{$path}.actions", 'actions must be a list.');
                } else {
                    foreach ($actions as $a => $action) {
                        $apath = "{$path}.actions[{$a}]";

                        if (! $this->isMap($action)) {
                            $this->err($errors, 'PK-013', $apath, 'Form action must be a mapping.');

                            continue;
                        }

                        $actionCode = $action['code'] ?? null;

                        if (! is_string($actionCode) || preg_match(self::STATE_CODE_PATTERN, $actionCode) !== 1) {
                            $this->err($errors, 'PK-001', "{$apath}.code", 'Form action code must be a snake_case identifier.');
                        }

                        if (array_key_exists('type', $action) && (! is_string($action['type']) || trim($action['type']) === '')) {
                            $this->err($errors, 'PK-013', "{$apath}.type", 'Form action type must be a string.');
                        }

                        if (array_key_exists('on_success', $action)) {
                            $onSuccess = $action['on_success'];

                            if (! is_string($onSuccess) || preg_match('/^(automation|form):([A-Za-z0-9_]+)$/', $onSuccess, $matches) !== 1) {
                                $this->err($errors, 'PK-013', "{$apath}.on_success", 'on_success must be automation:<code> or form:<code>.');
                            } elseif ($matches[1] === 'automation') {
                                if (! isset($automations[$matches[2]])) {
                                    $this->err($errors, 'PK-013', "{$apath}.on_success", "on_success references unknown automation [{$matches[2]}].");
                                }
                            } else {
                                if (preg_match(self::FORM_CODE_PATTERN, $matches[2]) !== 1) {
                                    $this->err($errors, 'PK-013', "{$apath}.on_success", 'on_success references invalid form code.');
                                } else {
                                    $pendingFormRefs[] = ['path' => "{$apath}.on_success", 'code' => $matches[2]];
                                }
                            }
                        }
                    }
                }
            }

            if (array_key_exists('submit_api', $form)) {
                $api = $form['submit_api'];

                if (! is_string($api)
                    || preg_match('/^(GET|POST|PUT|PATCH|DELETE) \/api\/v1\/[A-Za-z0-9_\-\/]+$/', $api) !== 1
                    || str_contains($api, '..')) {
                    $this->err($errors, 'PK-013', "{$path}.submit_api", 'submit_api must be "<METHOD> /api/v1/<path>".');
                }
            }

            if ($store) {
                $map[$code] = $form;
            }
        }

        return $map;
    }

    /**
     * @param  list<ValidationIssue>  $errors
     * @param  list<string>|null  $allowedFields
     */
    private function validateFormFields(mixed $fields, string $path, ?array $allowedFields, ?string $entityKey, array &$errors): void
    {
        if (! is_array($fields) || ! array_is_list($fields)) {
            $this->err($errors, 'PK-013', $path, 'Form fields must be a list.');

            return;
        }

        if ($allowedFields === null) {
            return;
        }

        foreach ($fields as $k => $fieldKey) {
            if (! is_string($fieldKey) || ! in_array($fieldKey, $allowedFields, true)) {
                $label = is_string($fieldKey) ? $fieldKey : gettype($fieldKey);
                $this->err($errors, 'PK-013', "{$path}[{$k}]", "Form field [{$label}] does not exist on entity [{$entityKey}].");
            }
        }
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, array<string, mixed>>  $roles
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDashboards(
        array $list,
        array $entities,
        array $roles,
        array $settings,
        array &$errors,
    ): void {
        $seen = [];

        foreach ($list as $i => $dashboard) {
            $path = "dashboards[{$i}]";

            if (! $this->isMap($dashboard)) {
                $this->err($errors, 'PK-016', $path, 'Dashboard must be a mapping.');

                continue;
            }

            $code = $dashboard['code'] ?? null;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-016', "{$path}.code", 'Dashboard code is required.');
            } elseif (preg_match(self::DASHBOARD_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Dashboard code [{$code}] must match ^DB[0-9]+$.");
            } elseif (isset($seen[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate dashboard code [{$code}].");
            } elseif (is_string($code)) {
                $seen[$code] = true;
            }

            if (! is_string($dashboard['name'] ?? null) || trim((string) $dashboard['name']) === '') {
                $this->err($errors, 'PK-016', "{$path}.name", 'Dashboard name is required.');
            }

            if (array_key_exists('roles', $dashboard)) {
                $dashboardRoles = $dashboard['roles'];

                if (! is_array($dashboardRoles) || ! array_is_list($dashboardRoles)) {
                    $this->err($errors, 'PK-016', "{$path}.roles", 'roles must be a list.');
                } else {
                    foreach ($dashboardRoles as $k => $roleCode) {
                        if (! is_string($roleCode) || preg_match(self::ROLE_CODE_PATTERN, $roleCode) !== 1) {
                            $this->err($errors, 'PK-001', "{$path}.roles[{$k}]", 'Dashboard role must be a role code (R#).');
                        } elseif (! isset($roles[$roleCode])) {
                            $this->err($errors, 'PK-016', "{$path}.roles[{$k}]", "Dashboard references unknown role [{$roleCode}].");
                        }
                    }
                }
            }

            $widgets = $dashboard['widgets'] ?? null;

            if (! is_array($widgets) || ! array_is_list($widgets) || $widgets === []) {
                $this->err($errors, 'PK-016', "{$path}.widgets", 'widgets must be a non-empty list.');

                continue;
            }

            foreach ($widgets as $w => $widget) {
                $wpath = "{$path}.widgets[{$w}]";

                if (! $this->isMap($widget)) {
                    $this->err($errors, 'PK-016', $wpath, 'Widget must be a mapping.');

                    continue;
                }

                if (array_key_exists('type', $widget) && (! is_string($widget['type']) || trim($widget['type']) === '')) {
                    $this->err($errors, 'PK-016', "{$wpath}.type", 'Widget type must be a string.');
                }

                $query = $widget['query'] ?? null;

                if (! $this->isMap($query)) {
                    $this->err($errors, 'PK-016', "{$wpath}.query", 'Widget query is required and must be a mapping.');

                    continue;
                }

                $this->validateDashboardQuery($query, "{$wpath}.query", $entities, $settings, $errors);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDashboardQuery(
        array $query,
        string $path,
        array $entities,
        array $settings,
        array &$errors,
    ): void {
        foreach ($query as $key => $value) {
            if (! in_array($key, $settings['dashboard_query_keys'], true)) {
                $this->err($errors, 'PK-016', "{$path}.{$key}", "Query key [{$key}] is not allowed; raw SQL is forbidden.");

                continue;
            }

            if (in_array($key, ['aggregates', 'filters', 'time_field', 'date_from', 'date_to'], true)) {
                $this->validateDashboardQueryDslKey($key, $value, $query, "{$path}.{$key}", $entities, $errors);

                continue;
            }

            if ($key === 'entity') {
                if (! is_string($value) || ! isset($entities[$value])) {
                    $label = is_string($value) ? $value : gettype($value);
                    $this->err($errors, 'PK-016', "{$path}.entity", "Query references unknown entity [{$label}].");
                }

                continue;
            }

            if ($key === 'filter') {
                if (! is_string($value)) {
                    $this->err($errors, 'PK-016', "{$path}.filter", 'filter must be a string.');
                } elseif (preg_match('/[;`$]|--|\/\*|\*\//', $value) === 1
                    || preg_match('/\b(select|insert|update|delete|drop|alter|create|truncate|grant|revoke|union|exec|execute)\b/i', $value) === 1) {
                    $this->err($errors, 'PK-016', "{$path}.filter", 'filter contains disallowed SQL.');
                }

                continue;
            }

            if ($key === 'limit') {
                if (! is_int($value) || $value < 1 || $value > 10000) {
                    $this->err($errors, 'PK-016', "{$path}.limit", 'limit must be an integer between 1 and 10000.');
                }

                continue;
            }

            if (in_array($key, ['group_by', 'count', 'field'], true)) {
                $entityKey = $query['entity'] ?? null;
                $allowed = is_string($entityKey) && isset($entities[$entityKey])
                    ? array_merge(array_keys($entities[$entityKey]['fields']), EntityDefinition::SYSTEM_COLUMNS)
                    : null;
                $columns = $key === 'group_by' && is_array($value) ? $value : [$value];

                if ($columns === []) {
                    $this->err($errors, 'PK-016', "{$path}.{$key}", "{$key} must reference entity fields.");

                    continue;
                }

                if ($key === 'group_by' && ! array_is_list($columns)) {
                    $this->err($errors, 'PK-016', "{$path}.group_by", 'group_by must be a field or list of fields.');

                    continue;
                }

                if ($allowed !== null) {
                    foreach ($columns as $c => $column) {
                        if (! is_string($column) || ! in_array($column, $allowed, true)) {
                            $label = is_string($column) ? $column : gettype($column);
                            $this->err($errors, 'PK-016', "{$path}.{$key}[{$c}]", "Query references unknown field [{$label}].");
                        }
                    }
                }

                continue;
            }

            if (in_array($key, ['order', 'order_by', 'aggregate'], true)) {
                if (is_string($value)) {
                    if (preg_match('/[;`$]|--|\/\*|\*\//', $value) === 1) {
                        $this->err($errors, 'PK-016', "{$path}.{$key}", "{$key} contains disallowed characters.");
                    }
                } elseif (! $this->isMap($value) && ! (is_array($value) && array_is_list($value))) {
                    $this->err($errors, 'PK-016', "{$path}.{$key}", "{$key} must be a string or mapping.");
                } elseif ($key === 'order_by' && is_array($value) && array_is_list($value)) {
                    $this->validateDashboardOrderBy($value, $query, "{$path}.order_by", $entities, $errors);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDashboardQueryDslKey(
        string $key,
        mixed $value,
        array $query,
        string $path,
        array $entities,
        array &$errors,
    ): void {
        $entityKey = $query['entity'] ?? null;
        $allowed = is_string($entityKey) && isset($entities[$entityKey])
            ? array_merge(array_keys($entities[$entityKey]['fields']), EntityDefinition::SYSTEM_COLUMNS)
            : null;

        if ($key === 'aggregates') {
            if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 20) {
                $this->err($errors, 'PK-016', $path, 'aggregates must be a non-empty list of at most 20 entries.');

                return;
            }

            foreach ($value as $i => $agg) {
                $apath = "{$path}[{$i}]";

                if (! $this->isMap($agg)) {
                    $this->err($errors, 'PK-016', $apath, 'Aggregate must be a mapping.');

                    continue;
                }

                foreach (array_keys($agg) as $aggKey) {
                    if (! in_array($aggKey, ['fn', 'field', 'as'], true)) {
                        $this->err($errors, 'PK-016', "{$apath}.{$aggKey}", 'Aggregate key is not allowed.');
                    }
                }

                $fn = $agg['fn'] ?? null;
                $validFn = is_string($fn) && in_array($fn, ['count', 'sum', 'avg', 'min', 'max'], true);

                if (! $validFn) {
                    $this->err($errors, 'PK-016', "{$apath}.fn", 'Aggregate function must be count, sum, avg, min or max.');
                }

                $field = $agg['field'] ?? null;
                if (! ($fn === 'count' && ($field === null || $field === '*'))) {
                    if (! is_string($field) || ($allowed !== null && ! in_array($field, $allowed, true))) {
                        $label = is_string($field) ? $field : gettype($field);
                        $this->err($errors, 'PK-016', "{$apath}.field", "Query references unknown field [{$label}].");
                    }
                }

                if (array_key_exists('as', $agg)) {
                    $alias = $agg['as'];
                    if (! is_string($alias) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $alias) !== 1) {
                        $this->err($errors, 'PK-016', "{$apath}.as", 'Aggregate alias identifier is invalid.');
                    }
                }
            }

            return;
        }

        if ($key === 'filters') {
            if (! is_array($value) || ! array_is_list($value) || count($value) > 30) {
                $this->err($errors, 'PK-016', $path, 'filters must be a list of at most 30 entries.');

                return;
            }

            foreach ($value as $i => $filter) {
                $fpath = "{$path}[{$i}]";

                if (! $this->isMap($filter)) {
                    $this->err($errors, 'PK-016', $fpath, 'Filter must be a mapping.');

                    continue;
                }

                foreach (array_keys($filter) as $filterKey) {
                    if (! in_array($filterKey, ['field', 'op', 'value'], true)) {
                        $this->err($errors, 'PK-016', "{$fpath}.{$filterKey}", 'Filter key is not allowed.');
                    }
                }

                $field = $filter['field'] ?? null;
                if (! is_string($field) || ($allowed !== null && ! in_array($field, $allowed, true))) {
                    $label = is_string($field) ? $field : gettype($field);
                    $this->err($errors, 'PK-016', "{$fpath}.field", "Query references unknown field [{$label}].");
                }

                $op = $filter['op'] ?? null;
                if (! is_string($op) || ! in_array(strtolower($op), ['eq', 'ne', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between', 'like', 'is_null'], true)) {
                    $this->err($errors, 'PK-016', "{$fpath}.op", 'Filter operator is not allowed.');

                    continue;
                }

                try {
                    QueryValue::assertFilterValue(strtolower($op), $filter['value'] ?? null, array_key_exists('value', $filter), "{$fpath}.value");
                } catch (Throwable $exception) {
                    $this->err($errors, 'PK-016', "{$fpath}.value", $exception->getMessage());
                }
            }

            return;
        }

        if ($key === 'time_field') {
            if (! is_string($value)) {
                $this->err($errors, 'PK-016', $path, 'time_field must be a field identifier.');

                return;
            }

            if ($allowed !== null && ! in_array($value, $allowed, true)) {
                $this->err($errors, 'PK-016', $path, "Query references unknown field [{$value}].");

                return;
            }

            $type = $this->dashboardFieldType($value, $entities, $query);
            if ($allowed !== null && $type !== null && ! in_array($type, ['date', 'datetime'], true)) {
                $this->err($errors, 'PK-016', $path, "Field [{$value}] is not a date or datetime field.");
            }

            return;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            $this->err($errors, 'PK-016', $path, "{$key} must use the YYYY-MM-DD format.");

            return;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (! checkdate($month, $day, $year)) {
            $this->err($errors, 'PK-016', $path, "{$key} is not a valid date.");

            return;
        }

        if ($key === 'date_to' && is_string($query['date_from'] ?? null)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $query['date_from']) === 1
            && $value < $query['date_from']) {
            $this->err($errors, 'PK-016', $path, 'date_to must be on or after date_from.');
        }
    }

    /**
     * @param  list<mixed>  $value
     * @param  array<string, mixed>  $query
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDashboardOrderBy(array $value, array $query, string $path, array $entities, array &$errors): void
    {
        if (count($value) > 10) {
            $this->err($errors, 'PK-016', $path, 'order_by must contain at most 10 entries.');

            return;
        }

        $entityKey = $query['entity'] ?? null;
        $allowed = is_string($entityKey) && isset($entities[$entityKey])
            ? array_merge(array_keys($entities[$entityKey]['fields']), EntityDefinition::SYSTEM_COLUMNS)
            : null;
        $orderable = $allowed;
        $aggregates = $query['aggregates'] ?? null;

        if (is_array($aggregates) && array_is_list($aggregates)) {
            $aliases = [];
            foreach ($aggregates as $agg) {
                if (! $this->isMap($agg) || ! is_string($agg['fn'] ?? null)) {
                    continue;
                }
                $alias = $agg['as'] ?? null;
                if (! is_string($alias)) {
                    $field = $agg['field'] ?? null;
                    $alias = $agg['fn'] === 'count' && ($field === null || $field === '*')
                        ? 'count'
                        : ($agg['fn'] === 'count' ? 'count_'.$field : $agg['fn'].'_'.$field);
                }
                $aliases[] = $alias;
            }
            $groupBy = is_array($query['group_by'] ?? null) && array_is_list($query['group_by']) ? $query['group_by'] : [];
            $orderable = array_values(array_filter(array_merge($groupBy, $aliases), 'is_string'));
        }

        foreach ($value as $i => $item) {
            $ipath = "{$path}[{$i}]";
            $field = null;
            $direction = null;

            if (is_array($item) && array_is_list($item) && count($item) === 2) {
                [$field, $direction] = $item;
            } elseif ($this->isMap($item)) {
                $field = $item['field'] ?? null;
                $direction = $item['direction'] ?? $item['dir'] ?? null;
            }

            if (! is_string($field) || ($orderable !== null && ! in_array($field, $orderable, true))) {
                $label = is_string($field) ? $field : gettype($field);
                $this->err($errors, 'PK-016', $ipath, "Query order references unknown field [{$label}].");
            }

            if (! is_string($direction) || ! in_array(strtolower($direction), ['asc', 'desc'], true)) {
                $this->err($errors, 'PK-016', $ipath, 'Order direction must be asc or desc.');
            }
        }
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $query
     */
    private function dashboardFieldType(string $field, array $entities, array $query): ?string
    {
        $entityKey = $query['entity'] ?? null;
        if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
            return null;
        }

        $type = $entities[$entityKey]['fields'][$field]['type'] ?? null;
        if (is_string($type)) {
            return $type;
        }

        return match ($field) {
            'created_at', 'updated_at' => 'datetime',
            'id', 'tenant_id', 'version', 'created_by', 'updated_by' => 'integer',
            'record_status' => 'string',
            default => null,
        };
    }

    /**
     * @param  list<mixed>  $list
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, array<string, mixed>>  $forms
     * @param  array<string, array<string, mixed>>  $automations
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     */
    private function validatePokaYoke(
        array $list,
        array $entities,
        array $forms,
        array $automations,
        array $settings,
        array &$errors,
    ): void {
        $seen = [];

        foreach ($list as $i => $rule) {
            $path = "poka_yoke[{$i}]";

            if (! $this->isMap($rule)) {
                $this->err($errors, 'PK-018', $path, 'Poka-yoke rule must be a mapping.');

                continue;
            }

            $code = $rule['code'] ?? null;

            if (! is_string($code) || $code === '') {
                $this->err($errors, 'PK-018', "{$path}.code", 'Poka-yoke code is required.');
            } elseif (preg_match(self::POKA_YOKE_CODE_PATTERN, $code) !== 1) {
                $this->err($errors, 'PK-001', "{$path}.code", "Poka-yoke code [{$code}] must match ^PY[0-9]+$.");
            } elseif (isset($seen[$code])) {
                $this->err($errors, 'PK-002', "{$path}.code", "Duplicate poka-yoke code [{$code}].");
            } elseif (is_string($code)) {
                $seen[$code] = true;
            }

            $message = $rule['message'] ?? null;

            if (! is_string($message) || $this->isPlaceholder($message)) {
                $this->err($errors, 'PK-018', "{$path}.message", 'Poka-yoke message is required and must not be a placeholder.');
            }

            $scope = $rule['scope'] ?? $rule['entity'] ?? null;

            if (! is_string($scope) || $this->isPlaceholder($scope)) {
                $this->err($errors, 'PK-018', "{$path}.scope", 'Poka-yoke scope is required.');
            } elseif (! $this->pokaYokeScopeExists($scope, $entities, $forms, $automations)) {
                $this->err($errors, 'PK-018', "{$path}.scope", "Poka-yoke scope [{$scope}] does not reference an existing entity/form/automation.");
            }

            if (array_key_exists('form', $rule)) {
                $formCode = $rule['form'];

                if (! is_string($formCode) || ! isset($forms[$formCode])) {
                    $label = is_string($formCode) ? $formCode : gettype($formCode);
                    $this->err($errors, 'PK-018', "{$path}.form", "Poka-yoke references unknown form [{$label}].");
                }
            }

            if (array_key_exists('automation', $rule)) {
                $autoCode = $rule['automation'];

                if (! is_string($autoCode) || ! isset($automations[$autoCode])) {
                    $label = is_string($autoCode) ? $autoCode : gettype($autoCode);
                    $this->err($errors, 'PK-018', "{$path}.automation", "Poka-yoke references unknown automation [{$label}].");
                }
            }

            if (array_key_exists('event', $rule) && (! is_string($rule['event']) || $this->isPlaceholder($rule['event']))) {
                $this->err($errors, 'PK-018', "{$path}.event", 'Poka-yoke event must be a non-empty string.');
            }

            $hasGuard = false;

            if (array_key_exists('guard', $rule)) {
                $guard = $rule['guard'];

                if (! is_string($guard) || $this->isPlaceholder($guard)) {
                    $this->err($errors, 'PK-018', "{$path}.guard", 'Poka-yoke guard must be a non-empty expression.');
                } else {
                    $guardError = GuardExpressionValidator::validate($guard, $settings['builtin_guards']);

                    if ($guardError !== null) {
                        $this->err($errors, 'PK-018', "{$path}.guard", $guardError);
                    } else {
                        $hasGuard = true;
                    }
                }
            }

            $hasBuiltin = false;

            if (array_key_exists('implemented', $rule)) {
                $implemented = $rule['implemented'];

                if (! is_string($implemented) || $this->isPlaceholder($implemented)) {
                    $this->err($errors, 'PK-018', "{$path}.implemented", 'implemented must be builtin:<name>.');
                } elseif (preg_match('/^builtin:([a-z][a-z0-9_]+)$/', $implemented, $matches) !== 1) {
                    $this->err($errors, 'PK-018', "{$path}.implemented", 'implemented must be builtin:<name>.');
                } elseif (! in_array($matches[1], $settings['builtin_validations'], true)) {
                    $this->err(
                        $errors,
                        'PK-018',
                        "{$path}.implemented",
                        "Builtin validation [{$matches[1]}] is not provided by the base.",
                    );
                } else {
                    $hasBuiltin = true;
                }
            }

            if (! $hasGuard && ! $hasBuiltin) {
                $this->err($errors, 'PK-018', $path, 'Poka-yoke rule must declare a guard expression or builtin implementation.');
            }
        }
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, array<string, mixed>>  $forms
     * @param  array<string, array<string, mixed>>  $automations
     */
    private function pokaYokeScopeExists(string $scope, array $entities, array $forms, array $automations): bool
    {
        if (isset($entities[$scope]) || isset($forms[$scope]) || isset($automations[$scope])) {
            return true;
        }

        if (str_starts_with($scope, 'entity:')) {
            return isset($entities[substr($scope, strlen('entity:'))]);
        }

        if (str_starts_with($scope, 'form:')) {
            return isset($forms[substr($scope, strlen('form:'))]);
        }

        if (str_starts_with($scope, 'automation:')) {
            return isset($automations[substr($scope, strlen('automation:'))]);
        }

        return false;
    }

    private function isPlaceholder(string $value): bool
    {
        $trimmed = trim($value);

        return $trimmed === ''
            || preg_match('/\b(TODO|TBD|FIXME|PLACEHOLDER)\b/i', $trimmed) === 1
            || preg_match('/^<[^>]+>$/', $trimmed) === 1;
    }

    /**
     * @param  array<string, mixed>  $migrations
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     */
    private function validateMigrations(
        array $migrations,
        array $entities,
        ?string $packId,
        array $settings,
        array &$errors,
        ?string $manifestVersion = null,
    ): void {
        $knownFields = [];

        foreach ($entities as $key => $entity) {
            $knownFields[$key] = array_merge(array_keys($entity['fields']), EntityDefinition::SYSTEM_COLUMNS);
        }

        $versions = [];
        $migratedFields = [];

        foreach ($migrations as $filename => $doc) {
            $base = "migrations/{$filename}";

            if ($doc === null) {
                $this->err($errors, 'PK-019', $base, 'Migration file is empty.');

                continue;
            }

            if ($this->isMap($doc) && array_key_exists('migrations', $doc)) {
                $list = $doc['migrations'];

                if (! is_array($list) || ! array_is_list($list)) {
                    $this->err($errors, 'PK-019', "{$base}.migrations", 'migrations must be a list.');

                    continue;
                }
            } elseif (is_array($doc) && array_is_list($doc)) {
                $list = $doc;
            } else {
                $this->err($errors, 'PK-019', $base, 'Migration file must contain a list of versioned migration blocks.');

                continue;
            }

            foreach ($list as $b => $block) {
                $bpath = "{$base}[{$b}]";

                if (! $this->isMap($block)) {
                    $this->err($errors, 'PK-019', $bpath, 'Migration block must be a mapping.');

                    continue;
                }

                $version = $block['version'] ?? null;

                if (! is_string($version) || preg_match(self::SEMVER_PATTERN, $version) !== 1) {
                    $this->err($errors, 'PK-019', "{$bpath}.version", 'Migration version must be valid SemVer.');
                } elseif (isset($versions[$version])) {
                    $this->err($errors, 'PK-019', "{$bpath}.version", "Duplicate migration version [{$version}].");
                } else {
                    $versions[$version] = true;
                }

                $steps = $block['steps'] ?? null;

                if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
                    $this->err($errors, 'PK-019', "{$bpath}.steps", 'Migration block must declare a non-empty steps list.');

                    continue;
                }

                foreach ($steps as $s => $step) {
                    $spath = "{$bpath}.steps[{$s}]";

                    if (! $this->isMap($step)) {
                        $this->err($errors, 'PK-019', $spath, 'Migration step must be a mapping.');

                        continue;
                    }

                    $type = $step['type'] ?? null;

                    if (! is_string($type) || ! in_array($type, $settings['migration_steps'], true)) {
                        $label = is_string($type) ? $type : gettype($type);
                        $this->err($errors, 'PK-019', "{$spath}.type", "Migration step type [{$label}] is not whitelisted.");

                        continue;
                    }

                    if (array_key_exists('sql', $step)) {
                        $this->err($errors, 'PK-019', "{$spath}.sql", 'Raw SQL is not allowed in migration steps.');

                        continue;
                    }

                    $this->validateMigrationStep(
                        $type,
                        $step,
                        $spath,
                        $entities,
                        $knownFields,
                        $packId,
                        $settings,
                        $errors,
                        $version,
                        $manifestVersion,
                        $migratedFields,
                    );
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, list<string>>  $knownFields
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @param  array<string, array<string, bool>>  $migratedFields
     */
    private function validateMigrationStep(
        string $type,
        array $step,
        string $path,
        array $entities,
        array &$knownFields,
        ?string $packId,
        array $settings,
        array &$errors,
        ?string $blockVersion,
        ?string $manifestVersion,
        array &$migratedFields,
    ): void {
        if ($type === 'add_column') {
            $entityKey = $step['entity'] ?? null;

            if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
                $this->err($errors, 'PK-019', "{$path}.entity", "add_column references unknown entity [{$label}].");

                return;
            }

            $field = $step['field'] ?? null;

            if (! $this->isMap($field)) {
                $this->err($errors, 'PK-019', "{$path}.field", 'add_column requires a field mapping.');

                return;
            }

            $fieldKey = $field['key'] ?? null;
            $fieldType = $field['type'] ?? null;

            if (! is_string($fieldKey) || ! SchemaManager::isValidColumnIdentifier($fieldKey)) {
                $this->err($errors, 'PK-019', "{$path}.field.key", 'Column key must be a valid column identifier.');

                return;
            }

            if (in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true)) {
                $this->err($errors, 'PK-019', "{$path}.field.key", "Field [{$fieldKey}] must not redefine a system column.");

                return;
            }

            $alreadyKnown = in_array($fieldKey, $knownFields[$entityKey], true);

            if ($alreadyKnown) {
                // A pack's own version blocks may add fields already declared in the
                // target manifest schema; future blocks must not redefine them.
                $allowedExisting = $blockVersion !== null
                    && $manifestVersion !== null
                    && preg_match(self::SEMVER_PATTERN, $blockVersion) === 1
                    && preg_match(self::SEMVER_PATTERN, $manifestVersion) === 1
                    && Comparator::lessThanOrEqualTo($blockVersion, $manifestVersion)
                    && isset($entities[$entityKey]['fields'][$fieldKey])
                    && ! isset($migratedFields[$entityKey][$fieldKey]);

                if (! $allowedExisting) {
                    $this->err($errors, 'PK-019', "{$path}.field.key", "Field [{$fieldKey}] already exists on entity [{$entityKey}].");

                    return;
                }

                $migratedFields[$entityKey][$fieldKey] = true;
            }

            if (! is_string($fieldType) || ! in_array($fieldType, $settings['field_types'], true)) {
                $label = is_string($fieldType) ? $fieldType : gettype($fieldType);
                $this->err($errors, 'PK-019', "{$path}.field.type", "Field type [{$label}] is not whitelisted.");

                return;
            }

            if ($fieldType === 'enum' && ! is_string($field['dictionary'] ?? null)
                && ! (is_array($field['values'] ?? null) && $field['values'] !== [])) {
                $this->err($errors, 'PK-019', "{$path}.field", 'Enum column must declare dictionary or values.');

                return;
            }

            if ($fieldType === 'reference') {
                $ref = $field['ref'] ?? null;

                if (! is_string($ref) || $ref === '') {
                    $this->err($errors, 'PK-019', "{$path}.field.ref", 'Reference column must declare ref.');

                    return;
                }

                if (! $this->isValidReferenceIdentifier($ref)) {
                    $this->err($errors, 'PK-019', "{$path}.field.ref", "Reference target [{$ref}] must be an entity key or valid sys_/core_ identifier.");

                    return;
                }

                if (! $this->isCoreReference($ref) && ! $this->referenceEntityExists($ref, $entities)) {
                    $this->err($errors, 'PK-019', "{$path}.field.ref", "Reference target [{$ref}] is not declared in entities.");

                    return;
                }
            }

            if ($fieldType === 'decimal'
                && (! is_int($field['precision'] ?? null) || ! is_int($field['scale'] ?? null))) {
                $this->err($errors, 'PK-019', "{$path}.field", 'Decimal column must declare precision and scale.');

                return;
            }

            if (! $alreadyKnown) {
                $knownFields[$entityKey][] = $fieldKey;
            }

            return;
        }

        if ($type === 'add_index' || $type === 'create_index') {
            $entityKey = $step['entity'] ?? null;

            if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
                $this->err($errors, 'PK-019', "{$path}.entity", "{$type} references unknown entity [{$label}].");

                return;
            }

            $columns = $step['columns'] ?? null;

            if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
                $this->err($errors, 'PK-019', "{$path}.columns", "{$type} requires a non-empty columns list.");

                return;
            }

            foreach ($columns as $c => $column) {
                if (! is_string($column) || ! in_array($column, $knownFields[$entityKey], true)) {
                    $label = is_string($column) ? $column : gettype($column);
                    $this->err($errors, 'PK-019', "{$path}.columns[{$c}]", "Index column [{$label}] does not exist on entity [{$entityKey}].");
                }
            }

            return;
        }

        if ($type === 'alter_column_nullable') {
            $entityKey = $step['entity'] ?? null;
            $fieldKey = $step['field'] ?? null;

            if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
                $this->err($errors, 'PK-019', "{$path}.entity", "alter_column_nullable references unknown entity [{$label}].");

                return;
            }

            if (! is_string($fieldKey) || ! in_array($fieldKey, $knownFields[$entityKey], true)) {
                $label = is_string($fieldKey) ? $fieldKey : gettype($fieldKey);
                $this->err($errors, 'PK-019', "{$path}.field", "alter_column_nullable references unknown field [{$label}].");
            }

            if (! is_bool($step['nullable'] ?? null)) {
                $this->err($errors, 'PK-019', "{$path}.nullable", 'alter_column_nullable requires a boolean nullable.');
            }

            return;
        }

        if ($type === 'add_dictionary_item') {
            $dictCode = $step['dict_code'] ?? null;

            if (! is_string($dictCode) || preg_match(self::DICTIONARY_CODE_PATTERN, $dictCode) !== 1) {
                $this->err($errors, 'PK-019', "{$path}.dict_code", 'dict_code must match <PACK>.<name>.');
            } elseif ($packId !== null && ! str_starts_with($dictCode, $packId.'.')) {
                $this->err($errors, 'PK-019', "{$path}.dict_code", "dict_code must be namespaced under {$packId}.");
            }

            $itemCode = $step['item_code'] ?? null;

            if (! is_string($itemCode) || preg_match('/^[A-Za-z0-9_.-]+$/', $itemCode) !== 1) {
                $this->err($errors, 'PK-019', "{$path}.item_code", 'item_code is required.');
            }

            if (! is_string($step['item_label'] ?? null) || trim((string) $step['item_label']) === '') {
                $this->err($errors, 'PK-019', "{$path}.item_label", 'item_label is required.');
            }

            return;
        }

        if ($type === 'data_map') {
            $this->validateDataMapSource(
                $step['source'] ?? null,
                "{$path}.source",
                $entities,
                $knownFields,
                $errors,
            );
            $this->validateDataMapTarget(
                $step['target'] ?? null,
                "{$path}.target",
                $entities,
                $knownFields,
                $errors,
            );
        }
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, list<string>>  $knownFields
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDataMapSource(
        mixed $source,
        string $path,
        array $entities,
        array $knownFields,
        array &$errors,
    ): void {
        if (is_string($source)) {
            $trimmed = trim($source);

            if ($trimmed === '' || preg_match('/[;`$\\\\]|--|\/\*|\*\//', $trimmed) === 1) {
                $this->err($errors, 'PK-019', $path, 'data_map source must be a single declarative select statement.');

                return;
            }

            if (preg_match('/^sql:\s*select\s+(.+?)\s+from\s+([a-z][a-z0-9_]{2,62})(?:\s+where\s+(.+))?$/is', $trimmed, $matches) !== 1) {
                $this->err($errors, 'PK-019', $path, 'data_map source must match "sql:select <columns> from <table> [where <condition>]".');

                return;
            }

            $table = $matches[2];

            if ($table !== strtolower($table) || ! SchemaManager::isValidIdentifier($table)) {
                $this->err($errors, 'PK-019', $path, 'data_map source table must be a lowercase identifier.');

                return;
            }

            $entityKey = $this->entityKeyForTable($table, $entities);

            if ($entityKey === null) {
                $this->err($errors, 'PK-019', $path, "data_map source references unknown table [{$table}].");

                return;
            }

            $columns = array_map('trim', explode(',', trim($matches[1])));

            foreach ($columns as $column) {
                if ($column === '' || $column !== strtolower($column) || ! SchemaManager::isValidColumnIdentifier($column)) {
                    $this->err($errors, 'PK-019', $path, 'data_map source columns must be lowercase identifiers separated by commas.');

                    return;
                }

                if (! in_array($column, $knownFields[$entityKey], true)) {
                    $this->err($errors, 'PK-019', $path, "data_map source column [{$column}] does not exist on table [{$table}].");

                    return;
                }
            }

            $where = isset($matches[3]) ? trim((string) $matches[3]) : '';

            if ($where !== '') {
                $whereError = GuardExpressionValidator::validate($where, []);

                if ($whereError !== null) {
                    $this->err($errors, 'PK-019', $path, "data_map source where is not allowed: {$whereError}");
                }
            }

            return;
        }

        if ($this->isMap($source)) {
            foreach ($source as $key => $unused) {
                if (! is_string($key) || ! in_array($key, ['entity', 'columns', 'where'], true)) {
                    $this->err($errors, 'PK-019', $path, "Unknown data_map source key [{$key}].");

                    return;
                }
            }

            $entityKey = $source['entity'] ?? null;

            if (! is_string($entityKey) || ! isset($entities[$entityKey])) {
                $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
                $this->err($errors, 'PK-019', "{$path}.entity", "data_map source references unknown entity [{$label}].");

                return;
            }

            $columns = $source['columns'] ?? null;

            if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
                $this->err($errors, 'PK-019', "{$path}.columns", 'data_map source columns must be a non-empty list.');
            } else {
                foreach ($columns as $k => $column) {
                    if (! is_string($column) || ! SchemaManager::isValidColumnIdentifier($column)
                        || ! in_array($column, $knownFields[$entityKey], true)) {
                        $label = is_string($column) ? $column : gettype($column);
                        $this->err($errors, 'PK-019', "{$path}.columns[{$k}]", "data_map source column [{$label}] does not exist on entity [{$entityKey}].");
                    }
                }
            }

            if (array_key_exists('where', $source)) {
                $where = $source['where'];

                if (! is_string($where) || trim($where) === '') {
                    $this->err($errors, 'PK-019', "{$path}.where", 'data_map source where must be a non-empty guard expression.');
                } else {
                    $whereError = GuardExpressionValidator::validate($where, []);

                    if ($whereError !== null) {
                        $this->err($errors, 'PK-019', "{$path}.where", "data_map source where is not allowed: {$whereError}");
                    }
                }
            }

            return;
        }

        $this->err($errors, 'PK-019', $path, 'data_map source is required.');
    }

    /**
     * @param  array<string, array{table: string, fields: array<string, array<string, mixed>>, enums: array<string, list<string>>}>  $entities
     * @param  array<string, list<string>>  $knownFields
     * @param  list<ValidationIssue>  $errors
     */
    private function validateDataMapTarget(
        mixed $target,
        string $path,
        array $entities,
        array $knownFields,
        array &$errors,
    ): void {
        $entityKey = null;
        $fieldKey = null;

        if (is_string($target) && str_contains($target, '.')) {
            [$entityKey, $fieldKey] = explode('.', $target, 2);
        } elseif ($this->isMap($target)) {
            foreach ($target as $key => $unused) {
                if (! is_string($key) || ! in_array($key, ['entity', 'field'], true)) {
                    $this->err($errors, 'PK-019', $path, "Unknown data_map target key [{$key}].");

                    return;
                }
            }

            $entityKey = $target['entity'] ?? null;
            $fieldKey = $target['field'] ?? null;
        }

        if (! is_string($entityKey) || $entityKey === '' || ! is_string($fieldKey) || $fieldKey === '') {
            $this->err($errors, 'PK-019', $path, 'data_map target must be {entity, field} or "<entity>.<field>".');

            return;
        }

        if (! isset($entities[$entityKey])) {
            $this->err($errors, 'PK-019', "{$path}.entity", "data_map target references unknown entity [{$entityKey}].");

            return;
        }

        if (! in_array($fieldKey, $knownFields[$entityKey], true)) {
            $this->err($errors, 'PK-019', "{$path}.field", "data_map target field [{$fieldKey}] does not exist on entity [{$entityKey}].");
        }
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, int>  $declared
     * @param  array<string, mixed>  $settings
     * @param  list<ValidationIssue>  $errors
     * @param  list<ValidationIssue>  $warnings
     */
    private function validateCounts(array $counts, array $declared, array $settings, array &$errors, array &$warnings): void
    {
        foreach (['tables', 'forms', 'automations', 'agents', 'dashboards'] as $key) {
            $limit = $settings['limits'][$key] ?? null;

            if (is_int($limit) && $counts[$key] > $limit) {
                $this->err(
                    $errors,
                    'PK-020',
                    "counts.{$key}",
                    "Pack declares {$counts[$key]} {$key}, exceeding the configured limit of {$limit}.",
                );
            }
        }

        foreach ($declared as $key => $value) {
            if ($value !== $counts[$key]) {
                $this->warn(
                    $warnings,
                    'PK-W-COUNT',
                    "manifest.counts.{$key}",
                    "Declared count {$value} differs from parsed count {$counts[$key]}.",
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, int>  $counts
     * @param  list<ValidationIssue>  $errors
     */
    private function buildManifest(PackSource $source, array $meta, array $counts, array &$errors): ?PackManifest
    {
        $files = [];

        foreach ($meta['entrypoints'] as $key => $unused) {
            if (array_key_exists($key, $source->files)) {
                $files[$key] = $source->files[$key];
            }
        }

        $migrations = $source->migrations;
        ksort($migrations, SORT_STRING);

        $document = [
            'pack_id' => $meta['packId'],
            'name' => $meta['name'],
            'version' => $meta['version'],
            'core_version' => $meta['coreVersion'],
            'description' => $meta['description'],
            'main_object' => $meta['mainObject'],
            'entrypoints' => $meta['entrypoints'],
            'capabilities_required' => $meta['capabilities'],
            'schema_compat' => $meta['schemaCompat'],
            'files' => $files,
            'migrations' => $migrations,
        ];

        if ($meta['declaredCounts'] !== []) {
            $document['counts'] = $meta['declaredCounts'];
        }

        try {
            $checksum = PackManifest::checksumFor($document);
        } catch (JsonException) {
            $this->err($errors, 'PK-MANIFEST-001', 'manifest', 'Manifest contains values that cannot be encoded as JSON.');

            return null;
        }

        return new PackManifest(
            packId: (string) $meta['packId'],
            name: (string) $meta['name'],
            version: (string) $meta['version'],
            coreVersionRange: (string) $meta['coreVersion'],
            description: (string) $meta['description'],
            mainObject: $meta['mainObject'],
            counts: $counts,
            declaredCounts: $meta['declaredCounts'],
            entrypoints: $meta['entrypoints'],
            capabilitiesRequired: $meta['capabilities'],
            schemaCompat: $meta['schemaCompat'],
            signature: $meta['signature'],
            files: $files,
            migrations: $migrations,
            manifestChecksum: $checksum,
            directory: $source->directory,
        );
    }

    /**
     * @param  list<ValidationIssue>  $errors
     */
    private function hasIssue(array $errors, string $code, string $path): bool
    {
        foreach ($errors as $issue) {
            if ($issue->code === $code && $issue->path === $path) {
                return true;
            }
        }

        return false;
    }

    private function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * @param  list<ValidationIssue>  $errors
     */
    private function err(array &$errors, string $code, string $path, string $message): void
    {
        $errors[] = new ValidationIssue($code, $path, $message);
    }

    /**
     * @param  list<ValidationIssue>  $warnings
     */
    private function warn(array &$warnings, string $code, string $path, string $message): void
    {
        $warnings[] = new ValidationIssue($code, $path, $message);
    }
}
