<?php

namespace App\Domain\Meta;

use App\Domain\Config\DictionaryService;
use App\Domain\Form\FieldRuleParser;
use App\Domain\Form\FormException;
use App\Domain\Pack\PackI18n;
use App\Domain\Tenancy\EntityDefinition;

/**
 * Builds one runtime form field by merging entity field metadata, form field
 * overrides (design 03 component/rules/dict/help/scope) and manifest rules.
 */
class FormFieldSchema
{
    /**
     * Fallback metadata for system columns when a form references them.
     */
    public const SYSTEM_FIELDS = [
        'id' => ['type' => 'bigint'],
        'tenant_id' => ['type' => 'bigint'],
        'record_status' => ['type' => 'string', 'length' => 16],
        'version' => ['type' => 'integer'],
        'created_at' => ['type' => 'datetime'],
        'created_by' => ['type' => 'reference', 'ref' => 'sys_user'],
        'updated_at' => ['type' => 'datetime'],
        'updated_by' => ['type' => 'reference', 'ref' => 'sys_user'],
    ];

    public function __construct(private readonly DictionaryService $dictionaries) {}

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $override
     * @param  list<string>  $validationRules
     * @param  array<string, list<array{code: string, label: string}>>  $dictionaryCache
     * @return array<string, mixed>
     */
    public function build(
        int $tenantId,
        string $fieldKey,
        array $definition,
        array $override,
        array $validationRules,
        mixed $formVisibleWhen,
        mixed $knownTypes,
        array &$dictionaryCache,
    ): array {
        $type = $definition['type'] ?? 'string';

        if (! is_string($type) || ! is_array($knownTypes) || ! in_array($type, $knownTypes, true)) {
            throw new FormException('FORM_FIELD_TYPE_UNSUPPORTED', 422, "Field [{$fieldKey}] has an unsupported type.");
        }

        $rules = array_values(array_unique([
            ...FieldRuleParser::normalizeList($override['rules'] ?? null),
            ...$validationRules,
        ]));

        $dictionary = $override['dict'] ?? $override['dictionary'] ?? $definition['dictionary'] ?? null;
        $dictionary = is_string($dictionary) && $dictionary !== '' ? $dictionary : null;

        $values = $override['values'] ?? $definition['values'] ?? null;
        $values = is_array($values) ? self::stringList($values) : null;

        $required = array_key_exists('required', $override)
            ? (bool) $override['required']
            : (bool) ($definition['required'] ?? false);

        foreach (['required', 'has_attachment', 'attachment_required'] as $requiredRule) {
            if (FieldRuleParser::hasRule($rules, $requiredRule)) {
                $required = true;
            }
        }

        $isSystem = in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true);

        if (array_key_exists('readonly', $override)) {
            $readonly = (bool) $override['readonly'];
        } elseif (array_key_exists('readonly', $definition)) {
            $readonly = (bool) $definition['readonly'];
        } else {
            $readonly = $type === 'computed' || is_string($definition['coding_rule'] ?? null) || $isSystem;
        }

        $field = $override;
        $field['key'] = $fieldKey;
        $field['label'] = PackI18n::t(is_string($override['label'] ?? null) && $override['label'] !== ''
            ? $override['label']
            : (is_string($definition['label'] ?? null) ? $definition['label'] : $fieldKey));
        foreach (['help', 'placeholder', 'title', 'description'] as $textKey) {
            if (isset($field[$textKey]) && is_string($field[$textKey])) {
                $field[$textKey] = PackI18n::t($field[$textKey]);
            }
        }
        $field['type'] = $type;
        $field['component'] = $this->componentFor($definition, $type, $dictionary, $override);
        $field['required'] = $required;
        $field['readonly'] = $readonly;
        $field['rules'] = $rules;
        $field['dictionary'] = $dictionary;
        $field['visible_when'] = $this->fieldCondition($formVisibleWhen, $override, $fieldKey);
        $field['roles'] = self::stringList($override['roles'] ?? []);

        foreach (['length', 'precision', 'scale'] as $limit) {
            if (is_int($definition[$limit] ?? null)) {
                $field[$limit] = $definition[$limit];
            }
        }

        if (($definition['unique'] ?? false) === true) {
            $field['unique'] = true;
        }

        if (is_string($definition['ref'] ?? null)) {
            $field['ref'] = $definition['ref'];
        }

        if (is_string($definition['coding_rule'] ?? null)) {
            $field['coding_rule'] = $definition['coding_rule'];
        }

        if ($values !== null) {
            $field['values'] = $values;
        }

        if ($isSystem) {
            $field['system'] = true;
        }

        if ($type === 'enum' && $dictionary !== null) {
            if (! isset($dictionaryCache[$dictionary])) {
                $options = [];

                foreach ($this->dictionaries->listItems($tenantId, $dictionary) as $item) {
                    $options[] = ['code' => (string) $item->item_code, 'label' => (string) PackI18n::t($item->item_label)];
                }

                $dictionaryCache[$dictionary] = $options;
            }

            $field['options'] = $dictionaryCache[$dictionary];
        }

        return $field;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $override
     */
    private function componentFor(array $definition, string $type, ?string $dictionary, array $override): string
    {
        $explicit = $override['component'] ?? null;

        if (is_string($explicit) && trim($explicit) !== '') {
            return $explicit;
        }

        return match ($type) {
            'string' => $dictionary !== null ? 'dictionary_select' : 'text',
            'text' => 'textarea',
            'integer', 'bigint', 'decimal' => 'number',
            'boolean' => 'switch',
            'date' => 'date_picker',
            'datetime' => 'datetime_picker',
            'enum' => $dictionary !== null ? 'dictionary_select' : 'select',
            'reference' => ($definition['ref'] ?? null) === 'sys_user' ? 'user_select' : 'remote_select',
            'attachment' => 'upload',
            'json' => 'json_editor',
            'computed' => 'computed',
            default => 'text',
        };
    }

    /**
     * @param  array<string, mixed>  $override
     */
    private function fieldCondition(mixed $formVisibleWhen, array $override, string $fieldKey): mixed
    {
        $conditions = [];

        if (is_array($formVisibleWhen) && ! array_is_list($formVisibleWhen) && ! array_key_exists('field', $formVisibleWhen)) {
            foreach ($formVisibleWhen as $target => $condition) {
                if (! is_string($target)) {
                    continue;
                }

                $target = ltrim($target, '$');

                if ($target === $fieldKey || str_ends_with($target, '.'.$fieldKey)) {
                    $conditions[] = $condition;
                }
            }
        }

        if (array_key_exists('visible_when', $override) && $override['visible_when'] !== null && $override['visible_when'] !== []) {
            $conditions[] = $override['visible_when'];
        }

        if ($conditions === []) {
            return null;
        }

        return count($conditions) === 1 ? $conditions[0] : ['all' => $conditions];
    }

    /**
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            if (is_string($item) && $item !== '' && ! in_array($item, $result, true)) {
                $result[] = $item;
            }
        }

        return $result;
    }
}
