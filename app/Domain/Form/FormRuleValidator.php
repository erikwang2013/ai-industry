<?php

namespace App\Domain\Form;

use App\Domain\Config\DictionaryService;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use App\Models\DictionaryItem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Applies manifest field rules (max/min/length/regex/in/date_order/...),
 * dictionary linkage and tenant-isolated unique lookups.
 */
class FormRuleValidator
{
    public function __construct(private readonly SchemaManager $schemas) {}

    /**
     * @param  array<string, mixed>  $field
     * @param  array{name: string, params: list<string>, raw: string}  $rule
     * @param  array<string, mixed>  $context
     * @param  array<string, list<string>>  $errors
     * @param  array<string, mixed>  $schema
     */
    public function applyRule(
        string $fieldKey,
        array $field,
        mixed $value,
        array $rule,
        array $context,
        array &$errors,
        array $schema,
    ): void {
        $name = $rule['name'];
        $params = $rule['params'];
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';

        switch ($name) {
            case 'max':
            case 'min':
                $this->checkBound($fieldKey, $type, $value, $name, $params, $errors);

                return;

            case 'length':
                $this->checkLength($fieldKey, $type, $value, $params, $errors);

                return;

            case 'regex':
                $pattern = $params[0] ?? '';

                if ($pattern === '' || @preg_match($pattern, '') === false) {
                    throw new FormException('FORM_RULE_INVALID', 422, "Rule [regex] has an invalid pattern on field [{$fieldKey}].");
                }

                if (! is_scalar($value) || @preg_match($pattern, (string) $value) !== 1) {
                    $errors[$fieldKey][] = "Field [{$fieldKey}] format is invalid.";
                }

                return;

            case 'in':
                $allowed = $params;

                if ($allowed === [] && is_array($field['values'] ?? null)) {
                    $allowed = array_map(static fn (mixed $item): string => (string) $item, array_filter($field['values'], 'is_scalar'));
                }

                if ($allowed === []) {
                    throw new FormException('FORM_RULE_INVALID', 422, "Rule [in] requires allowed values on field [{$fieldKey}].");
                }

                if (! is_scalar($value) || ! in_array((string) $value, $allowed, true)) {
                    $errors[$fieldKey][] = "Field [{$fieldKey}] must be one of: ".implode(', ', $allowed).'.';
                }

                return;

            case 'has_attachment':
            case 'attachment_required':
                return;

            case 'required_fields':
                foreach ($params as $requiredField) {
                    if (preg_match('/^[a-z][a-z0-9_]*$/', $requiredField) !== 1) {
                        throw new FormException('FORM_RULE_INVALID', 422, "Rule [required_fields] has an invalid field name [{$requiredField}].");
                    }

                    if ($this->isBlank($context[$requiredField] ?? null)) {
                        $errors[$requiredField][] = "Field [{$requiredField}] is required.";
                    }
                }

                return;

            case 'date_order':
                $this->checkDateOrder($fieldKey, $value, $params, $context, $errors);

                return;

            case 'plan_finish_gte_plan_start':
                $message = $this->planFinishError($context);

                if ($message !== null) {
                    $schemaFields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
                    $target = isset($schemaFields['plan_finish']) ? 'plan_finish' : $fieldKey;
                    $errors[$target][] = $message;
                }

                return;

            default:
                throw new FormException('FORM_RULE_UNSUPPORTED', 422, "Unsupported validation rule [{$name}] on field [{$fieldKey}].");
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function planFinishError(array $context): ?string
    {
        $start = $context['plan_start'] ?? null;
        $finish = $context['plan_finish'] ?? null;

        if ($this->isBlank($start) || $this->isBlank($finish) || strcmp((string) $finish, (string) $start) >= 0) {
            return null;
        }

        return 'Field [plan_finish] must be greater than or equal to [plan_start].';
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>|null  $existingRecord
     */
    public function validateEnum(int $tenantId, string $fieldKey, array $field, mixed $value, ?array $existingRecord): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $dictionary = is_string($field['dictionary'] ?? null) && $field['dictionary'] !== '' ? $field['dictionary'] : null;

        if ($dictionary !== null) {
            $item = DictionaryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('dict_code', $dictionary)
                ->where('item_code', $value)
                ->first();

            if (! $item instanceof DictionaryItem) {
                return "Field [{$fieldKey}] value [{$value}] is not in dictionary [{$dictionary}].";
            }

            if ($item->status !== DictionaryService::STATUS_ENABLED) {
                $historical = is_array($existingRecord)
                    && array_key_exists($fieldKey, $existingRecord)
                    && (string) $existingRecord[$fieldKey] === $value;

                if (! $historical) {
                    return "Field [{$fieldKey}] value [{$value}] is disabled in dictionary [{$dictionary}].";
                }
            }

            return null;
        }

        if (is_array($field['values'] ?? null)) {
            $allowed = array_values(array_map(
                static fn (mixed $item): string => (string) $item,
                array_filter($field['values'], 'is_scalar'),
            ));

            if (! in_array($value, $allowed, true)) {
                return "Field [{$fieldKey}] must be one of: ".implode(', ', $allowed).'.';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>|null  $existingRecord
     */
    public function validateUnique(int $tenantId, array $schema, string $fieldKey, mixed $value, ?array $existingRecord): ?string
    {
        if (! is_scalar($value) || ! SchemaManager::isValidColumnIdentifier($fieldKey)) {
            return null;
        }

        $table = $schema['entity_table'] ?? null;

        if (! is_string($table) || ! SchemaManager::isValidIdentifier($table)) {
            throw new FormException('FORM_TABLE_INVALID', 422, "Entity table for field [{$fieldKey}] is invalid.");
        }

        $schemaName = is_string($schema['schema_name'] ?? null) && SchemaManager::isTenantSchema($schema['schema_name'])
            ? $schema['schema_name']
            : $this->schemas->tenantSchema($tenantId);
        $qualified = $schemaName.'.'.$table;
        $physical = SqlNaming::physicalTable($table);
        $qualifiedPhysical = $schemaName.'.'.$physical;
        $primaryKey = is_string($schema['primary_key'] ?? null) && SchemaManager::isValidColumnIdentifier($schema['primary_key'])
            ? $schema['primary_key']
            : 'id';

        $exists = DB::selectOne('select to_regclass(?::text) as regclass', [SqlNaming::quote($schemaName).'.'.SqlNaming::quote($physical)]);

        if (! is_object($exists) || ! isset($exists->regclass)) {
            throw new FormException('FORM_TABLE_MISSING', 422, "Tenant table [{$qualifiedPhysical}] does not exist.");
        }

        $query = DB::table($qualified)
            ->where('tenant_id', $tenantId)
            ->where($fieldKey, is_bool($value) ? (int) $value : $value);

        $excludeId = is_array($existingRecord) ? ($existingRecord[$primaryKey] ?? null) : null;

        if (is_int($excludeId) || (is_string($excludeId) && $excludeId !== '')) {
            $query->where($primaryKey, '!=', $excludeId);
        }

        try {
            $duplicate = $query->exists();
        } catch (QueryException $exception) {
            if ($this->isUndefinedTable($exception)) {
                throw new FormException('FORM_TABLE_MISSING', 422, "Tenant table [{$qualifiedPhysical}] does not exist.");
            }

            throw $exception;
        }

        return $duplicate ? "Field [{$fieldKey}] value [{$value}] already exists." : null;
    }

    /**
     * @param  list<string>  $params
     * @param  array<string, list<string>>  $errors
     */
    private function checkBound(string $fieldKey, string $type, mixed $value, string $rule, array $params, array &$errors): void
    {
        $limit = $params[0] ?? null;

        if ($limit === null || ! is_numeric($limit)) {
            throw new FormException('FORM_RULE_INVALID', 422, "Rule [{$rule}] requires a numeric parameter on field [{$fieldKey}].");
        }

        $limit = (float) $limit;
        $isMax = $rule === 'max';

        if (in_array($type, ['integer', 'bigint', 'decimal'], true)) {
            $size = (float) $value;
            $unit = '';
        } elseif (is_array($value)) {
            $size = (float) count($value);
            $unit = ' items';
        } else {
            $size = (float) mb_strlen((string) $value);
            $unit = ' characters';
        }

        if (($isMax && $size > $limit) || (! $isMax && $size < $limit)) {
            $verb = $isMax ? 'at most' : 'at least';
            $shown = floor($limit) === $limit ? (string) (int) $limit : (string) $limit;
            $errors[$fieldKey][] = "Field [{$fieldKey}] must be {$verb} {$shown}{$unit}.";
        }
    }

    /**
     * @param  list<string>  $params
     * @param  array<string, list<string>>  $errors
     */
    private function checkLength(string $fieldKey, string $type, mixed $value, array $params, array &$errors): void
    {
        $limit = $params[0] ?? null;

        if ($limit === null || preg_match('/^[0-9]+$/', $limit) !== 1) {
            throw new FormException('FORM_RULE_INVALID', 422, "Rule [length] requires a non-negative integer on field [{$fieldKey}].");
        }

        $limit = (int) $limit;

        if (in_array($type, ['string', 'text'], true) || is_string($value)) {
            if (mb_strlen((string) $value) > $limit) {
                $errors[$fieldKey][] = "Field [{$fieldKey}] must be at most {$limit} characters.";
            }

            return;
        }

        if (is_array($value)) {
            if (count($value) > $limit) {
                $errors[$fieldKey][] = "Field [{$fieldKey}] must contain at most {$limit} items.";
            }

            return;
        }

        throw new FormException('FORM_RULE_INVALID', 422, "Rule [length] is not supported for field [{$fieldKey}] of type [{$type}].");
    }

    /**
     * @param  list<string>  $params
     * @param  array<string, mixed>  $context
     * @param  array<string, list<string>>  $errors
     */
    private function checkDateOrder(string $fieldKey, mixed $value, array $params, array $context, array &$errors): void
    {
        if (count($params) >= 2) {
            $earlier = $params[0];
            $later = $params[1];
        } elseif (count($params) === 1) {
            $earlier = $params[0];
            $later = $fieldKey;
        } else {
            throw new FormException('FORM_RULE_INVALID', 422, "Rule [date_order] requires field parameters on field [{$fieldKey}].");
        }

        foreach ([$earlier, $later] as $name) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                throw new FormException('FORM_RULE_INVALID', 422, "Rule [date_order] has an invalid field name [{$name}].");
            }
        }

        $left = $earlier === $fieldKey ? $value : ($context[$earlier] ?? null);
        $right = $later === $fieldKey ? $value : ($context[$later] ?? null);

        if ($this->isBlank($left) || $this->isBlank($right)) {
            return;
        }

        if (strcmp((string) $left, (string) $right) > 0) {
            $errors[$fieldKey][] = "Field [{$fieldKey}] violates date_order: [{$earlier}] must not be later than [{$later}].";
        }
    }

    private function isUndefinedTable(QueryException $exception): bool
    {
        $code = (string) $exception->getCode();

        return $code === '42P01'
            || $code === '3F000'
            || str_contains($exception->getMessage(), '42P01')
            || str_contains($exception->getMessage(), '3F000');
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
