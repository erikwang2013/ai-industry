<?php

namespace App\Domain\Form;

use App\Domain\Tenancy\EntityDefinition;

/**
 * Validates form input against a FormSchema in design 03 §1.1 order:
 * field whitelist -> conditional visibility -> required/type -> manifest rules,
 * dictionary linkage, unique lookup and cross-field/entity validation rules.
 */
class FormValidator
{
    public function __construct(
        private readonly ConditionEvaluator $conditions,
        private readonly ExpressionEvaluator $expressions,
        private readonly FieldTypeValidator $types,
        private readonly FormRuleValidator $rules,
    ) {}

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $existingRecord
     */
    public function validate(int $tenantId, array $schema, array $input, ?array $existingRecord = null): FormValidationResult
    {
        $formCode = is_string($schema['code'] ?? null) ? $schema['code'] : '';
        $fields = $this->fieldMap($schema);
        $errors = [];
        $hidden = [];
        $clean = [];
        $context = $this->context($existingRecord, $input);

        foreach ($input as $key => $value) {
            $name = (string) $key;

            if (! array_key_exists($name, $fields)) {
                $errors[$name][] = "Field [{$name}] is not part of form [{$formCode}].";
            }
        }

        $exprMap = $this->expressionMap($schema);

        foreach ($fields as $fieldKey => $field) {
            $condition = $field['visible_when'] ?? null;

            if ($condition !== null && ! $this->conditions->evaluate($condition, $context)) {
                $hidden[] = $fieldKey;

                continue;
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';
            $present = array_key_exists($fieldKey, $input);

            if ($present && (in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true) || $type === 'computed')) {
                $errors[$fieldKey][] = "Field [{$fieldKey}] is read-only.";

                continue;
            }

            $raw = $present ? $input[$fieldKey] : null;

            if ($present) {
                $clean[$fieldKey] = $raw;
            }

            $required = (bool) ($field['required'] ?? false);
            $existingHasValue = is_array($existingRecord)
                && array_key_exists($fieldKey, $existingRecord)
                && ! $this->isBlank($existingRecord[$fieldKey]);

            if ($required && ! ($present && ! $this->isBlank($raw)) && ! $existingHasValue) {
                $errors[$fieldKey][] = "Field [{$fieldKey}] is required.";

                continue;
            }

            if (! $present || $raw === null || $raw === '') {
                continue;
            }

            if ($raw === []) {
                if (! in_array($type, ['json', 'attachment'], true)) {
                    $errors[$fieldKey][] = $this->types->validate($fieldKey, $field, $raw) ?? "Field [{$fieldKey}] has an invalid value.";
                }

                continue;
            }

            $typeError = $this->types->validate($fieldKey, $field, $raw);

            if ($typeError !== null) {
                $errors[$fieldKey][] = $typeError;

                continue;
            }

            if (($field['dictionary'] ?? null) !== null || ($field['values'] ?? null) !== null) {
                $enumError = $this->rules->validateEnum($tenantId, $fieldKey, $field, $raw, $existingRecord);

                if ($enumError !== null) {
                    $errors[$fieldKey][] = $enumError;
                }
            }

            $parsed = $this->parseRules($field);
            $wantsUnique = ($field['unique'] ?? false) === true || $this->hasRule($parsed, 'unique');

            if ($wantsUnique) {
                $uniqueError = $this->rules->validateUnique($tenantId, $schema, $fieldKey, $raw, $existingRecord);

                if ($uniqueError !== null) {
                    $errors[$fieldKey][] = $uniqueError;
                }
            }

            foreach ($parsed as $rule) {
                $name = $rule['name'];

                if ($name === 'dictionary_enabled') {
                    if (! is_string($field['dictionary'] ?? null) || $field['dictionary'] === '') {
                        throw new FormException('FORM_RULE_INVALID', 422, "Rule [dictionary_enabled] requires a dictionary-backed field [{$fieldKey}].");
                    }

                    continue;
                }

                if (in_array($name, ['required', 'unique'], true) || isset($exprMap[$fieldKey][$name])) {
                    continue;
                }

                $this->rules->applyRule($fieldKey, $field, $raw, $rule, $context, $errors, $schema);
            }
        }

        $evalContext = $this->context($existingRecord, $clean);
        $this->validateExpressions($schema, $fields, $hidden, $evalContext, $errors);

        return new FormValidationResult($clean, $errors, $hidden);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<string>  $hidden
     * @param  array<string, mixed>  $context
     * @param  array<string, list<string>>  $errors
     */
    private function validateExpressions(array $schema, array $fields, array $hidden, array $context, array &$errors): void
    {
        $validations = is_array($schema['validations'] ?? null) ? $schema['validations'] : [];

        foreach ($validations as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fieldKey = $entry['field'] ?? null;
            $expr = $entry['expr'] ?? null;

            if (! is_string($fieldKey) || ! is_string($expr) || ! isset($fields[$fieldKey]) || in_array($fieldKey, $hidden, true)) {
                continue;
            }

            if (! $this->expressions->evaluate($expr, $context)) {
                $rule = is_string($entry['rule'] ?? null) ? $entry['rule'] : 'validation';
                $errors[$fieldKey][] = $this->ruleMessage($fieldKey, $rule);
            }
        }

        $entityValidations = is_array($schema['entity_validations'] ?? null) ? $schema['entity_validations'] : [];

        foreach ($entityValidations as $entry) {
            if (! is_array($entry) || ! is_string($entry['rule'] ?? null)) {
                continue;
            }

            $rule = $entry['rule'];
            $expr = is_string($entry['expr'] ?? null) ? $entry['expr'] : null;

            if ($expr === null) {
                if ($rule === 'plan_finish_gte_plan_start') {
                    $message = $this->rules->planFinishError($context);

                    if ($message !== null) {
                        $target = isset($fields['plan_finish']) ? 'plan_finish' : '__form';
                        $errors[$target][] = $message;
                    }

                    continue;
                }

                throw new FormException('FORM_RULE_UNSUPPORTED', 422, "Unsupported entity validation [{$rule}].");
            }

            if (! $this->expressions->evaluate($expr, $context)) {
                $target = $this->expressionTarget($expr, $fields) ?? '__form';
                $errors[$target][] = $this->ruleMessage($target, $rule);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, array<string, string>>
     */
    private function expressionMap(array $schema): array
    {
        $map = [];
        $validations = is_array($schema['validations'] ?? null) ? $schema['validations'] : [];

        foreach ($validations as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fieldKey = $entry['field'] ?? null;
            $rule = $entry['rule'] ?? null;
            $expr = $entry['expr'] ?? null;

            if (! is_string($fieldKey) || ! is_string($rule) || ! is_string($expr)) {
                continue;
            }

            foreach (FieldRuleParser::split($rule) as $token) {
                $map[$fieldKey][FieldRuleParser::parseToken($token)['name']] = $expr;
            }
        }

        return $map;
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function expressionTarget(string $expr, array $fields): ?string
    {
        foreach ($this->expressions->identifiers($expr) as $identifier) {
            if (isset($fields[$identifier])) {
                return $identifier;
            }
        }

        return null;
    }

    private function ruleMessage(string $fieldKey, string $rule): string
    {
        if (str_contains($rule, 'plan_finish_gte_plan_start')) {
            return 'Field [plan_finish] must be greater than or equal to [plan_start].';
        }

        $name = FieldRuleParser::split($rule)[0] ?? $rule;
        $name = FieldRuleParser::parseToken($name)['name'];

        return "Field [{$fieldKey}] failed validation [{$name}].";
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, array<string, mixed>>
     */
    private function fieldMap(array $schema): array
    {
        $fields = [];

        if (is_array($schema['fields'] ?? null)) {
            foreach ($schema['fields'] as $key => $field) {
                if (is_string($key) && is_array($field)) {
                    $fields[$key] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<array{name: string, params: list<string>, raw: string}>
     */
    private function parseRules(array $field): array
    {
        $parsed = [];
        $rules = is_array($field['rules'] ?? null) ? $field['rules'] : [];

        foreach ($rules as $token) {
            if (is_string($token) && $token !== '') {
                $parsed[] = FieldRuleParser::parseToken($token);
            }
        }

        return $parsed;
    }

    /**
     * @param  list<array{name: string, params: list<string>, raw: string}>  $parsed
     */
    private function hasRule(array $parsed, string $name): bool
    {
        foreach ($parsed as $rule) {
            if ($rule['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $existingRecord
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function context(?array $existingRecord, array $values): array
    {
        $context = [];

        foreach (array_merge($existingRecord ?? [], $values) as $key => $value) {
            $context[(string) $key] = $value;
        }

        return $context;
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
