<?php

namespace App\Domain\Flow;

use Closure;

/**
 * Resolves guard identifiers (record fields, context paths, named guards) and
 * evaluates comparison/membership operators. Every unknown path or unevaluable
 * guard throws GuardEvaluationException so GuardEvaluator fails closed.
 *
 * @internal
 */
final class GuardValueResolver
{
    /**
     * @param  array<string, mixed>  $context
     * @param  Closure(string, array<string, mixed>): mixed|null  $resolver
     */
    public function __construct(
        private readonly array $context,
        private readonly ?Closure $resolver,
    ) {}

    public function resolveIdentifier(string $path): mixed
    {
        $guards = $this->context['guards'] ?? null;

        if (! str_contains($path, '.') && is_array($guards) && array_key_exists($path, $guards)) {
            return $this->resolveGuardValue($path, $guards[$path]);
        }

        $found = false;
        $value = $this->lookupPath($path, $found);

        if ($found) {
            return $value;
        }

        if (! str_contains($path, '.')) {
            return $this->resolveNamedGuard($path);
        }

        throw new GuardEvaluationException("Unknown field [{$path}].");
    }

    public function compare(string $operator, mixed $left, mixed $right): bool
    {
        if ($left === null || $right === null) {
            return match ($operator) {
                '==' => $left === null && $right === null,
                '!=' => ! ($left === null && $right === null),
                default => false,
            };
        }

        if ($operator === '==') {
            return $this->equals($left, $right);
        }

        if ($operator === '!=') {
            return ! $this->equals($left, $right);
        }

        if (! is_scalar($left) || ! is_scalar($right)) {
            return false;
        }

        if ($this->isNumber($left) && $this->isNumber($right)) {
            $l = (float) $left;
            $r = (float) $right;
        } elseif (is_string($left) && is_string($right)) {
            $l = $left;
            $r = $right;
        } else {
            return false;
        }

        return match ($operator) {
            '>' => $l > $r,
            '>=' => $l >= $r,
            '<' => $l < $r,
            '<=' => $l <= $r,
            default => false,
        };
    }

    /**
     * @param  list<mixed>  $items
     */
    public function inList(mixed $left, array $items, bool $negated): bool
    {
        if ($left === null) {
            // Keep `x not in (...)` consistent with `x != ...` for null values.
            return $negated;
        }

        $matched = false;

        foreach ($items as $item) {
            if ($this->equals($left, $item)) {
                $matched = true;

                break;
            }
        }

        return $negated ? ! $matched : $matched;
    }

    public function contains(mixed $left, mixed $right): bool
    {
        if (is_array($left)) {
            foreach ($left as $item) {
                if ($this->equals($item, $right)) {
                    return true;
                }
            }

            return false;
        }

        if (is_string($left) && is_string($right)) {
            return $right !== '' && str_contains($left, $right);
        }

        return false;
    }

    public function equals(mixed $left, mixed $right): bool
    {
        if (is_bool($left) || is_bool($right)) {
            return is_bool($left) && is_bool($right) && $left === $right;
        }

        if ($this->isNumber($left) && $this->isNumber($right)) {
            return (float) $left === (float) $right;
        }

        return $left === $right;
    }

    private function lookupPath(string $path, bool &$found): mixed
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);
        $found = false;

        if ($root === 'record') {
            if (! array_key_exists('record', $this->context)) {
                return null;
            }

            $current = $this->context['record'];
            $found = true;
        } elseif (array_key_exists($root, $this->context)) {
            $current = $this->context[$root];
            $found = true;
        } elseif (is_array($this->context['record'] ?? null) && array_key_exists($root, $this->context['record'])) {
            $current = $this->context['record'][$root];
            $found = true;
        } else {
            return null;
        }

        foreach ($segments as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];

                continue;
            }

            if (is_object($current) && (property_exists($current, $segment) || isset($current->{$segment}))) {
                $current = $current->{$segment};

                continue;
            }

            $found = false;

            return null;
        }

        return $current;
    }

    private function resolveNamedGuard(string $name): mixed
    {
        if ($this->resolver !== null) {
            $result = $this->invokeResolver($name);

            if ($result !== null) {
                return $this->normalizeGuardResult($name, $result);
            }
        }

        $derived = $this->deriveDefaultGuard($name);

        if ($derived !== null) {
            return $derived;
        }

        if (in_array($name, GuardEvaluator::BUILTIN_GUARDS, true)) {
            throw new GuardEvaluationException("Guard [{$name}] could not be evaluated: no resolver result.");
        }

        throw new GuardEvaluationException("Unknown field or guard [{$name}].");
    }

    private function resolveGuardValue(string $name, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value instanceof GuardResult) {
            if ($value->allowed) {
                return true;
            }

            throw new GuardEvaluationException("Guard [{$name}] denied: ".($value->reason ?? 'denied'));
        }

        if (is_callable($value)) {
            try {
                $result = $value($this->context);
            } catch (\Throwable) {
                throw new GuardEvaluationException("Guard [{$name}] could not be evaluated: resolver threw.");
            }

            return $this->normalizeGuardResult($name, $result);
        }

        throw new GuardEvaluationException("Guard [{$name}] could not be evaluated: invalid guard value.");
    }

    private function invokeResolver(string $name): mixed
    {
        try {
            return ($this->resolver)($name, $this->context);
        } catch (\Throwable) {
            throw new GuardEvaluationException("Guard [{$name}] could not be evaluated: resolver threw.");
        }
    }

    private function normalizeGuardResult(string $name, mixed $result): bool
    {
        if (is_bool($result)) {
            return $result;
        }

        if ($result instanceof GuardResult) {
            if ($result->allowed) {
                return true;
            }

            throw new GuardEvaluationException("Guard [{$name}] denied: ".($result->reason ?? 'denied'));
        }

        throw new GuardEvaluationException("Guard [{$name}] could not be evaluated: resolver must return boolean or GuardResult.");
    }

    private function deriveDefaultGuard(string $name): ?bool
    {
        $record = $this->context['record'] ?? null;

        if ($name === 'not_frozen' && is_array($record)) {
            if (array_key_exists('is_frozen', $record)) {
                return ! $this->toBoolValue($record['is_frozen']);
            }

            if (array_key_exists('frozen', $record)) {
                return ! $this->toBoolValue($record['frozen']);
            }

            return true;
        }

        if ($name === 'approval_approved') {
            if (array_key_exists('approved', $this->context)) {
                return $this->context['approved'] === true;
            }

            if (array_key_exists('approval_approved', $this->context)) {
                return $this->context['approval_approved'] === true;
            }

            return null;
        }

        return null;
    }

    private function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value)
            || (is_string($value) && is_numeric($value) && trim($value) === $value);
    }

    private function toBoolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 't', 'true', 'y', 'yes'], true);
        }

        return false;
    }
}
