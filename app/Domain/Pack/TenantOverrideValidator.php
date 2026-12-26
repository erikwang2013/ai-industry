<?php

namespace App\Domain\Pack;

use App\Domain\Pack\Concerns\TenantOverrideAssertions;

/**
 * Validates tenant override payloads against an installed or target manifest.
 *
 * Only non-destructive override types (field/enum/form/automation/agent/dashboard)
 * and whitelisted payload keys are accepted; core state machine, approval
 * gates, write tools, SQL and structural table changes are rejected.
 */
final class TenantOverrideValidator
{
    use TenantOverrideAssertions;

    public const ALLOWED_TYPES = ['field', 'enum', 'form', 'automation', 'agent', 'dashboard'];

    private const FORBIDDEN_KEYS = [
        'states', 'transitions', 'state_machine', 'initial', 'human_gate', 'guards', 'guard',
        'write_tools', 'write_fields', 'sql', 'raw_sql', 'drop', 'truncate', 'delete', 'remove',
        'execute', 'shell', 'command', 'raw',
    ];

    private const NEW_FIELD_TYPES = ['string', 'text', 'integer', 'bigint', 'decimal', 'boolean', 'date', 'datetime', 'enum', 'json'];

    private const NEW_FIELD_KEYS = ['type', 'label', 'help', 'placeholder', 'visible', 'required', 'length', 'precision', 'scale', 'values', 'dictionary', 'options', 'default'];

    private const FIELD_KEYS = ['label', 'help', 'placeholder', 'visible'];

    private const FORM_KEYS = ['name', 'title', 'labels', 'defaults', 'hidden_fields', 'layout', 'field_order'];

    private readonly TenantOverrideDashboardValidator $dashboards;

    public function __construct(?TenantOverrideDashboardValidator $dashboards = null)
    {
        $this->dashboards = $dashboards ?? new TenantOverrideDashboardValidator;
    }

