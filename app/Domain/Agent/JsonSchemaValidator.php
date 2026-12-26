<?php

namespace App\Domain\Agent;

use DateTimeImmutable;

/**
 * Dependency-free JSON Schema subset validator used for agent output schemas
 * and the agent:eval gate. Supports: type (string or list), object/array/
 * string/number/integer/boolean/null, properties, required,
 * additionalProperties (bool or schema), items, enum, const, minimum, maximum,
 * exclusiveMinimum, exclusiveMaximum, minLength, maxLength, pattern, minItems,
 * maxItems and format (date, date-time, email, uri, url, uuid).
 */
final class JsonSchemaValidator
{
    private const TYPES = ['object', 'array', 'string', 'number', 'integer', 'boolean', 'null'];

    private const FORMATS = ['date', 'date-time', 'email', 'uri', 'url', 'uuid'];

    private const KNOWN_KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const',
        'minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum', 'minLength', 'maxLength',
        'pattern', 'minItems', 'maxItems', 'format', 'title', 'description', 'default',
        'examples', '$schema', '$id',
    ];

    /**
     * @param  array<string, mixed>  $schema
     * @return list<array{path: string, message: string}>
     */
    public function validate(mixed $data, array $schema): array
    {
        $errors = [];
        $this->validateValue($data, $schema, '$', $errors);

        return $errors;
    }

    /**
     * Structural legality check of the schema document itself.
     *
     * @return list<string>
     */
    public function validateSchema(mixed $schema): array
    {
        $errors = [];
        $this->validateSchemaNode($schema, '$', $errors);

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateValue(mixed $data, array $schema, string $path, array &$errors): void
    {
        if (array_key_exists('const', $schema) && ! $this->equals($data, $schema['const'])) {
            $errors[] = ['path' => $path, 'message' => 'must equal the const value'];

            return;
        }

        if (array_key_exists('enum', $schema) && is_array($schema['enum'])) {
            $matched = false;

            foreach ($schema['enum'] as $candidate) {
                if ($this->equals($data, $candidate)) {
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                $errors[] = ['path' => $path, 'message' => 'must be one of the allowed enum values'];

                return;
            }
        }

        if (array_key_exists('type', $schema) && ! $this->matchesType($data, $schema['type'])) {
            $errors[] = ['path' => $path, 'message' => 'must be of type '.$this->typeLabel($schema['type'])];

            return;
        }

        if (is_string($data)) {
            $this->validateString($data, $schema, $path, $errors);
        } elseif (is_int($data) || is_float($data)) {
            $this->validateNumber($data, $schema, $path, $errors);
        } elseif (is_array($data)) {
            if ($this->treatAsObject($data, $schema)) {
                $this->validateObject($data, $schema, $path, $errors);
            } else {
                $this->validateArray($data, $schema, $path, $errors);
            }
        }
    }

    /**
     * PHP decodes both JSON {} and [] to an empty array, so an empty value is
     * disambiguated by the schema's declared type/properties.
     *
     * @param  array<mixed>  $data
     * @param  array<string, mixed>  $schema
     */
    private function treatAsObject(array $data, array $schema): bool
    {
        if ($data !== []) {
            return ! array_is_list($data);
        }

        $type = $schema['type'] ?? null;
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);

        if (in_array('object', $types, true) && ! in_array('array', $types, true)) {
            return true;
        }

        if (in_array('array', $types, true) && ! in_array('object', $types, true)) {
            return false;
        }

        return array_key_exists('properties', $schema) || array_key_exists('required', $schema);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateString(string $data, array $schema, string $path, array &$errors): void
    {
        $length = mb_strlen($data);

        if (is_int($schema['minLength'] ?? null) && $length < $schema['minLength']) {
            $errors[] = ['path' => $path, 'message' => "must be at least {$schema['minLength']} characters"];
        }

        if (is_int($schema['maxLength'] ?? null) && $length > $schema['maxLength']) {
            $errors[] = ['path' => $path, 'message' => "must be at most {$schema['maxLength']} characters"];
        }

        if (is_string($schema['pattern'] ?? null) && ! $this->patternMatches($schema['pattern'], $data)) {
            $errors[] = ['path' => $path, 'message' => 'must match the required pattern'];
        }

        if (is_string($schema['format'] ?? null) && ! $this->formatMatches($schema['format'], $data)) {
            $errors[] = ['path' => $path, 'message' => "must be a valid {$schema['format']}"];
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateNumber(int|float $data, array $schema, string $path, array &$errors): void
    {
        if (is_float($data) && ! is_finite($data)) {
            $errors[] = ['path' => $path, 'message' => 'must be a finite number'];

            return;
        }

        if (is_numeric($schema['minimum'] ?? null) && $data < $schema['minimum']) {
            $errors[] = ['path' => $path, 'message' => "must be >= {$schema['minimum']}"];
        }

        if (is_numeric($schema['maximum'] ?? null) && $data > $schema['maximum']) {
            $errors[] = ['path' => $path, 'message' => "must be <= {$schema['maximum']}"];
        }

        if (is_numeric($schema['exclusiveMinimum'] ?? null) && $data <= $schema['exclusiveMinimum']) {
            $errors[] = ['path' => $path, 'message' => "must be > {$schema['exclusiveMinimum']}"];
        }

        if (is_numeric($schema['exclusiveMaximum'] ?? null) && $data >= $schema['exclusiveMaximum']) {
            $errors[] = ['path' => $path, 'message' => "must be < {$schema['exclusiveMaximum']}"];
        }
    }

    /**
     * @param  list<mixed>  $data
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateArray(array $data, array $schema, string $path, array &$errors): void
    {
        $count = count($data);

        if (is_int($schema['minItems'] ?? null) && $count < $schema['minItems']) {
            $errors[] = ['path' => $path, 'message' => "must contain at least {$schema['minItems']} items"];
        }

        if (is_int($schema['maxItems'] ?? null) && $count > $schema['maxItems']) {
            $errors[] = ['path' => $path, 'message' => "must contain at most {$schema['maxItems']} items"];
        }

        $items = $schema['items'] ?? null;

        if (is_array($items) && ! array_is_list($items)) {
            /** @var array<string, mixed> $itemsSchema */
            $itemsSchema = $items;

            foreach ($data as $index => $item) {
                $this->validateValue($item, $itemsSchema, "{$path}[{$index}]", $errors);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $schema
     * @param  list<array{path: string, message: string}>  $errors
     */
    private function validateObject(array $data, array $schema, string $path, array &$errors): void
    {
        $required = $schema['required'] ?? [];

        if (is_array($required)) {
            foreach ($required as $field) {
                if (is_string($field) && ! array_key_exists($field, $data)) {
                    $errors[] = ['path' => $this->childPath($path, $field), 'message' => 'is required'];
                }
            }
        }

        $properties = $schema['properties'] ?? [];
        $properties = is_array($properties) ? $properties : [];
        $additional = $schema['additionalProperties'] ?? true;

        foreach ($data as $key => $value) {
            $key = (string) $key;
            $childPath = $this->childPath($path, $key);

            if (array_key_exists($key, $properties) && is_array($properties[$key]) && ! array_is_list($properties[$key])) {
                /** @var array<string, mixed> $propertySchema */
                $propertySchema = $properties[$key];
                $this->validateValue($value, $propertySchema, $childPath, $errors);

                continue;
            }

            if ($additional === false) {
                $errors[] = ['path' => $childPath, 'message' => 'is not allowed by the schema'];
            } elseif (is_array($additional) && ! array_is_list($additional)) {
                /** @var array<string, mixed> $additionalSchema */
                $additionalSchema = $additional;
                $this->validateValue($value, $additionalSchema, $childPath, $errors);
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateSchemaNode(mixed $schema, string $path, array &$errors): void
    {
        if (! is_array($schema)) {
            $errors[] = "{$path}: schema must be an object";

            return;
        }

        if ($schema !== [] && array_is_list($schema)) {
            $errors[] = "{$path}: schema must be an object";

            return;
        }

        /** @var array<string, mixed> $node */
        $node = $schema;

        foreach (array_keys($node) as $keyword) {
            if (! in_array($keyword, self::KNOWN_KEYWORDS, true)) {
                $errors[] = "{$path}: unsupported schema keyword [{$keyword}]";
            }
        }

        if (array_key_exists('type', $node)) {
            $type = $node['type'];
            $types = is_string($type) ? [$type] : $type;

            if (! is_array($types) || $types === [] || ! array_is_list($types)) {
                $errors[] = "{$path}.type: must be a type name or a non-empty list of type names";
            } else {
                foreach ($types as $entry) {
                    if (! is_string($entry) || ! in_array($entry, self::TYPES, true)) {
                        $errors[] = "{$path}.type: unsupported type";
                    }
                }
            }
        }

        if (array_key_exists('properties', $node)) {
            $properties = $node['properties'];

            if (! is_array($properties) || ($properties !== [] && array_is_list($properties))) {
                $errors[] = "{$path}.properties: must be an object";
            } else {
                foreach ($properties as $name => $child) {
                    $this->validateSchemaNode($child, "{$path}.properties.{$name}", $errors);
                }
            }
        }

        if (array_key_exists('required', $node)) {
            $required = $node['required'];

            if (! is_array($required) || ! array_is_list($required)) {
                $errors[] = "{$path}.required: must be a list of property names";
            } else {
                foreach ($required as $field) {
                    if (! is_string($field) || $field === '') {
                        $errors[] = "{$path}.required: property names must be non-empty strings";
                    }
                }
            }
        }

        if (array_key_exists('additionalProperties', $node)) {
            $additional = $node['additionalProperties'];

            if (is_bool($additional)) {
                // ok
            } elseif (is_array($additional) && ($additional === [] || ! array_is_list($additional))) {
                $this->validateSchemaNode($additional, "{$path}.additionalProperties", $errors);
            } else {
                $errors[] = "{$path}.additionalProperties: must be a boolean or a schema object";
            }
        }

        if (array_key_exists('items', $node)) {
            $items = $node['items'];

            if (! is_array($items) || ($items !== [] && array_is_list($items))) {
                $errors[] = "{$path}.items: must be a schema object";
            } else {
                $this->validateSchemaNode($items, "{$path}.items", $errors);
            }
        }

        if (array_key_exists('enum', $node)) {
            $enum = $node['enum'];

            if (! is_array($enum) || ! array_is_list($enum) || $enum === []) {
                $errors[] = "{$path}.enum: must be a non-empty list";
            }
        }

        foreach (['minimum', 'maximum', 'exclusiveMinimum', 'exclusiveMaximum'] as $keyword) {
            if (array_key_exists($keyword, $node) && ! is_int($node[$keyword]) && ! is_float($node[$keyword])) {
                $errors[] = "{$path}.{$keyword}: must be a number";
            }
        }

        foreach (['minLength', 'maxLength', 'minItems', 'maxItems'] as $keyword) {
            if (array_key_exists($keyword, $node)
                && (! is_int($node[$keyword]) || $node[$keyword] < 0)) {
                $errors[] = "{$path}.{$keyword}: must be a non-negative integer";
            }
        }

        if (array_key_exists('pattern', $node)) {
            $pattern = $node['pattern'];

            if (! is_string($pattern) || ! $this->isValidPattern($pattern)) {
                $errors[] = "{$path}.pattern: must be a valid regular expression";
            }
        }

        if (array_key_exists('format', $node)
            && (! is_string($node['format']) || ! in_array($node['format'], self::FORMATS, true))) {
            $errors[] = "{$path}.format: must be one of: ".implode(', ', self::FORMATS);
        }
    }

    private function matchesType(mixed $data, mixed $type): bool
    {
        $types = is_string($type) ? [$type] : (is_array($type) ? $type : []);

        foreach ($types as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $ok = match ($candidate) {
                'object' => is_array($data) && ($data === [] || ! array_is_list($data)),
                'array' => is_array($data) && array_is_list($data),
                'string' => is_string($data),
                'integer' => is_int($data),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => false,
            };

            if ($ok) {
                return true;
            }
        }

        return false;
    }

    private function typeLabel(mixed $type): string
    {
        if (is_array($type)) {
            $names = [];

            foreach ($type as $entry) {
                if (is_string($entry)) {
                    $names[] = $entry;
                }
            }

            return implode('|', $names);
        }

        return is_string($type) ? $type : 'unknown';
    }

    private function equals(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (count($a) !== count($b)) {
                return false;
            }

            if (array_is_list($a) && array_is_list($b)) {
                foreach ($a as $index => $item) {
                    if (! $this->equals($item, $b[$index] ?? null)) {
                        return false;
                    }
                }

                return true;
            }

            foreach ($a as $key => $item) {
                if (! array_key_exists($key, $b) || ! $this->equals($item, $b[$key])) {
                    return false;
                }
            }

            return true;
        }

        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private function patternMatches(string $pattern, string $value): bool
    {
        $regex = '~'.str_replace('~', '\\~', $pattern).'~u';
        $result = @preg_match($regex, $value);

        return $result === 1;
    }

    private function isValidPattern(string $pattern): bool
    {
        $regex = '~'.str_replace('~', '\\~', $pattern).'~u';

        return @preg_match($regex, '') !== false;
    }

    private function formatMatches(string $format, string $value): bool
    {
        return match ($format) {
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1
                && checkdate((int) $m[2], (int) $m[3], (int) $m[1]),
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1
                && $this->parseDateTime($value),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'uri', 'url' => $this->isHttpUrl($value),
            'uuid' => preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) === 1,
            default => false,
        };
    }

    private function parseDateTime(string $value): bool
    {
        try {
            new DateTimeImmutable($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function isHttpUrl(string $value): bool
    {
        $parts = parse_url($value);

        return is_array($parts)
            && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && is_string($parts['host'] ?? null)
            && $parts['host'] !== '';
    }

    private function childPath(string $path, string $key): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
            return "{$path}.{$key}";
        }

        return $path."['".str_replace(['\\', "'"], ['\\\\', "\\'"], $key)."']";
    }
}
