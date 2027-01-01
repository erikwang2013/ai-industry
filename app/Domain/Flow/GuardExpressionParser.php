<?php

namespace App\Domain\Flow;

use Closure;

/**
 * Recursive-descent parser for the restricted guard DSL.
 *
 * Grammar (keywords are lowercase, identifiers/paths are case-sensitive):
 *   or       := and ('or' and)*
 *   and      := not ('and' not)*
 *   not      := 'not' not | comparison
 *   compare  := primary (('=='|'!='|'>'|'>='|'<'|'<=') primary
 *                       | 'in' list | 'not' 'in' list
 *                       | 'is' ['not'] 'null'
 *                       | 'contains' primary)?
 *   list     := '(' | '[' value (',' value)* ')' | ']'
 *   primary  := '(' or ')' | string | number | 'true' | 'false' | 'null' | path
 *
 * Boolean operators short-circuit like SQL/PHP (e.g. production mode OR user
 * role), but the skipped branch is still parsed so malformed syntax is rejected.
 * Resolver/field failures in an evaluated branch fail closed with a reason.
 *
 * @internal
 */
final class GuardExpressionParser
{
    private const MAX_DEPTH = 64;

    private int $pos = 0;

    private int $depth = 0;

    private bool $skipping = false;

    private readonly GuardValueResolver $values;

    /**
     * @param  list<array{type: string, value: mixed}>  $tokens
     * @param  array<string, mixed>  $context
     * @param  Closure(string, array<string, mixed>): mixed|null  $resolver
     */
    public function __construct(
        private readonly array $tokens,
        array $context,
        ?Closure $resolver,
    ) {
        $this->values = new GuardValueResolver($context, $resolver);
    }

    public function parse(): bool
    {
        $value = $this->parseOr();

        if ($this->pos < count($this->tokens)) {
            throw new GuardEvaluationException('Unexpected token ['.$this->describe($this->peek()).'].');
        }

        if (! is_bool($value)) {
            throw new GuardEvaluationException('Guard expression must evaluate to a boolean.');
        }

        return $value;
    }

    private function parseOr(): mixed
    {
        if ($this->skipping) {
            $this->parseAnd();

            while ($this->matchKeyword('or')) {
                $this->parseAnd();
            }

            return false;
        }

        $left = $this->parseAnd();

        while ($this->matchKeyword('or')) {
            $leftBool = $this->asBool($left, 'or');

            if ($leftBool) {
                $this->skipParsing(fn () => $this->parseAnd());
                $left = true;
            } else {
                $left = $this->asBool($this->parseAnd(), 'or');
            }
        }

        return $left;
    }

    private function parseAnd(): mixed
    {
        if ($this->skipping) {
            $this->parseNot();

            while ($this->matchKeyword('and')) {
                $this->parseNot();
            }

            return false;
        }

        $left = $this->parseNot();

        while ($this->matchKeyword('and')) {
            $leftBool = $this->asBool($left, 'and');

            if (! $leftBool) {
                $this->skipParsing(fn () => $this->parseNot());
                $left = false;
            } else {
                $left = $this->asBool($this->parseNot(), 'and');
            }
        }

        return $left;
    }

    private function parseNot(): mixed
    {
        if ($this->matchKeyword('not')) {
            $this->enter();

            try {
                $value = $this->parseNot();
            } finally {
                $this->leave();
            }

            return $this->skipping ? false : ! $this->asBool($value, 'not');
        }

        return $this->parseComparison();
    }

    private function enter(): void
    {
        if (++$this->depth > self::MAX_DEPTH) {
            throw new GuardEvaluationException('Guard expression exceeds maximum nesting depth.');
        }
    }

    private function leave(): void
    {
        $this->depth--;
    }

    /**
     * @param  callable(): mixed  $parse
     */
    private function skipParsing(callable $parse): void
    {
        $previous = $this->skipping;
        $this->skipping = true;

        try {
            $parse();
        } finally {
            $this->skipping = $previous;
        }
    }

