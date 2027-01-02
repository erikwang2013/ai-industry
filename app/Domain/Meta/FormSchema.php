<?php

namespace App\Domain\Meta;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Form\ActionRegistry;
use App\Domain\Form\FieldRuleParser;
use App\Domain\Form\FormException;
use App\Domain\Pack\PackI18n;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;

/**
 * Builds the runtime form schema from core.pack_installed_definition (form body)
 * merged with the tenant's active pack binding entity fields from
 * core.pack_registry.manifest['files']['entities']['entities'].
 *
 * Supports both form shapes seen in the repo: PackManifestValidator list-shaped
 * fields/sections and design 03 map-shaped fields with component overrides.
 */
class FormSchema
{
    public function __construct(
        private readonly FormFieldSchema $fieldSchema,
        private readonly PermissionService $permissions,
        private readonly SchemaManager $schemas,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function load(int $tenantId, string $formCode, ?SysUser $user = null): array
    {
        if ($tenantId <= 0) {
            throw new FormException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new FormException('TENANT_NOT_FOUND', 404, "Tenant [{$tenantId}] was not found.");
        }

        if ($tenant->status === 'terminated') {
            throw new FormException('TENANT_TERMINATED', 403, "Tenant [{$tenantId}] is terminated.");
        }

        if ($user !== null && (int) $user->tenant_id !== $tenantId) {
            throw new RbacAccessDeniedException('tenant_mismatch');
        }

        $definition = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'form')
            ->where('code', $formCode)
            ->first();

        $body = $definition instanceof PackInstalledDefinition ? $definition->body_json : null;

        if (! is_array($body)) {
            throw new FormException('FORM_NOT_FOUND', 404, "Form [{$formCode}] was not found for tenant [{$tenantId}].");
        }

        return $this->build($tenantId, $formCode, $body, $user);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function build(int $tenantId, string $formCode, array $body, ?SysUser $user): array
    {
        $entityKey = $body['entity'] ?? null;

        if (! is_string($entityKey) || ! SchemaManager::isValidIdentifier($entityKey)) {
            throw new FormException('FORM_INVALID', 422, "Form [{$formCode}] has no valid entity.");
        }

        [$schemaName, $entity, $entityFieldDefs, $entityValidations] = $this->resolveEntity($tenantId, $formCode, $entityKey);

        $userRoles = $user !== null ? $this->userRoleCodes($user) : [];
        $formRoles = FormFieldSchema::stringList($body['roles'] ?? []);

        if ($user !== null && $formRoles !== [] && array_intersect($formRoles, $userRoles) === []) {
            throw new RbacAccessDeniedException('form_role_denied');
        }

        $overrides = $this->fieldOverrides($body['fields'] ?? null);
        $sections = $this->sections($body['sections'] ?? null);
        $order = [];

        foreach ($sections as $section) {
            foreach ($section['fields'] as $fieldKey) {
                $order[] = $fieldKey;
            }
        }

        foreach (array_keys($overrides) as $fieldKey) {
            $order[] = $fieldKey;
        }

        [$validations, $validationRules] = $this->validations($body['validations'] ?? null, $order);
        $formVisibleWhen = $body['visible_when'] ?? null;
        $knownTypes = config('pack.field_types');
        $fields = [];
        $dictionaryCache = [];

        foreach (array_values(array_unique($order)) as $fieldKey) {
            if (! SchemaManager::isValidColumnIdentifier($fieldKey)) {
                throw new FormException('FORM_FIELD_INVALID', 422, "Field [{$fieldKey}] has an invalid identifier.");
            }

            $definition = $entityFieldDefs[$fieldKey] ?? FormFieldSchema::SYSTEM_FIELDS[$fieldKey] ?? null;

            if ($definition === null) {
                throw new FormException('FORM_FIELD_UNKNOWN', 422, "Field [{$fieldKey}] is not defined on entity [{$entityKey}].");
            }

            $field = $this->fieldSchema->build(
                $tenantId,
                $fieldKey,
                $definition,
                $overrides[$fieldKey] ?? [],
                $validationRules[$fieldKey] ?? [],
                $formVisibleWhen,
                $knownTypes,
                $dictionaryCache,
            );

            $fieldRoles = $field['roles'];

            if ($user !== null && $fieldRoles !== [] && array_intersect($fieldRoles, $userRoles) === []) {
                continue;
            }

            $fields[$fieldKey] = $field;
        }

        $visibleSections = [];

        foreach ($sections as $section) {
            $sectionFields = array_values(array_filter(
                $section['fields'],
                static fn (string $fieldKey): bool => isset($fields[$fieldKey]),
            ));

            if ($sectionFields === [] && $section['fields'] !== []) {
                continue;
            }

            $section['fields'] = $sectionFields;
            $visibleSections[] = $section;
        }

        $validations = array_values(array_filter(
            $validations,
            static fn (array $entry): bool => isset($fields[$entry['field']]),
        ));

        $actions = $this->actions($formCode, $body['actions'] ?? null, $user);
        $entityTable = is_string($entity['table_name'] ?? null) ? $entity['table_name'] : $entityKey;
        $primaryKey = $entity['primary_key'] ?? $entity['pk'] ?? 'id';
        $titleField = $body['title_field'] ?? null;
        $layout = $body['layout'] ?? null;

        return [
            'code' => $formCode,
            'name' => is_string($body['name'] ?? null) ? (string) PackI18n::t($body['name']) : $formCode,
            'entity' => $entityKey,
            'entity_table' => $entityTable,
            'schema_name' => $schemaName,
            'primary_key' => is_string($primaryKey) ? $primaryKey : 'id',
            'mode' => is_string($body['mode'] ?? null) ? $body['mode'] : 'full',
            'title_field' => is_string($titleField) ? $titleField : null,
            'roles' => $formRoles,
            'layout' => is_array($layout) ? $layout : null,
            'sections' => $visibleSections,
            'fields' => $fields,
            'validations' => $validations,
            'visible_when' => is_array($formVisibleWhen) ? $formVisibleWhen : null,
            'actions' => $actions,
            'on_submit' => $body['on_submit'] ?? $body['submit_api'] ?? null,
            'submit_api' => $body['submit_api'] ?? null,
            'entity_validations' => $entityValidations,
        ];
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>, 3: list<array{rule: string, expr: string|null}>}
     */
    private function resolveEntity(int $tenantId, string $formCode, string $entityKey): array
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            throw new FormException('PACK_BINDING_MISSING', 422, "Tenant [{$tenantId}] has no active pack binding for form [{$formCode}].");
        }

        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();

