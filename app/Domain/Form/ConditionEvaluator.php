<?php

namespace App\Domain\Form;

use ArrayAccess;

/**
 * Evaluates visible_when conditions against a form value context.
 *
 * Accepted shapes:
 *   - single condition: {"field": "kit_status", "op": "eq", "value": "complete"}
 *   - list of conditions (AND)
 *   - compound: {"all": [...]}, {"any": [...]}, {"and": [...]}, {"or": [...]}, {"not": {...}}
 * Supported ops: eq, ne, in, not_in, gt, gte, lt, lte, contains, is_null, is_not_null.
 */
class ConditionEvaluator
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluate(mixed $condition, array $context): bool
    {
        if ($condition === null || $condition === []) {
            return true;
        }

        if (! is_array($condition)) {
            throw new FormException('FORM_CONDITION_INVALID', 422, 'visible_when condition must be an object or list of objects.');
        }

        if (array_is_list($condition)) {
            foreach ($condition as $item) {
                if (! $this->evaluate($item, $context)) {
                    return false;
                }
            }

            return true;
        }

        if (array_key_exists('all', $condition) || array_key_exists('and', $condition)) {
            $items = $condition['all'] ?? $condition['and'];

            if (! is_array($items)) {
                throw new FormException('FORM_CONDITION_INVALID', 422, 'visible_when "all" must be a list of conditions.');
            }

            foreach ($items as $item) {
                if (! $this->evaluate($item, $context)) {
                    return false;
                }
            }

            return true;
        }

        if (array_key_exists('any', $condition) || array_key_exists('or', $condition)) {
            $items = $condition['any'] ?? $condition['or'];

            if (! is_array($items)) {
                throw new FormException('FORM_CONDITION_INVALID', 422, 'visible_when "any" must be a list of conditions.');
            }

            foreach ($items as $item) {
                if ($this->evaluate($item, $context)) {
                    return true;
                }
            }

            return false;
        }

        if (array_key_exists('not', $condition)) {
            return ! $this->evaluate($condition['not'], $context);
        }

        $field = $condition['field'] ?? null;

        if (! is_string($field) || $field === '') {
            throw new FormException('FORM_CONDITION_INVALID', 422, 'visible_when condition requires a non-empty "field".');
        }

        $operator = strtolower(trim((string) ($condition['op'] ?? $condition['operator'] ?? 'eq')));
        $expected = $condition['value'] ?? null;
        $actual = $this->resolve($field, $context);

        return match ($operator) {
            'eq', '=' => $this->equals($actual, $expected),
            'ne', '!=' => ! $this->equals($actual, $expected),
            'in' => $this->in($actual, $expected),
            'not_in' => ! $this->in($actual, $expected),
            'gt' => $this->compareWith($actual, $expected, '>'),
            'gte' => $this->compareWith($actual, $expected, '>='),
            'lt' => $this->compareWith($actual, $expected, '<'),
            'lte' => $this->compareWith($actual, $expected, '<='),
            'contains' => $this->contains($actual, $expected),
            'is_null', 'null' => array_key_exists('value', $condition) && is_bool($expected)
                ? $this->isNullish($actual) === $expected
                : $this->isNullish($actual),
            'is_not_null', 'not_null' => ! $this->isNullish($actual),
            default => throw new FormException('FORM_CONDITION_INVALID', 422, "Unsupported visible_when operator [{$operator}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolve(string $path, array $context): mixed
    {
        if (str_starts_with($path, '$')) {
            $path = ltrim(substr($path, 1), '.');
        }

        $value = $context;

        foreach (explode('.', $path) as $segment) {
            if (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];

                continue;
            }

            if ($value instanceof ArrayAccess && $value->offsetExists($segment)) {
                $value = $value[$segment];

                continue;
            }

            return null;
        }

        return $value;
    }

    private function isNullish(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function equals(mixed $left, mixed $right): bool
    {
        if ($this->isNullish($left) || $this->isNullish($right)) {
            return $this->isNullish($left) && $this->isNullish($right);
        }

        if (is_bool($left) || is_bool($right)) {
            return (bool) $left === (bool) $right;
        }

        if (is_array($left) || is_array($right)) {
            return $left == $right;
        }

        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left === (float) $right;
        }

        return (string) $left === (string) $right;
    }

    private function in(mixed $actual, mixed $expected): bool
    {
        $values = is_array($expected) ? array_values($expected) : [$expected];

        foreach ($values as $candidate) {
            if ($this->equals($actual, $candidate)) {
                return true;
            }
        }

        return false;
    }

    private function compareWith(mixed $left, mixed $right, string $operator): bool
    {
        if ($this->isNullish($left) || $this->isNullish($right) || is_array($left) || is_array($right)) {
            return false;
        }

        $comparison = is_numeric($left) && is_numeric($right)
            ? ((float) $left <=> (float) $right)
            : strcmp((string) $left, (string) $right);

        return match ($operator) {
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            default => false,
        };
    }

    private function contains(mixed $actual, mixed $expected): bool
    {
        if ($actual === null || $expected === null) {
            return false;
        }

        if (is_array($actual)) {
            foreach ($actual as $item) {
                if ($this->equals($item, $expected)) {
                    return true;
                }
            }

            return false;
        }

        if (is_string($actual) && is_scalar($expected)) {
            return str_contains($actual, (string) $expected);
        }

        return false;
    }
}
