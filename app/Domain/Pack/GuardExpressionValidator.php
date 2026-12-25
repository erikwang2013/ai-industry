<?php

namespace App\Domain\Pack;

/**
 * Whitelist check for declarative guard/condition expressions.
 *
 * Allows field paths, literals, comparison/boolean operators, parentheses,
 * `in (...)` lists of quoted literals, `is null` forms, plus named built-in guards. Function calls and SQL-like
 * keywords are rejected; expressions are never evaluated here.
 */
final class GuardExpressionValidator
{
    private const SQL_WORDS = [
        'select', 'insert', 'update', 'delete', 'drop', 'alter', 'create',
        'truncate', 'grant', 'revoke', 'union', 'exec', 'execute', 'call',
    ];

    /**
     * @param  list<string>  $builtinGuards
     * @return string|null error message, or null when valid
     */
    public static function validate(string $expression, array $builtinGuards): ?string
    {
        $trimmed = trim($expression);

        if ($trimmed === '') {
            return 'Guard expression must not be empty.';
        }

        if (preg_match('/^[a-z][a-z0-9_]{1,62}$/', $trimmed) === 1) {
            return in_array($trimmed, $builtinGuards, true)
                ? null
                : "Unknown named guard [{$trimmed}].";
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F;`$\\\\{}\[\]#@%^&|~?:]/', $trimmed) === 1
            || preg_match('/!(?!=)/', $trimmed) === 1
            || str_contains($trimmed, '--')
            || str_contains($trimmed, '/*')
            || str_contains($trimmed, '*/')) {
            return 'Guard expression contains disallowed characters.';
        }

        $remaining = $trimmed;
        $tokens = [];
        $tokenPattern = '/^\s*(==|!=|>=|<=|>|<|=|\(|\)|,|\'[^\']*\'|"[^"]*"|-?[0-9]+(?:\.[0-9]+)?|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)/';

        while (trim($remaining) !== '') {
            if (preg_match($tokenPattern, $remaining, $matches) !== 1) {
                return 'Guard expression contains unsupported syntax.';
            }

            $tokens[] = $matches[1];
            $remaining = substr($remaining, strlen($matches[0]));
        }

        $depth = 0;
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];

            if ($token === '(') {
                $depth++;

                continue;
            }

            if ($token === ')') {
                if (--$depth < 0) {
                    return 'Guard expression has unbalanced parentheses.';
                }

                continue;
            }

            if ($token === ',') {
                return 'Guard expression contains a misplaced comma.';
            }

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*$/', $token) !== 1) {
                continue;
            }

            $lower = strtolower($token);
            $first = explode('.', $lower, 2)[0];

            if (in_array($first, self::SQL_WORDS, true)) {
                return "SQL keyword [{$token}] is not allowed in guard expressions.";
            }

            if ($lower === 'in') {
                if (($tokens[$i + 1] ?? null) !== '(') {
                    return 'Guard IN must be followed by a parenthesized list of quoted literals.';
                }

                $j = $i + 2;
                $items = 0;
                $expectItem = true;

                while ($j < $count && $tokens[$j] !== ')') {
                    if ($expectItem) {
                        if (! self::isStringLiteral($tokens[$j])) {
                            return 'Guard IN list accepts only quoted string literals separated by commas.';
                        }

                        $items++;
                        $expectItem = false;
                    } else {
                        if ($tokens[$j] !== ',') {
                            return 'Guard IN list accepts only quoted string literals separated by commas.';
                        }

                        $expectItem = true;
                    }

                    $j++;
                }

                if ($j >= $count || $items === 0 || $expectItem) {
                    return 'Guard IN list must be a non-empty list of quoted literals.';
                }

                $i = $j;

                continue;
            }

            if (($tokens[$i + 1] ?? null) === '(') {
                return 'Function calls are not allowed in guard expressions.';
            }
        }

        if ($depth !== 0) {
            return 'Guard expression has unbalanced parentheses.';
        }

        return null;
    }

    private static function isStringLiteral(string $token): bool
    {
        return preg_match('/^\'[^\']*\'$/', $token) === 1
            || preg_match('/^"[^"]*"$/', $token) === 1;
    }
}
