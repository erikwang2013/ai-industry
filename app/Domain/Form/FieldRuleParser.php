<?php

namespace App\Domain\Form;

/**
 * Normalizes form rule declarations: pipe strings ("required|max:128|regex:/^[A-Z]+$/i"),
 * lists of tokens or structured maps ({"required": true, "in": ["a", "b"]}).
 */
final class FieldRuleParser
{
    /**
     * @return list<string>
     */
    public static function normalizeList(mixed $rules): array
    {
        if ($rules === null) {
            return [];
        }

        if (is_string($rules)) {
            return self::split($rules);
        }

        if (! is_array($rules)) {
            return [];
        }

        if (array_is_list($rules)) {
            $tokens = [];

            foreach ($rules as $item) {
                foreach (self::normalizeList($item) as $token) {
                    $tokens[] = $token;
                }
            }

            return $tokens;
        }

        $tokens = [];

        foreach ($rules as $name => $value) {
            $name = trim((string) $name);

            if ($name === '' || $value === false || $value === null) {
                continue;
            }

            if ($value === true) {
                $tokens[] = $name;

                continue;
            }

            if (is_array($value)) {
                $tokens[] = $name.':'.implode(',', self::flattenScalars($value));

                continue;
            }

            if (is_scalar($value)) {
                $tokens[] = $name.':'.(string) $value;
            }
        }

        return $tokens;
    }

    /**
     * Split a pipe rule string while keeping regex pipes (and the `regex:`
     * payload) intact.
     *
     * @return list<string>
     */
    public static function split(string $rules): array
    {
        $tokens = [];
        $length = strlen($rules);
        $start = 0;
        $inRegex = false;
        $inClass = false;
        $inFlags = false;
        $delimiter = '';

        for ($i = 0; $i < $length; $i++) {
            $char = $rules[$i];

            if ($inRegex) {
                if ($char === '\\') {
                    $i++;

                    continue;
                }

                if ($char === '[') {
                    $inClass = true;

                    continue;
                }

                if ($char === ']') {
                    $inClass = false;

                    continue;
                }

                if (! $inClass && $char === $delimiter) {
                    $inRegex = false;
                    $inFlags = true;
                }

                continue;
            }

            if ($inFlags) {
                if (ctype_alpha($char)) {
                    continue;
                }

                $inFlags = false;

                if ($char === '|') {
                    self::push($tokens, substr($rules, $start, $i - $start));
                    $start = $i + 1;

                    continue;
                }
            }

            if ($char === '|') {
                self::push($tokens, substr($rules, $start, $i - $start));
                $start = $i + 1;

                continue;
            }

            if ($char === ':' && $i + 1 < $length) {
                $prefix = trim(substr($rules, $start, $i - $start));

                if (strtolower($prefix) === 'regex') {
                    $delimiter = $rules[$i + 1];
                    $inRegex = true;
                    $inClass = false;
                    $i++;
                }
            }
        }

        self::push($tokens, substr($rules, $start));

        return $tokens;
    }

    /**
     * @return array{name: string, params: list<string>, raw: string}
     */
    public static function parseToken(string $token): array
    {
        $token = trim($token);
        $position = strpos($token, ':');

        if ($position === false) {
            return ['name' => strtolower($token), 'params' => [], 'raw' => $token];
        }

        $name = strtolower(trim(substr($token, 0, $position)));
        $parameter = substr($token, $position + 1);

        if ($name === 'regex') {
            return ['name' => $name, 'params' => [$parameter], 'raw' => $token];
        }

        return [
            'name' => $name,
            'params' => array_map('trim', explode(',', $parameter)),
            'raw' => $token,
        ];
    }

    /**
     * @param  list<string>  $tokens
     */
    public static function hasRule(array $tokens, string $name): bool
    {
        foreach ($tokens as $token) {
            if (self::parseToken($token)['name'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function flattenScalars(array $values): array
    {
        $flat = [];

        foreach ($values as $value) {
            if (is_array($value)) {
                foreach (self::flattenScalars($value) as $nested) {
                    $flat[] = $nested;
                }
            } elseif (is_scalar($value)) {
                $flat[] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * @param  list<string>  $tokens
     */
    private static function push(array &$tokens, string $token): void
    {
        $token = trim($token);

        if ($token !== '') {
            $tokens[] = $token;
        }
    }
}
