<?php

namespace App\Domain\Automation;

/**
 * Safe ${path.to.value} substitution for action parameters. A string that is
 * exactly one placeholder keeps the resolved value's PHP type; embedded
 * placeholders are stringified. Unknown paths fail the action instead of
 * silently rendering an empty string.
 */
final class AutomationTemplate
{
    private const PLACEHOLDER_PATTERN = '/\$\{([A-Za-z_][A-Za-z0-9_.]*)\}/';

    /**
     * @param  array<string, mixed>  $context
     */
    public static function render(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            $rendered = [];

            foreach ($value as $key => $item) {
                $rendered[$key] = self::render($item, $context);
            }

            return $rendered;
        }

        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^\$\{([A-Za-z_][A-Za-z0-9_.]*)\}$/', $value, $matches) === 1) {
            return self::resolve($matches[1], $context);
        }

        $result = preg_replace_callback(self::PLACEHOLDER_PATTERN, static function (array $matches) use ($context): string {
            $resolved = self::resolve($matches[1], $context);

            if (is_bool($resolved)) {
                return $resolved ? 'true' : 'false';
            }

            if (is_scalar($resolved)) {
                return (string) $resolved;
            }

            if ($resolved === null) {
                return '';
            }

            $encoded = json_encode($resolved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) ? $encoded : '';
        }, $value);

        return is_string($result) ? $result : $value;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function resolve(string $path, array $context): mixed
    {
        $segments = explode('.', $path);
        $root = array_shift($segments);

        if (! array_key_exists($root, $context)) {
            throw AutomationException::failed(AutomationException::INVALID_TEMPLATE, "Unknown template variable [{$path}].");
        }

        $current = $context[$root];

        foreach ($segments as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];

                continue;
            }

            if (is_object($current) && (property_exists($current, $segment) || isset($current->{$segment}))) {
                $current = $current->{$segment};

                continue;
            }

            throw AutomationException::failed(AutomationException::INVALID_TEMPLATE, "Unknown template variable [{$path}].");
        }

        return $current;
    }
}