        $manifest = $registry instanceof PackRegistry ? $registry->manifest : null;
        $entities = is_array($manifest) ? ($manifest['files']['entities']['entities'] ?? null) : null;

        if (! is_array($entities)) {
            throw new FormException('PACK_REGISTRY_MISSING', 422, "Pack registry [{$binding->pack_id}@{$binding->pack_version}] has no entity definitions.");
        }

        $entity = null;

        foreach ($entities as $candidate) {
            if (is_array($candidate) && ($candidate['key'] ?? null) === $entityKey) {
                $entity = $candidate;

                break;
            }
        }

        if (! is_array($entity) || ! is_array($entity['fields'] ?? null)) {
            throw new FormException('FORM_ENTITY_NOT_FOUND', 422, "Entity [{$entityKey}] is not defined in pack manifest [{$binding->pack_id}].");
        }

        $fieldDefs = [];

        foreach ($entity['fields'] as $definition) {
            if (! is_array($definition)) {
                continue;
            }

            $key = $definition['key'] ?? null;

            if (! is_string($key) || ! SchemaManager::isValidColumnIdentifier($key)) {
                throw new FormException('FORM_INVALID', 422, "Entity [{$entityKey}] contains an invalid field definition.");
            }

            $fieldDefs[$key] = $definition;
        }

        $table = $entity['table_name'] ?? $entityKey;
        $primaryKey = $entity['primary_key'] ?? $entity['pk'] ?? 'id';

        if (! is_string($table) || ! SchemaManager::isValidIdentifier($table)) {
            throw new FormException('FORM_INVALID', 422, "Entity [{$entityKey}] has an invalid table name.");
        }

        if (! is_string($primaryKey) || ! SchemaManager::isValidColumnIdentifier($primaryKey)) {
            throw new FormException('FORM_INVALID', 422, "Entity [{$entityKey}] has an invalid primary key.");
        }

        $bindingSchema = (string) $binding->schema_name;
        $schemaName = SchemaManager::isTenantSchema($bindingSchema)
            ? $bindingSchema
            : $this->schemas->tenantSchema($tenantId);