    private function parseComparison(): mixed
    {
        $left = $this->parsePrimary();
        $token = $this->peek();

        if ($token !== null && $token['type'] === 'op') {
            $this->pos++;
            $right = $this->parsePrimary();

            return $this->values->compare((string) $token['value'], $left, $right);
        }

        if ($token !== null && $this->isKeyword($token, 'in')) {
            $this->pos++;

            return $this->values->inList($left, $this->parseList(), false);
        }

        if ($token !== null && $this->isKeyword($token, 'is')) {
            $this->pos++;
            $negated = $this->matchKeyword('not');
            $this->expectKeyword('null');

            return $negated ? $left !== null : $left === null;
        }

        if ($token !== null && $this->isKeyword($token, 'not')) {
            $next = $this->tokens[$this->pos + 1] ?? null;

            if ($next !== null && $this->isKeyword($next, 'in')) {
                $this->pos += 2;

                return $this->values->inList($left, $this->parseList(), true);
            }
        }

        if ($token !== null && $this->isKeyword($token, 'contains')) {
            $this->pos++;
            $right = $this->parsePrimary();

            return $this->values->contains($left, $right);
        }

        return $left;
    }

    private function parsePrimary(): mixed
    {
        $token = $this->peek();

        if ($token === null) {
            throw new GuardEvaluationException('Unexpected end of guard expression.');
        }

        if ($token['type'] === '(') {
            $this->pos++;
            $this->enter();

            try {
                $value = $this->parseOr();
            } finally {
                $this->leave();
            }

            $this->expect(')');

            return $value;
        }

        if ($token['type'] === 'string' || $token['type'] === 'number') {
            $this->pos++;

            return $this->skipping ? false : $token['value'];
        }

        if ($token['type'] !== 'ident') {
            throw new GuardEvaluationException('Unexpected token ['.$this->describe($token).'].');
        }

        $this->pos++;
        $value = (string) $token['value'];
        $lower = strtolower($value);

        if ($lower === 'null') {
            return null;
        }

        if ($lower === 'true') {
            return $this->skipping ? false : true;
        }

        if ($lower === 'false') {
            return false;
        }

        if (in_array($lower, ['and', 'or', 'not', 'in', 'is', 'contains'], true)) {
            throw new GuardEvaluationException("Unexpected keyword [{$value}].");
        }

        return $this->skipping ? false : $this->values->resolveIdentifier($value);
    }

    /**
     * @return list<mixed>
     */
    private function parseList(): array
    {
        $open = $this->peek();

        if ($open === null || ($open['type'] !== '(' && $open['type'] !== '[')) {
            throw new GuardEvaluationException('IN must be followed by a list.');
        }

        $this->pos++;
        $close = $open['type'] === '(' ? ')' : ']';
        $items = [];

        if ($this->peek() !== null && $this->peek()['type'] === $close) {
            throw new GuardEvaluationException('IN list must not be empty.');
        }

        while (true) {
            $items[] = $this->parsePrimary();

            if ($this->peek() !== null && $this->peek()['type'] === ',') {
                $this->pos++;

                continue;
            }

            break;
        }

        $this->expect($close);

        return $items;
    }

    private function asBool(mixed $value, string $operator): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        throw new GuardEvaluationException("Operator [{$operator}] requires boolean operands.");
    }

    /**
     * @return array{type: string, value: mixed}|null
     */
    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    private function matchKeyword(string $keyword): bool
    {
        $token = $this->peek();

        if ($token !== null && $this->isKeyword($token, $keyword)) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function expectKeyword(string $keyword): void
    {
        if (! $this->matchKeyword($keyword)) {
            $token = $this->peek();
            $label = $token === null ? 'end of expression' : '['.$this->describe($token).']';
            throw new GuardEvaluationException("Expected [{$keyword}], got {$label}.");
        }
    }

    private function expect(string $type): void
    {
        $token = $this->peek();

        if ($token === null || $token['type'] !== $type) {
            $label = $token === null ? 'end of expression' : '['.$this->describe($token).']';
            throw new GuardEvaluationException("Expected [{$type}], got {$label}.");
        }

        $this->pos++;
    }

    /**
     * @param  array{type: string, value: mixed}  $token
     */
    private function isKeyword(array $token, string $keyword): bool
    {
        return $token['type'] === 'ident' && strtolower((string) $token['value']) === $keyword;
    }

    /**
     * @param  array{type: string, value: mixed}  $token
     */
    private function describe(array $token): string
    {
        return is_scalar($token['value']) ? (string) $token['value'] : $token['type'];
    }
}
