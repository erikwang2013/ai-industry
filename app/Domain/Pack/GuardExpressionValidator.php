<?php

namespace App\Domain\Pack;

/**
 * Whitelist check for declarative guard/condition expressions.
 *
 * Allows field paths, literals, comparison/boolean operators, parentheses and
 * `in`/`is null` forms, plus named built-in guards. Function calls and SQL-like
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

        if (preg_match('/[A-Za-z_][A-Za-z0-9_]*\s*\(/', $trimmed) === 1) {
            return 'Function calls are not allowed in guard expressions.';
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F;`$\\\\{}\[\]#@%^&|~?:,]/', $trimmed) === 1
            || preg_match('/!(?!=)/', $trimmed) === 1) {
            return 'Guard expression contains disallowed characters.';
        }

        $remaining = $trimmed;
        $tokenPattern = '/^\s*(==|!=|>=|<=|>|<|=|\(|\)|\'[^\']*\'|"[^"]*"|-?[0-9]+(?:\.[0-9]+)?|[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)*)/';

        while (trim($remaining) !== '') {
            if (preg_match($tokenPattern, $remaining, $matches) !== 1) {
                return 'Guard expression contains unsupported syntax.';
            }

            $token = $matches[1];
            $remaining = substr($remaining, strlen($matches[0]));

            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $token) === 1
                && in_array(strtolower($token), self::SQL_WORDS, true)) {
                return "SQL keyword [{$token}] is not allowed in guard expressions.";
            }
        }

        return null;
    }
}
