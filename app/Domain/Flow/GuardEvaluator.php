<?php

namespace App\Domain\Flow;

use Closure;
use Throwable;

/**
 * Safe evaluator for the declarative guard DSL (design 02 §3).
 *
 * Never uses eval(): expressions are tokenized and parsed by a restricted
 * recursive-descent parser. Any syntax error, unknown field/guard, throwing
 * resolver or non-boolean expression fails closed with an explicit reason.
 *
 * Context keys:
 *  - record: array<string, mixed> entity row; bare fields resolve here first
 *  - guards: array<string, bool|GuardResult|callable(array): mixed>
 *  - guard_resolver: callable(string $name, array $context): bool|GuardResult|null
 *  - current_user and other dotted roots: arrays/objects for path lookups
 *  - approved: bool (default fallback for approval_approved)
 *
 * The constructor may also inject a guard resolver used when a named guard is
 * not supplied in context.
 */
final class GuardEvaluator
{
    public const BUILTIN_GUARDS = [
        'not_frozen',
        'all_children_completed',
        'kit_complete',
        'no_active_downstream',
        'approval_approved',
        'has_attachment',
    ];

    private const MAX_LENGTH = 2000;

    private const MAX_TOKENS = 512;

    private const TOKEN_PATTERN = '/\G\s*(==|!=|>=|<=|>|<|\(|\)|,|\[|\]|\'[^\']*\'|"[^"]*"|-?[0-9]+(?:\.[0-9]+)?|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)/';

    private readonly ?Closure $guardResolver;

    public function __construct(?callable $guardResolver = null)
    {
        $this->guardResolver = $guardResolver === null ? null : Closure::fromCallable($guardResolver);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function evaluate(string $expression, array $context = []): bool
    {
        return $this->check($expression, $context)->allowed;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function check(string $expression, array $context = []): GuardResult
    {
        $trimmed = trim($expression);

        if ($trimmed === '') {
            return GuardResult::deny('empty_expression');
        }

        try {
            $tokens = $this->tokenize($trimmed);
            $resolver = $this->resolveResolver($context);
            $allowed = (new GuardExpressionParser($tokens, $context, $resolver))->parse();

            return $allowed ? GuardResult::allow() : GuardResult::deny('condition_false');
        } catch (GuardEvaluationException $exception) {
            return GuardResult::deny($exception->getMessage());
        } catch (Throwable $exception) {
            return GuardResult::deny('evaluation_error: '.$exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveResolver(array $context): ?Closure
    {
        $resolvers = [];

        if ($this->guardResolver !== null) {
            $resolvers[] = $this->guardResolver;
        }

        $contextResolver = $context['guard_resolver'] ?? null;

        if (is_callable($contextResolver)) {
            $resolvers[] = Closure::fromCallable($contextResolver);
        }

        if ($resolvers === []) {
            return null;
        }

        return static function (string $name, array $evalContext) use ($resolvers): mixed {
            foreach ($resolvers as $resolver) {
                $result = $resolver($name, $evalContext);

                if ($result !== null) {
                    return $result;
                }
            }

            return null;
        };
    }

    /**
     * @return list<array{type: string, value: mixed}>
     */
    private function tokenize(string $expression): array
    {
        if (strlen($expression) > self::MAX_LENGTH) {
            throw new GuardEvaluationException('Guard expression exceeds the maximum length.');
        }

        $tokens = [];
        $offset = 0;
        $length = strlen($expression);

        while ($offset < $length) {
            if (trim(substr($expression, $offset)) === '') {
                break;
            }

            if (preg_match(self::TOKEN_PATTERN, $expression, $matches, 0, $offset) !== 1) {
                throw new GuardEvaluationException('Unsupported syntax near offset '.$offset.'.');
            }

            if (count($tokens) >= self::MAX_TOKENS) {
                throw new GuardEvaluationException('Guard expression exceeds the maximum token count.');
            }

            $text = $matches[1];
            $offset += strlen($matches[0]);

            if ($text[0] === "'" || $text[0] === '"') {
                $tokens[] = ['type' => 'string', 'value' => substr($text, 1, -1)];

                continue;
            }

            if (in_array($text, ['==', '!=', '>=', '<=', '>', '<'], true)) {
                $tokens[] = ['type' => 'op', 'value' => $text];

                continue;
            }

            if (in_array($text, ['(', ')', ',', '[', ']'], true)) {
                $tokens[] = ['type' => $text, 'value' => $text];

                continue;
            }

            if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/', $text) === 1) {
                $tokens[] = [
                    'type' => 'number',
                    'value' => str_contains($text, '.') ? (float) $text : (int) $text,
                ];

                continue;
            }

            if (preg_match('/^select$|^insert$|^update$|^delete$|^drop$|^alter$|^create$|^truncate$|^grant$|^revoke$|^union$|^exec$|^execute$|^call$/', strtolower(explode('.', $text, 2)[0])) === 1) {
                throw new GuardEvaluationException("SQL keyword [{$text}] is not allowed.");
            }

            $tokens[] = ['type' => 'ident', 'value' => $text];
        }

        if ($tokens === []) {
            throw new GuardEvaluationException('empty_expression');
        }

        return $tokens;
    }
}