        $validations = [];

        foreach ((is_array($entity['validations'] ?? null) ? $entity['validations'] : []) as $validation) {
            if (! is_array($validation) || ! is_string($validation['rule'] ?? null) || trim($validation['rule']) === '') {
                continue;
            }

            $validations[] = [
                'rule' => trim($validation['rule']),
                'expr' => is_string($validation['expr'] ?? null) && trim($validation['expr']) !== '' ? $validation['expr'] : null,
            ];
        }

        return [$schemaName, $entity, $fieldDefs, $validations];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fieldOverrides(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $overrides = [];

        if (array_is_list($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && $item !== '') {
                    $overrides[$item] = $overrides[$item] ?? [];
                }
            }

            return $overrides;
        }

        foreach ($raw as $key => $override) {
            if (is_string($key) && $key !== '') {
                $overrides[$key] = is_array($override) ? $override : [];
            }
        }

        return $overrides;
    }

    /**
     * @return list<array{key: string, title: string, fields: list<string>}>
     */
    private function sections(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $sections = [];
        $index = 0;

        foreach ($raw as $section) {
            if (! is_array($section)) {
                continue;
            }

            $index++;
            $key = is_string($section['key'] ?? null) && $section['key'] !== '' ? $section['key'] : 'section_'.$index;
            $title = is_string($section['title'] ?? null) && $section['title'] !== '' ? (string) PackI18n::t($section['title']) : $key;
            $fields = [];

            foreach ((is_array($section['fields'] ?? null) ? $section['fields'] : []) as $fieldKey) {
                if (is_string($fieldKey) && $fieldKey !== '') {
                    $fields[] = $fieldKey;
                }
            }

            $sections[] = ['key' => $key, 'title' => $title, 'fields' => $fields];
        }

        return $sections;
    }

    /**
     * @param  list<string>  $order
     * @return array{0: list<array{field: string, rule: string, expr?: string}>, 1: array<string, list<string>>}
     */
    private function validations(mixed $raw, array &$order): array
    {
        if (! is_array($raw)) {
            return [[], []];
        }

        $validations = [];
        $rulesByField = [];

        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fieldKey = $entry['field'] ?? null;

            if (! is_string($fieldKey) || $fieldKey === '') {
                throw new FormException('FORM_INVALID', 422, 'Form validation entry is missing its field.');
            }

            $tokens = FieldRuleParser::normalizeList($entry['rule'] ?? $entry['rules'] ?? null);

            if ($tokens === []) {
                throw new FormException('FORM_INVALID', 422, "Form validation for field [{$fieldKey}] is missing its rule.");
            }

            $normalized = ['field' => $fieldKey, 'rule' => implode('|', $tokens)];
            $expr = $entry['expr'] ?? null;

            if (is_string($expr) && trim($expr) !== '') {
                $normalized['expr'] = $expr;
            }

            $validations[] = $normalized;
            $order[] = $fieldKey;

            foreach ($tokens as $token) {
                $rulesByField[$fieldKey][] = $token;
            }
        }

        return [$validations, $rulesByField];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function actions(string $formCode, mixed $raw, ?SysUser $user): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $actions = [];
        $seen = [];

        foreach ($raw as $action) {
            if (! is_array($action)) {
                continue;
            }

            $descriptor = ActionRegistry::describe($formCode, $action);
            $code = (string) $descriptor['code'];

            if (isset($seen[$code])) {
                throw new FormException('FORM_INVALID', 422, "Duplicate form action [{$code}].");
            }

            $seen[$code] = true;
            $permission = (string) $descriptor['permission'];

            if ($user !== null && ! $this->permissions->can($user, $permission, $formCode, null, ['kind' => 'form'])) {
                continue;
            }

            if (isset($descriptor['label']) && is_string($descriptor['label'])) {
                $descriptor['label'] = PackI18n::t($descriptor['label']);
            }

            $actions[] = $descriptor;
        }

        return $actions;
    }

    /**
     * @return list<string>
     */
    private function userRoleCodes(SysUser $user): array
    {
        $codes = [];

        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            if ($role->role_code !== '') {
                $codes[] = $role->role_code;
            }
        }

        return array_values(array_unique($codes));
    }
}
