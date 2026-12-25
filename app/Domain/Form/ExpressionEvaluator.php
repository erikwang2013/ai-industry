<?php

namespace App\Domain\Form;

/**
 * Safe validator for manifest entity validation expressions, e.g.
 * "plan_finish is null or plan_start is null or plan_finish >= plan_start".
 *
 * Only field references, literals, comparisons, is [not] null, in (...),
 * parentheses, and/or/not are accepted (same grammar family as
 * GuardExpressionValidator). Evaluation is three-valued (SQL-like): a
 * comparison touching null or blank string yields null/unknown, and a
 * validation fails only when the expression evaluates to false. No PHP code
 * is ever evaluated.
 */
class ExpressionEvaluator
{
    /** @var list<array{type: string, value: string}> */
    private array $tokens = [];

    /** @var array<string, mixed> */
    private array $context = [];

    private int $position = 0;

    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluate(string $expression, array $context): bool
    {
        $this->context = $context;
        $this->tokens = $this->tokenize($expression);

        if ($this->tokens === []) {
            throw new FormException('FORM_EXPRESSION_INVALID', 422, 'Validation expression must not be empty.');
        }

        $this->position = 0;
        $result = $this->toBool3($this->parseOr());

        if ($this->position < count($this->tokens)) {
            throw new FormException('FORM_EXPRESSION_INVALID', 422, "Unexpected token [{$this->tokens[$this->position]['value']}] in validation expression [{$expression}].");
        }

        // null is "unknown" (optional fields absent); only explicit false fails.
        return $result !== false;
    }

    /**
     * Field identifiers referenced by an expression, in first-seen order.
     *
     * @return list<string>
     */
    public function identifiers(string $expression): array
    {
        try {
            $tokens = $this->tokenize($expression);
        } catch (FormException) {
            return [];
        }

        $keywords = ['and', 'or', 'not', 'is', 'in', 'null', 'true', 'false'];
        $result = [];

        foreach ($tokens as $token) {
            if ($token['type'] !== 'identifier' || in_array(strtolower($token['value']), $keywords, true)) {
                continue;
            }

            $root = explode('.', $token['value'])[0];

            foreach ([$token['value'], $root] as $name) {
                if (! in_array($name, $result, true)) {
                    $result[] = $name;
                }
            }
        }

        return $result;
    }

    private function parseOr(): mixed
    {
        $left = $this->parseAnd();

        while ($this->matchWord('or')) {
            $right = $this->parseAnd();
            $left = $this->or3($this->toBool3($left), $this->toBool3($right));
        }

        return $left;
    }

    private function parseAnd(): mixed
    {
        $left = $this->parseNot();

        while ($this->matchWord('and')) {
            $right = $this->parseNot();
            $left = $this->and3($this->toBool3($left), $this->toBool3($right));
        }

        return $left;
    }

