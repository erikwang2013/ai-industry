<?php

namespace App\Domain\Notification;

class TemplateValidator
{
    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/';

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws NotificationException
     */
    public function validate(array $data, bool $creating): array
    {
        $errors = [];
        $normalized = $data;

        if ($creating || array_key_exists('template_code', $data)) {
            $code = $data['template_code'] ?? null;

            if (! is_string($code) || preg_match(self::CODE_PATTERN, $code) !== 1) {
                $errors['template_code'][] = 'template_code must be 1..64 letters, digits, _, . or -.';
            }
        }

        if ($creating || array_key_exists('channel', $data)) {
            $channel = $data['channel'] ?? null;

            if (! is_string($channel) || ! in_array($channel, TemplateService::CHANNELS, true)) {
                $errors['channel'][] = 'channel must be one of: '.implode(', ', TemplateService::CHANNELS).'.';
            }
        }

        if ($creating || array_key_exists('title_template', $data)) {
            $title = $data['title_template'] ?? null;

            if (! is_string($title) || trim($title) === '') {
                $errors['title_template'][] = 'title_template must not be empty.';
            } elseif (mb_strlen(trim($title)) > 255) {
                $errors['title_template'][] = 'title_template must not exceed 255 characters.';
            } else {
                $normalized['title_template'] = trim($title);
            }
        }

        if ($creating || array_key_exists('body_template', $data)) {
            $body = $data['body_template'] ?? null;

            if (! is_string($body) || trim($body) === '') {
                $errors['body_template'][] = 'body_template must not be empty.';
            } else {
                $normalized['body_template'] = trim($body);
            }
        }

        if ($creating || array_key_exists('variables_schema', $data)) {
            $schema = array_key_exists('variables_schema', $data) ? $data['variables_schema'] : [];
            $schemaErrors = $this->validateSchema($schema);

            if ($schemaErrors !== []) {
                $errors = array_merge($errors, $schemaErrors);
            } else {
                /** @var array<string, array<string, mixed>> $schema */
                $normalized['variables_schema'] = $schema;
            }
        }

        if (array_key_exists('pack_id', $data) && $data['pack_id'] !== null) {
            if (! is_string($data['pack_id']) || mb_strlen($data['pack_id']) > 32) {
                $errors['pack_id'][] = 'pack_id must be at most 32 characters.';
            }
        }

        if (array_key_exists('enabled', $data) && ! is_bool($data['enabled'])) {
            $errors['enabled'][] = 'enabled must be a boolean.';
        }

        if (isset($normalized['title_template']) && is_string($normalized['title_template'])) {
            $this->assertPlaceholderSyntax($normalized['title_template'], 'title_template', $errors);
        }

        if (isset($normalized['body_template']) && is_string($normalized['body_template'])) {
            $this->assertPlaceholderSyntax($normalized['body_template'], 'body_template', $errors);
        }

        if ($errors !== []) {
            throw new NotificationException('VALIDATION_FAILED', 'Template validation failed.', 422, $errors);
        }

        return $normalized;
    }

    /**
     * @return array<string, list<string>>
     */
    private function validateSchema(mixed $schema): array
    {
        if (! is_array($schema)) {
            return ['variables_schema' => ['variables_schema must be an object keyed by variable name.']];
        }

        if ($schema !== [] && array_is_list($schema)) {
            return ['variables_schema' => ['variables_schema must be an object keyed by variable name.']];
        }

        $errors = [];
        $allowedExtra = ['label', 'max_length', 'default', 'description'];

        foreach ($schema as $name => $definition) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $name) !== 1) {
                $errors['variables_schema'][] = 'Variable names must match ^[A-Za-z_][A-Za-z0-9_]{0,63}$.';

                continue;
            }

            if (! is_array($definition) || array_is_list($definition)) {
                $errors["variables_schema.{$name}"][] = 'Variable definition must be an object with type and required.';

                continue;
            }

            $type = $definition['type'] ?? null;

            if (! is_string($type) || ! in_array($type, TemplateService::VARIABLE_TYPES, true)) {
                $errors["variables_schema.{$name}.type"][] = 'type must be one of: '.implode(', ', TemplateService::VARIABLE_TYPES).'.';
            }

            if (! array_key_exists('required', $definition) || ! is_bool($definition['required'])) {
                $errors["variables_schema.{$name}.required"][] = 'required must be a boolean.';
            }

            foreach (array_keys($definition) as $key) {
                if (! in_array($key, array_merge(['type', 'required'], $allowedExtra), true)) {
                    $errors["variables_schema.{$name}"][] = "Unknown variable field [{$key}].";
                }
            }

            if (array_key_exists('max_length', $definition)
                && (! is_int($definition['max_length']) || $definition['max_length'] < 1)) {
                $errors["variables_schema.{$name}.max_length"][] = 'max_length must be a positive integer.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function assertPlaceholderSyntax(string $text, string $field, array &$errors): void
    {
        preg_match_all('/\{\{(.*?)\}\}/s', $text, $matches);

        foreach ($matches[1] as $inner) {
            if (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_]*\s*$/', $inner) !== 1) {
                $errors[$field][] = 'Invalid template placeholder; only {{variable_name}} is supported.';

                return;
            }
        }
    }
}