    /**
     * @param  array<mixed>  $payload
     * @return list<string>
     */
    public function validate(string $type, string $targetRef, array $payload, PackManifest $manifest): array
    {
        $issues = [];

        if (! in_array($type, self::ALLOWED_TYPES, true)) {
            return ["Override type [{$type}] is not allowed."];
        }
        if ($targetRef === '' || strlen($targetRef) > 128) {
            return ['Override target_ref must be 1..128 characters.'];
        }
        if ($payload === [] || array_is_list($payload)) {
            return ['Override payload must be a non-empty object.'];
        }

        $this->scanForbidden($payload, $issues);

        match ($type) {
            'field' => $this->validateField($targetRef, $payload, $manifest, $issues),
            'enum' => $this->validateEnum($targetRef, $payload, $manifest, $issues),
            'form' => $this->validateForm($targetRef, $payload, $manifest, $issues),
            'automation' => $this->validateAutomation($targetRef, $payload, $manifest, $issues),
            'agent' => $this->validateAgent($targetRef, $payload, $manifest, $issues),
            default => $this->dashboards->validate($targetRef, $payload, $manifest, $issues),
        };

        return array_values(array_unique($issues));
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function validateField(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        if (preg_match('/^([a-z][a-z0-9_]{1,62})\.([a-z][a-z0-9_]{1,62})$/', $targetRef, $matches) !== 1) {
            $issues[] = "Field override target_ref [{$targetRef}] must be entity.field.";

            return;
        }
        [$entityKey, $fieldKey] = [$matches[1], $matches[2]];
        $entities = $this->entities($manifest);

        if (! isset($entities[$entityKey])) {
            $issues[] = "Field override entity [{$entityKey}] does not exist in the pack manifest.";

            return;
        }
        if (in_array($fieldKey, ['id', 'tenant_id', 'record_status', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by'], true)) {
            $issues[] = "System field [{$fieldKey}] cannot be overridden.";

            return;
        }

        $fields = $entities[$entityKey];
        $existing = $fields[$fieldKey] ?? null;

        if (is_array($existing)) {
            $this->assertKeys($payload, self::FIELD_KEYS, 'field', $issues);
            $this->assertLabel($payload, 'label', $issues);
            $this->assertOptionalString($payload, 'help', 255, $issues);
            $this->assertOptionalString($payload, 'placeholder', 128, $issues);
            if (array_key_exists('visible', $payload) && ! is_bool($payload['visible'])) {
                $issues[] = 'Field override [visible] must be a boolean.';
            }

            return;
        }

        $this->assertKeys($payload, self::NEW_FIELD_KEYS, 'field', $issues);
        $type = $payload['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::NEW_FIELD_TYPES, true)) {
            $issues[] = 'New field override requires a supported non-relational [type].';
        }
        if (($payload['required'] ?? false) === true) {
            $issues[] = 'Adding required fields through overrides is forbidden.';
        }
        if (array_key_exists('unique', $payload) && $payload['unique'] !== false) {
            $issues[] = 'Adding unique constraints through overrides is forbidden.';
        }
        if (array_key_exists('ref', $payload)) {
            $issues[] = 'Adding references through overrides is forbidden.';
        }
        $this->assertLabel($payload, 'label', $issues);
        if (($payload['dictionary'] ?? null) !== null) {
            $dictCodes = $this->dictionaryCodes($manifest);
            if (! is_string($payload['dictionary']) || ! isset($dictCodes[$payload['dictionary']])) {
                $issues[] = 'New field override dictionary does not exist in the pack manifest.';
            }
        }
        if (($payload['values'] ?? null) !== null) {
            $values = $payload['values'];
            if (! is_array($values) || $values === [] || ! array_is_list($values) || count($values) > 50) {
                $issues[] = 'New field override [values] must be a non-empty list of at most 50 strings.';
            } else {
                foreach ($values as $value) {
                    if (! is_string($value) || trim($value) === '' || strlen($value) > 64) {
                        $issues[] = 'New field override [values] entries must be short strings.';
                        break;
                    }
                }
            }
        }
        if ($type === 'enum' && ! array_key_exists('values', $payload) && ! array_key_exists('dictionary', $payload)) {
            $issues[] = 'Enum field override requires [values] or [dictionary].';
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function validateEnum(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        $dicts = $this->dictionaryCodes($manifest);
        if (! isset($dicts[$targetRef])) {
            $issues[] = "Dictionary [{$targetRef}] does not exist in the pack manifest.";

            return;
        }
        $this->assertKeys($payload, ['add_items', 'labels'], 'enum', $issues);
        $existingItems = $dicts[$targetRef];
        $touched = false;

        if (array_key_exists('add_items', $payload)) {
            $touched = true;
            $items = $payload['add_items'];
            if (! is_array($items) || $items === [] || ! array_is_list($items) || count($items) > 50) {
                $issues[] = 'Enum override [add_items] must be a non-empty list of at most 50 items.';
            } else {
                $seen = [];
                foreach ($items as $item) {
                    if (! is_array($item) || array_is_list($item)) {
                        $issues[] = 'Enum override add_items entries must be objects.';

                        continue;
                    }
                    $this->assertKeys($item, ['code', 'label', 'sort'], 'enum item', $issues);
                    $code = $item['code'] ?? null;
                    if (! is_string($code) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $code) !== 1) {
                        $issues[] = 'Enum override item [code] is invalid.';

                        continue;
                    }
                    if (! is_string($item['label'] ?? null) || trim((string) $item['label']) === '' || mb_strlen((string) $item['label']) > 128) {
                        $issues[] = "Enum override item [{$code}] requires a 1..128 character label.";
                    }
                    if (array_key_exists('sort', $item) && (! is_int($item['sort']) || $item['sort'] < 0 || $item['sort'] > 10000)) {
                        $issues[] = "Enum override item [{$code}] sort must be an integer 0..10000.";
                    }
                    if (isset($seen[$code]) || isset($existingItems[$code])) {
                        $issues[] = "Enum item [{$code}] already exists or is duplicated.";
                    }
                    $seen[$code] = true;
                }
            }
        }

        if (array_key_exists('labels', $payload)) {
            $touched = true;
            $labels = $payload['labels'];
            if (! is_array($labels) || $labels === [] || count($labels) > 100) {
                $issues[] = 'Enum override [labels] must be a non-empty map.';
            } else {
                foreach ($labels as $code => $label) {
                    if (! is_string($code) || ! isset($existingItems[$code])) {
                        $issues[] = 'Enum override labels may only rename existing dictionary items.';

                        continue;
                    }
                    if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 128) {
                        $issues[] = "Enum override label for [{$code}] must be 1..128 characters.";
                    }
                }
            }
        }

        if (! $touched) {
            $issues[] = 'Enum override must define [add_items] or [labels].';
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function validateForm(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        $parts = explode('.', $targetRef, 2);
        $code = $parts[0];
        $aspect = $parts[1] ?? null;
        $forms = $this->codeMap($manifest->forms());

        if (! isset($forms[$code])) {
            $issues[] = "Form [{$code}] does not exist in the pack manifest.";

            return;
        }
        if ($aspect !== null && ! in_array($aspect, ['name', 'title', 'labels', 'defaults', 'hidden_fields', 'layout', 'field_order'], true)) {
            $issues[] = "Form override target aspect [{$aspect}] is not allowed.";
        }

        $this->assertKeys($payload, self::FORM_KEYS, 'form', $issues);
        $entity = is_string($forms[$code]['entity'] ?? null) ? $forms[$code]['entity'] : '';
        $fields = $this->entities($manifest)[$entity] ?? [];

        $this->assertLabel($payload, 'name', $issues);
        $this->assertLabel($payload, 'title', $issues);
        if (array_key_exists('layout', $payload) && ! is_array($payload['layout'])) {
            $issues[] = 'Form override [layout] must be an array.';
        }
        if (array_key_exists('labels', $payload)) {
            $this->validateFieldMap($payload['labels'], $fields, 'labels', $issues, true);
        }
        if (array_key_exists('defaults', $payload)) {
            $this->validateFieldMap($payload['defaults'], $fields, 'defaults', $issues, false);
        }
        if (array_key_exists('hidden_fields', $payload)) {
            $hidden = $payload['hidden_fields'];
            if (! is_array($hidden) || ! array_is_list($hidden) || count($hidden) > 64) {
                $issues[] = 'Form override [hidden_fields] must be a list of at most 64 field keys.';
            } else {
                foreach ($hidden as $fieldKey) {
                    if (! is_string($fieldKey) || ! isset($fields[$fieldKey])) {
                        $issues[] = 'Form override [hidden_fields] references an unknown field.';
                    } elseif (($fields[$fieldKey]['required'] ?? false) === true) {
                        $issues[] = "Required core field [{$fieldKey}] cannot be hidden by an override.";
                    }
                }
            }
        }
        if (array_key_exists('field_order', $payload)) {
            $order = $payload['field_order'];
            if (! is_array($order) || ! array_is_list($order) || count($order) > 200) {
                $issues[] = 'Form override [field_order] must be a list of field keys.';
            } else {
                foreach ($order as $fieldKey) {
                    if (! is_string($fieldKey) || ! isset($fields[$fieldKey])) {
                        $issues[] = 'Form override [field_order] references an unknown field.';
                    }
                }
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function validateAutomation(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        if (! isset($this->codeMap($manifest->automations())[$targetRef])) {
            $issues[] = "Automation [{$targetRef}] does not exist in the pack manifest.";

            return;
        }
        $this->assertKeys($payload, ['name', 'description'], 'automation', $issues);
        $this->assertLabel($payload, 'name', $issues);
        $this->assertOptionalString($payload, 'description', 500, $issues);
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function validateAgent(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        if (! isset($this->codeMap($manifest->agents())[$targetRef])) {
            $issues[] = "Agent [{$targetRef}] does not exist in the pack manifest.";

            return;
        }
        $this->assertKeys($payload, ['name', 'description', 'prompt'], 'agent', $issues);
        $this->assertLabel($payload, 'name', $issues);
        $this->assertOptionalString($payload, 'description', 500, $issues);
        if (array_key_exists('prompt', $payload)) {
            $prompt = $payload['prompt'];
            if (! is_string($prompt) || trim($prompt) === '' || mb_strlen($prompt) > 2000
                || str_contains($prompt, '..') || str_starts_with($prompt, '/') || str_contains($prompt, "\0")) {
                $issues[] = 'Agent override [prompt] must be safe text of at most 2000 characters.';
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $issues
     */
    private function validateFieldMap(mixed $value, array $fields, string $label, array &$issues, bool $stringOnly): void
    {
        if (! is_array($value) || $value === [] || array_is_list($value) || count($value) > 200) {
            $issues[] = "Form override [{$label}] must be a non-empty map.";

            return;
        }
        foreach ($value as $fieldKey => $item) {
            if (! is_string($fieldKey) || ! isset($fields[$fieldKey])) {
                $issues[] = "Form override [{$label}] references an unknown field.";

                continue;
            }
            if ($stringOnly) {
                if (! is_string($item) || trim($item) === '' || mb_strlen($item) > 128) {
                    $issues[] = "Form override [{$label}] values must be 1..128 character strings.";
                }
            } elseif (! is_scalar($item) && $item !== null) {
                $issues[] = "Form override [{$label}] defaults must be scalar values.";
            }
        }
    }

    /**
     * @param  list<string>  $issues
     */
    private function scanForbidden(mixed $value, array &$issues): void
    {
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), self::FORBIDDEN_KEYS, true)) {
                $issues[] = "Forbidden override key [{$key}].";
            }
            if (is_array($item)) {
                $this->scanForbidden($item, $issues);
            }
        }
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function dictionaryCodes(PackManifest $manifest): array
    {
        $dicts = [];

        foreach ($manifest->dictionaries() as $dictionary) {
            $code = $dictionary['code'] ?? null;
            if (! is_string($code) || $code === '') {
                continue;
            }
            $items = [];
            $rawItems = $dictionary['items'] ?? [];
            if (is_array($rawItems)) {
                foreach ($rawItems as $item) {
                    if (is_array($item) && is_string($item['code'] ?? null)) {
                        $items[$item['code']] = $item;
                    }
                }
            }
            $dicts[$code] = $items;
        }

        return $dicts;
    }
}
