<?php

namespace App\Filament\Support;

use App\Domain\Form\ConditionEvaluator;
use App\Models\SysUser;
use Throwable;

/**
 * Pure presentation helpers for the dynamic entity form: turns a FormSchema
 * into component state (fields, sections, actions), initializes form data and
 * evaluates conditional visibility / input collection.
 */
final class EntityFormSchema
{
    public function __construct(private readonly ConditionEvaluator $conditions) {}

    /**
     * @param  array<string, mixed>  $schema
     * @return array{
     *     schemaFields: array<string, array<string, mixed>>,
     *     sections: list<array{key: string, title: string, fields: list<string>}>,
     *     actions: list<array{code: string, label: string, type: string}>
     * }
     */
    public function build(array $schema, int $tenantId): array
    {
        $schemaFields = [];
        $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];

        foreach ($fields as $key => $field) {
            if (! is_array($field) || ($field['system'] ?? false) === true || ($field['type'] ?? null) === 'computed') {
                continue;
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';
            $options = [];

            if (is_array($field['options'] ?? null)) {
                foreach ($field['options'] as $option) {
                    if (is_array($option) && isset($option['code'])) {
                        $options[] = ['code' => (string) $option['code'], 'label' => (string) ($option['label'] ?? $option['code'])];
                    }
                }
            } elseif (is_array($field['values'] ?? null)) {
                foreach ($field['values'] as $value) {
                    if (is_scalar($value)) {
                        $options[] = ['code' => (string) $value, 'label' => (string) $value];
                    }
                }
            }

            if ($type === 'reference' && ($field['ref'] ?? null) === 'sys_user') {
                $options = [];
                $users = SysUser::query()->where('tenant_id', $tenantId)->where('status', 'active')->orderBy('id')->limit(200)->get();

                foreach ($users as $candidate) {
                    $options[] = ['code' => (string) $candidate->id, 'label' => trim($candidate->name.' ('.$candidate->username.')')];
                }
            }

            $codingRule = is_string($field['coding_rule'] ?? null) ? $field['coding_rule'] : null;
            // shortcut: the automatic coding_rule generator is not merged yet, so manual input is allowed until the service is ready
            $readonly = (bool) ($field['readonly'] ?? false) && $codingRule === null;

            $schemaFields[(string) $key] = [
                'key' => (string) $key,
                'label' => is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : (string) $key,
                'type' => $type,
                'component' => is_string($field['component'] ?? null) ? $field['component'] : 'text',
                'required' => (bool) ($field['required'] ?? false),
                'readonly' => $readonly,
                'help' => is_string($field['help'] ?? null) ? $field['help'] : null,
                'ref' => is_string($field['ref'] ?? null) ? $field['ref'] : null,
                'coding_rule' => $codingRule,
                'options' => $options,
                'visible_when' => is_array($field['visible_when'] ?? null) ? $field['visible_when'] : null,
            ];
        }

        $sections = [];
        $rawSections = is_array($schema['sections'] ?? null) ? $schema['sections'] : [];

        foreach ($rawSections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $sectionFields = array_values(array_filter(
                is_array($section['fields'] ?? null) ? $section['fields'] : [],
                fn (mixed $key): bool => is_string($key) && isset($schemaFields[$key]),
            ));

            if ($sectionFields !== []) {
                $sections[] = [
                    'key' => is_string($section['key'] ?? null) ? $section['key'] : 'section',
                    'title' => is_string($section['title'] ?? null) && $section['title'] !== '' ? $section['title'] : __('Basic Information'),
                    'fields' => $sectionFields,
                ];
            }
        }

        if ($sections === []) {
            $sections[] = ['key' => 'main', 'title' => __('Basic Information'), 'fields' => array_keys($schemaFields)];
        }

        $actions = [];

        foreach (is_array($schema['actions'] ?? null) ? $schema['actions'] : [] as $action) {
            if (! is_array($action) || ! is_string($action['code'] ?? null)) {
                continue;
            }

            $actions[] = [
                'code' => $action['code'],
                'label' => is_string($action['label'] ?? null) && $action['label'] !== '' ? $action['label'] : self::actionLabel($action['code']),
                'type' => is_string($action['type'] ?? null) ? $action['type'] : 'submit',
            ];
        }

        return ['schemaFields' => $schemaFields, 'sections' => $sections, 'actions' => $actions];
    }

