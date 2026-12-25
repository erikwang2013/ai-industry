<?php

namespace App\Domain\Record;

use App\Domain\Form\ExpressionEvaluator;
use App\Domain\Form\FieldTypeValidator;
use App\Domain\Form\FormException;
use App\Domain\Form\FormRuleValidator;
use App\Domain\Tenancy\SchemaManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Validates create/update/action payloads against a manifest entity schema:
 * whitelist, system/computed read-only guard, required fields, types,
 * dictionaries (B19 enabled + historical values), unique fields and
 * unique_keys, and manifest validation expressions. Returns normalized
 * PHP-domain values for the clean fields.
 */
final class RecordValidator
{
    public function __construct(
        private readonly FieldTypeValidator $types,
        private readonly FormRuleValidator $rules,
        private readonly ExpressionEvaluator $expressions,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     *
     * @throws RecordValidationException
     */
    public function validate(EntitySchema $schema, array $data, ?array $existing, bool $creating): array
    {
        $errors = [];
        $clean = [];

        foreach ($data as $key => $value) {
            if (! is_string($key) || ! SchemaManager::isValidColumnIdentifier($key)) {
                $errors['__form'][] = 'Payload contains an invalid field name.';

                continue;
            }

            if ($schema->isSystemColumn($key)) {
                $errors[$key][] = "Field [{$key}] is read-only.";

                continue;
            }

            $field = $schema->field($key);

            if ($field === null) {
                $errors[$key][] = "Field [{$key}] is not defined on entity [{$schema->entityKey}].";

                continue;
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';

            if ($type === 'computed') {
                $errors[$key][] = "Field [{$key}] is read-only.";

                continue;
            }

            if (! $schema->hasColumn($key)) {
                $errors[$key][] = "Field [{$key}] is not a column of table [{$schema->table}].";

                continue;
            }

            $result = $this->validateValue($schema, $key, $field, $type, $value, $existing, $errors);

            if ($result['ok']) {
                $clean[$key] = $result['value'];
            }
        }

        foreach ($schema->fields as $key => $field) {
            if (($field['type'] ?? null) === 'computed' || ($field['required'] ?? false) !== true) {
                continue;
            }

            $present = array_key_exists($key, $data);

            if (($creating && (! $present || $this->isBlank($data[$key])))
                || (! $creating && $present && $this->isBlank($data[$key]))) {
                if (! isset($errors[$key])) {
                    $errors[$key][] = "Field [{$key}] is required.";
                }
            }
        }

        $this->validateUniqueKeys($schema, $clean, $existing, $errors);
        $this->validateExpressions($schema, $this->validationContext($existing, $clean), $errors);

        if ($errors !== []) {
            throw new RecordValidationException($errors);
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, list<string>>  $errors
     * @return array{ok: bool, value: mixed}
     */
    private function validateValue(
        EntitySchema $schema,
        string $key,
        array $field,
        string $type,
        mixed $value,
        ?array $existing,
        array &$errors,
    ): array {
        if ($value === null) {
            return ['ok' => true, 'value' => null];
        }

        if ($value === '') {
            return ['ok' => true, 'value' => in_array($type, ['string', 'text'], true) ? '' : null];
        }

        if ($value === [] && $type !== 'json') {
            $errors[$key][] = "Field [{$key}] has an invalid value.";

            return ['ok' => false, 'value' => null];
        }

        if ($type === 'attachment' && is_array($value)) {
            $errors[$key][] = "Field [{$key}] must be a single attachment id.";

            return ['ok' => false, 'value' => null];
        }

        try {
            $typeError = $this->types->validate($key, $field, $value);
        } catch (FormException $exception) {
            throw new RecordException('ENTITY_INVALID', 422, $exception->getMessage());
        }

        if ($typeError !== null) {
            $errors[$key][] = $typeError;

            return ['ok' => false, 'value' => null];
        }

        if ($type === 'enum' || isset($field['dictionary']) || is_array($field['values'] ?? null)) {
            $enumError = $this->rules->validateEnum($schema->tenantId, $key, $field, $value, $existing);

            if ($enumError !== null) {
                $errors[$key][] = $enumError;

                return ['ok' => false, 'value' => null];
            }
        }

        $normalized = match ($type) {
            'integer', 'bigint', 'reference', 'attachment' => (int) $value,
            'boolean' => $this->normalizeBoolean($value),
            default => $value,
        };

        return ['ok' => true, 'value' => $normalized];
    }

    private function normalizeBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $lower = strtolower($value);

            return $lower === '1' || $lower === 'true';
        }

        return (int) $value === 1;
    }

    private function isBlank(mixed $value): bool
    {
        if ($value === null || $value === []) {
            return true;
        }

        return is_string($value) && trim($value) === '';
    }

    /**
     * @param  array<string, mixed>  $clean
     * @param  array<string, mixed>|null  $existing
     * @return array<string, mixed>
     */
    private function validationContext(?array $existing, array $clean): array
    {
        $context = $existing ?? [];

        foreach ($clean as $key => $value) {
            $context[$key] = $value;
        }

        return $context;
    }

    /**
     * @param  array<string, mixed>  $clean
     * @param  array<string, mixed>|null  $existing
     * @param  array<string, list<string>>  $errors
     */
    private function validateUniqueKeys(EntitySchema $schema, array $clean, ?array $existing, array &$errors): void
    {
        foreach ($schema->uniqueKeys as $group) {
            $touched = $existing === null;

            foreach ($group as $column) {
                if (array_key_exists($column, $clean)) {
                    $touched = true;
                }
            }

            if (! $touched) {
                continue;
            }

            $candidates = [];
            $skip = false;

            foreach ($group as $column) {
                if (array_key_exists($column, $clean)) {
                    $value = $clean[$column];
                } elseif ($existing !== null && array_key_exists($column, $existing)) {
                    $value = $existing[$column];
                } else {
                    $value = null;
                }

                if ($value === null) {
                    $skip = true;

                    break;
                }

                $candidates[$column] = $schema->toStorageValue($column, $value);
            }

            if ($skip) {
                continue;
            }

            $query = DB::table($schema->qualifiedTable())->where('tenant_id', $schema->tenantId);

            foreach ($candidates as $column => $value) {
                $query->where($column, $value);
            }

            if ($existing !== null && isset($existing[$schema->primaryKey])) {
                $query->where($schema->primaryKey, '!=', $existing[$schema->primaryKey]);
            }

            try {
                $exists = $query->exists();
            } catch (QueryException $exception) {
                throw new RecordException('ENTITY_TABLE_MISSING', 422, "Tenant table [{$schema->schemaName}.{$schema->table}] is not queryable.");
            }

            if (! $exists) {
                continue;
            }

            $target = $group[0];

            foreach ($group as $column) {
                if (array_key_exists($column, $clean)) {
                    $target = $column;

                    break;
                }
            }

            $errors[$target][] = count($group) === 1
                ? "Field [{$target}] value already exists."
                : 'Fields ['.implode(', ', $group).'] combination already exists.';
        }
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, list<string>>  $errors
     */
    private function validateExpressions(EntitySchema $schema, array $context, array &$errors): void
    {
        foreach ($schema->validations as $entry) {
            $rule = $entry['rule'];
            $expr = $entry['expr'];

            if ($expr === null) {
                if ($rule === 'plan_finish_gte_plan_start') {
                    $message = $this->rules->planFinishError($context);

                    if ($message !== null) {
                        $target = isset($schema->fields['plan_finish']) ? 'plan_finish' : '__form';
                        $errors[$target][] = $message;
                    }

                    continue;
                }

                throw new RecordException('ENTITY_INVALID', 422, "Unsupported entity validation [{$rule}].");
            }

            try {
                $passed = $this->expressions->evaluate($expr, $context);
            } catch (FormException $exception) {
                throw new RecordException('ENTITY_INVALID', 422, $exception->getMessage());
            }

            if ($passed) {
                continue;
            }

            $target = '__form';

            foreach ($this->expressions->identifiers($expr) as $identifier) {
                if (isset($schema->fields[$identifier])) {
                    $target = $identifier;

                    break;
                }
            }

            $errors[$target][] = "Field [{$target}] failed validation [{$rule}].";
        }
    }
}