    private function parseNot(): mixed
    {
        if ($this->matchWord('not')) {
            return $this->not3($this->toBool3($this->parseNot()));
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): mixed
    {
        if ($this->matchOp('(')) {
            $value = $this->parseOr();
            $this->expectOp(')');

            return $value;
        }

        $left = $this->parseOperand();

        if ($this->matchWord('is')) {
            $negate = $this->matchWord('not');
            $this->expectWord('null');

            return $negate ? ! $this->isUnknown($left) : $this->isUnknown($left);
        }

        if ($this->matchWord('in')) {
            $this->expectOp('(');
            $candidates = [];

            if (! $this->matchOp(')')) {
                do {
                    $candidates[] = $this->parseOperand();
                } while ($this->matchOp(','));

                $this->expectOp(')');
            }

            if ($this->isUnknown($left)) {
                return null;
            }

            foreach ($candidates as $candidate) {
                if (! $this->isUnknown($candidate) && $this->compare($left, $candidate) === 0) {
                    return true;
                }
            }

            return false;
        }

        $operator = $this->peekComparison();

        if ($operator === null) {
            return $left;
        }

        $this->position++;
        $right = $this->parseOperand();

        if ($this->isUnknown($left) || $this->isUnknown($right)) {
            return null;
        }

        $comparison = $this->compare($left, $right);

        return match ($operator) {
            '=', '==' => $comparison === 0,
            '!=' => $comparison !== 0,
            '>' => $comparison > 0,
            '>=' => $comparison >= 0,
            '<' => $comparison < 0,
            '<=' => $comparison <= 0,
            default => null,
        };
    }

    private function parseOperand(): mixed
    {
        $token = $this->current();

        if ($token === null) {
            throw new FormException('FORM_EXPRESSION_INVALID', 422, 'Unexpected end of validation expression.');
        }

        $this->position++;

        if ($token['type'] === 'number') {
            return str_contains($token['value'], '.') ? (float) $token['value'] : (int) $token['value'];
        }

        if ($token['type'] === 'string') {
            return $token['value'];
        }

        if ($token['type'] === 'identifier') {
            $lower = strtolower($token['value']);

            if (in_array($lower, ['and', 'or', 'not', 'is', 'in'], true)) {
                throw new FormException('FORM_EXPRESSION_INVALID', 422, "Unexpected keyword [{$token['value']}] in validation expression.");
            }

            return match ($lower) {
                'true' => true,
                'false' => false,
                'null' => null,
                default => $this->resolve($token['value']),
            };
        }

        throw new FormException('FORM_EXPRESSION_INVALID', 422, "Unexpected token [{$token['value']}] in validation expression.");
    }

    private function resolve(string $path): mixed
    {
        $value = $this->context;

        if (! str_contains($path, '.')) {
            return array_key_exists($path, $value) ? $value[$path] : null;
        }

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    private function isUnknown(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    private function compare(mixed $left, mixed $right): int
    {
        if (is_bool($left) || is_bool($right)) {
            return ((int) (bool) $left) <=> ((int) (bool) $right);
        }

        if (is_array($left) || is_array($right)) {
            return $left == $right ? 0 : 1;
        }

        if (is_numeric($left) && is_numeric($right)) {
            return (float) $left <=> (float) $right;
        }

        return strcmp((string) $left, (string) $right);
    }

    private function toBool3(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        return is_bool($value) ? $value : (bool) $value;
    }

    private function or3(?bool $left, ?bool $right): ?bool
    {
        if ($left === true || $right === true) {
            return true;
        }

        if ($left === false && $right === false) {
            return false;
        }

        return null;
    }

    private function and3(?bool $left, ?bool $right): ?bool
    {
        if ($left === false || $right === false) {
            return false;
        }

        if ($left === true && $right === true) {
            return true;
        }

        return null;
    }

    private function not3(?bool $value): ?bool
    {
        return $value === null ? null : ! $value;
    }

    /**
     * @return list<array{type: string, value: string}>
     */
    private function tokenize(string $expression): array
    {
        $tokens = [];
        $length = strlen($expression);
        $position = 0;

        while ($position < $length) {
            $rest = ltrim(substr($expression, $position));

            if ($rest === '') {
                break;
            }

            $position = $length - strlen($rest);

            if (preg_match('/^(==|!=|>=|<=|>|<|=|\(|\)|,)/', $rest, $match) === 1) {
                $tokens[] = ['type' => 'op', 'value' => $match[1]];
                $position += strlen($match[1]);

                continue;
            }

            if ($rest[0] === "'" || $rest[0] === '"') {
                $end = strpos($rest, $rest[0], 1);

                if ($end === false) {
                    throw new FormException('FORM_EXPRESSION_INVALID', 422, 'Unterminated string literal in validation expression.');
                }

                $tokens[] = ['type' => 'string', 'value' => substr($rest, 1, $end - 1)];
                $position += $end + 1;

                continue;
            }

            if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?/', $rest, $match) === 1) {
                $tokens[] = ['type' => 'number', 'value' => $match[0]];
                $position += strlen($match[0]);

                continue;
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*/', $rest, $match) === 1) {
                $tokens[] = ['type' => 'identifier', 'value' => $match[0]];
                $position += strlen($match[0]);

                continue;
            }

            throw new FormException('FORM_EXPRESSION_INVALID', 422, 'Unsupported token in validation expression.');
        }

        return $tokens;
    }

    /**
     * @return array{type: string, value: string}|null
     */
    private function current(): ?array
    {
        return $this->tokens[$this->position] ?? null;
    }

    private function peekComparison(): ?string
    {
        $token = $this->current();

        if ($token === null || $token['type'] !== 'op') {
            return null;
        }

        return in_array($token['value'], ['=', '==', '!=', '>', '>=', '<', '<='], true) ? $token['value'] : null;
    }

    private function matchOp(string $operator): bool
    {
        $token = $this->current();

        if ($token !== null && $token['type'] === 'op' && $token['value'] === $operator) {
            $this->position++;

            return true;
        }

        return false;
    }

    private function expectOp(string $operator): void
    {
        if (! $this->matchOp($operator)) {
            throw new FormException('FORM_EXPRESSION_INVALID', 422, "Expected [{$operator}] in validation expression.");
        }
    }

    private function matchWord(string $word): bool
    {
        $token = $this->current();

        if ($token !== null && $token['type'] === 'identifier' && strtolower($token['value']) === $word) {
            $this->position++;

            return true;
        }

        return false;
    }

    private function expectWord(string $word): void
    {
        if (! $this->matchWord($word)) {
            throw new FormException('FORM_EXPRESSION_INVALID', 422, "Expected [{$word}] in validation expression.");
        }
    }
}