    public static function actionLabel(string $code): string
    {
        return match ($code) {
            'submit' => __('Submit'),
            'save' => __('Save'),
            'save_draft' => __('Save Draft'),
            default => $code,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $schemaFields
     * @param  array<string, mixed>  $existingRecord
     * @return array<string, mixed>
     */
    public function initialData(array $schemaFields, array $existingRecord): array
    {
        $data = [];

        foreach ($schemaFields as $key => $field) {
            if ($field['readonly'] || $field['type'] === 'attachment') {
                continue;
            }

            $value = array_key_exists($key, $existingRecord) ? $existingRecord[$key] : null;

            if ($field['type'] === 'json' && is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            if ($field['type'] === 'datetime' && is_string($value) && $value !== '') {
                $timestamp = strtotime($value);
                $value = $timestamp !== false ? date('Y-m-d\TH:i:s', $timestamp) : $value;
            }

            if ($value === null && $field['type'] === 'boolean') {
                $value = false;
            }

            $data[$key] = $value;
        }

        return $data;
    }

    /**
     * @param  array<string, array<string, mixed>>  $schemaFields
     * @param  array<string, mixed>  $existingRecord
     * @param  array<string, mixed>  $data
     * @return array<string, bool>
     */
    public function visibleFields(array $schemaFields, array $existingRecord, array $data): array
    {
        $context = array_merge($existingRecord, $data);
        $visible = [];

        foreach ($schemaFields as $key => $field) {
            $condition = $field['visible_when'];

            if ($condition === null) {
                $visible[$key] = true;

                continue;
            }

            try {
                $visible[$key] = $this->conditions->evaluate($condition, $context);
            } catch (Throwable) {
                $visible[$key] = true;
            }
        }

        return $visible;
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  array<string, array<string, mixed>>  $schemaFields
     * @return array{fieldErrors: array<string, list<string>>, firstError: string|null}
     */
    public function mapErrors(array $errors, array $schemaFields): array
    {
        $known = array_fill_keys(array_keys($schemaFields), true);
        $mapped = [];

        foreach ($errors as $field => $messages) {
            $list = $messages;

            if ($field === '__form' || isset($known[$field])) {
                $mapped[$field] = array_merge($mapped[$field] ?? [], $list);
            } else {
                $mapped['__form'][] = $field.': '.implode(' ', $list);
            }
        }

        $first = $mapped['__form'][0] ?? null;

        if ($first === null) {
            foreach ($mapped as $messages) {
                if (isset($messages[0])) {
                    $first = $messages[0];

                    break;
                }
            }
        }

        return ['fieldErrors' => $mapped, 'firstError' => $first];
    }

    /**
     * @param  array<string, array<string, mixed>>  $schemaFields
     * @param  array<string, mixed>  $data
     * @return array{input: array<string, mixed>, errors: array<string, list<string>>}
     */
    public function collectInput(array $schemaFields, array $data): array
    {
        $input = [];
        $errors = [];

        foreach ($schemaFields as $key => $field) {
            if ($field['readonly'] || $field['type'] === 'attachment') {
                continue;
            }

            if (! array_key_exists($key, $data)) {
                continue;
            }

            $raw = $data[$key];

            if ($field['type'] === 'json' && is_string($raw)) {
                $trimmed = trim($raw);

                if ($trimmed === '') {
                    $input[$key] = null;

                    continue;
                }

                $decoded = json_decode($trimmed, true);

                if (json_last_error() !== JSON_ERROR_NONE) {
                    $errors[$key][] = __('Invalid JSON format.');

                    continue;
                }

                $input[$key] = $decoded;

                continue;
            }

            $input[$key] = $raw;
        }

        return ['input' => $input, 'errors' => $errors];
    }
}
