<?php

namespace App\Domain\Notification;

use App\Models\NotificationTemplate;

/**
 * Renders B8 templates with a single-pass `{{var}}` substitution only; no PHP,
 * Blade or expression evaluation is ever performed. Output is plain text /
 * limited markdown (HTML tags and script/style blocks are stripped) and is
 * trimmed to the per-channel limits.
 */
class TemplateRenderer
{
    public const PLACEHOLDER_PATTERN = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/';

    /**
     * @param  array<string, mixed>  $vars
     * @return array{title: string, body: string, data: array<string, string>}
     *
     * @throws NotificationRenderException
     */
    public function render(NotificationTemplate $template, array $vars = [], ?string $channel = null): array
    {
        $channel = $channel ?? $template->channel;
        $schema = $this->normalizeSchema($template->variables_schema);
        $missing = [];
        $data = [];

        foreach ($schema as $name => $definition) {
            $required = ($definition['required'] ?? false) === true;

            if (array_key_exists($name, $vars) && $vars[$name] !== null) {
                $data[$name] = $this->stringify($vars[$name]);
            } elseif (array_key_exists('default', $definition)) {
                $data[$name] = $this->stringify($definition['default']);
            } elseif ($required) {
                $missing[] = $name;
            } else {
                $data[$name] = '';
            }
        }

        foreach (self::placeholders($template->title_template) as $name) {
            if (! array_key_exists($name, $data) && (! array_key_exists($name, $vars) || $vars[$name] === null)) {
                $missing[] = $name;
            }
        }

        foreach (self::placeholders($template->body_template) as $name) {
            if (! array_key_exists($name, $data) && (! array_key_exists($name, $vars) || $vars[$name] === null)) {
                $missing[] = $name;
            }
        }

        $missing = array_values(array_unique($missing));

        if ($missing !== []) {
            sort($missing);

            throw new NotificationRenderException(
                'TEMPLATE_VARIABLE_MISSING',
                'Missing required template variables: '.implode(', ', $missing),
                422,
                ['variables' => $missing],
            );
        }

        foreach ($vars as $name => $value) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1
                && ! array_key_exists($name, $data) && $value !== null) {
                $data[$name] = $this->stringify($value);
            }
        }

        $title = $this->sanitize($this->replace($template->title_template, $data));
        $body = $this->sanitize($this->replace($template->body_template, $data));

        $limits = $this->limits($channel);
        $title = $this->trimTo(trim($title), $limits['title']);
        $body = $this->trimTo(trim($body), $limits['body']);

        if ($channel === 'sms') {
            $link = $data['url'] ?? $data['link'] ?? '';

            if ($link !== '' && ! str_contains($body, $link)) {
                $body = $body === '' ? $link : $body.' '.$link;
            }
        }

        return ['title' => $title, 'body' => $body, 'data' => $data];
    }

    /**
     * @return list<string>
     */
    public static function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function normalizeSchema(mixed $schema): array
    {
        if (! is_array($schema)) {
            return [];
        }

        $normalized = [];

        foreach ($schema as $name => $definition) {
            if (is_string($name) && is_array($definition)) {
                /** @var array<string, mixed> $definition */
                $normalized[$name] = $definition;
            }
        }

        return $normalized;
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return $encoded === false ? '' : $encoded;
        }

        return '';
    }

    /**
     * Strip script/style blocks and any HTML tags so values never render as HTML.
     */
    private function sanitize(string $template): string
    {
        $clean = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $template);
        $clean = strip_tags($clean);
        $clean = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $clean);

        return $clean;
    }

    /**
     * @param  array<string, string>  $data
     */
    private function replace(string $template, array $data): string
    {
        $result = preg_replace_callback(
            self::PLACEHOLDER_PATTERN,
            static fn (array $matches): string => $data[$matches[1]] ?? '',
            $template,
        );

        return $result ?? '';
    }

    /**
     * @return array{title: int, body: int}
     */
    private function limits(string $channel): array
    {
        /** @var array<string, array{title: int, body: int}> $configured */
        $configured = config('notification.template_limits', []);
        $defaults = ['title' => 255, 'body' => 10000];
        $limits = $configured[$channel] ?? $defaults;

        return [
            'title' => max(1, (int) $limits['title']),
            'body' => max(1, (int) $limits['body']),
        ];
    }

    private function trimTo(string $value, int $limit): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, max(1, $limit - 1)).'…';
    }
}
