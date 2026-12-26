<?php

namespace App\Domain\Config;

use App\Domain\Ops\TenantUsageService;
use JsonException;

/**
 * Structural validation for B14 config values, keyed by category prefix:
 * coding.*, approval.route.*, threshold.*, attachment.*, retention.*, notification.*, llm.*.
 */
final class ConfigValidator
{
    private const CODING_CHECKSUMS = ['none', 'mod7', 'mod9', 'mod10', 'mod11', 'mod97', 'luhn', 'iso7064'];

    private const RESET_PERIODS = ['none', 'never', 'day', 'daily', 'month', 'monthly', 'year', 'yearly'];

    private const DEDUPE_POLICIES = ['reject', 'warn', 'reuse'];

    private const APPROVER_REF_PATTERN = '/^(role|user|group|dept|position):[A-Za-z0-9_.-]{1,64}$/';

    private const EXTENSION_PATTERN = '/^[a-z0-9]{1,10}$/';

    private const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'exe', 'dll', 'bat', 'cmd', 'sh', 'bash', 'com', 'scr',
        'js', 'mjs', 'jsp', 'asp', 'aspx', 'cgi', 'pl', 'py',
    ];

    /**
     * @throws ConfigValidationException
     */
    public function validate(string $key, mixed $value): void
    {
        if ($key === '' || strlen($key) > 128) {
            $this->fail($key === '' ? '(empty)' : $key, 'Config key must be 1..128 characters.');
        }

        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', $key) !== 1) {
            $this->fail($key, 'Config key must be lowercase dot-separated segments (e.g. threshold.purchase_remind_days).');
        }

        if (str_starts_with($key, 'coding.')) {
            $this->validateCoding($key, $value);

            return;
        }

        if (str_starts_with($key, 'approval.route.')) {
            $this->validateApprovalRoute($key, $value);

            return;
        }

        if (str_starts_with($key, 'threshold.')) {
            $this->validateThreshold($key, $value);

            return;
        }

        if (str_starts_with($key, 'attachment.')) {
            $this->validateAttachment($key, $value);

            return;
        }

        if (str_starts_with($key, 'retention.')) {
            $this->validateRetention($key, $value);

            return;
        }

        if (str_starts_with($key, 'notification.')) {
            $this->validateNotification($key, $value);

            return;
        }

        if (str_starts_with($key, 'llm.')) {
            (new LlmConfigValidator)->validate($key, $value);

            return;
        }

        if (str_starts_with($key, 'agent.')) {
            (new AgentConfigValidator)->validate($key, $value);

            return;
        }

        if (str_starts_with($key, 'feature.')) {
            (new FeatureFlagValidator)->validate($key, $value);

            return;
        }

        if (str_starts_with($key, 'quota.')) {
            $this->validateQuota($key, $value);

            return;
        }

        if (str_starts_with($key, 'security.')) {
            $this->validateSecurity($key, $value);

            return;
        }

        $this->fail(
            $key,
            'Unknown config key prefix; allowed prefixes: coding., approval.route., threshold., attachment., retention., notification., llm., agent., feature., quota., security.',
        );
    }

    private function validateCoding(string $key, mixed $value): void
    {
        if (! is_array($value) || array_is_list($value)) {
            $this->fail($key, 'Coding rule must be an object.');
        }

        /** @var array<string, mixed> $rule */
        $rule = $value;
        $allowed = ['key', 'prefix', 'date_format', 'sequence_length', 'checksum', 'reset_period', 'dedupe'];

        foreach (array_keys($rule) as $field) {
            if (! in_array($field, $allowed, true)) {
                $this->fail($key, "Unknown coding field [{$field}]. Allowed: ".implode(', ', $allowed).'.');
            }
        }

        // reset_period/checksum/dedupe are optional in pack manifests (PackManifestValidator), so
        // B14 coding.* accepts the same shape and only validates them when present.
        foreach (['prefix', 'sequence_length'] as $required) {
            if (! array_key_exists($required, $rule)) {
                $this->fail($key, "Missing required coding field [{$required}].");
            }
        }

        if (array_key_exists('key', $rule)
            && (! is_string($rule['key']) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $rule['key']) !== 1)) {
            $this->fail($key, 'Coding rule key must match ^[a-z][a-z0-9_]{0,63}$.');
        }

        if (! is_string($rule['prefix']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,15}$/', $rule['prefix']) !== 1) {
            $this->fail($key, 'prefix must be 1..16 safe alphanumeric characters (letters, digits, _ or -).');
        }

        if (! is_int($rule['sequence_length']) || $rule['sequence_length'] < 1 || $rule['sequence_length'] > 12) {
            $this->fail($key, 'sequence_length must be an integer between 1 and 12.');
        }

        if (array_key_exists('reset_period', $rule)
            && (! is_string($rule['reset_period']) || ! in_array($rule['reset_period'], self::RESET_PERIODS, true))) {
            $this->fail($key, 'reset_period must be one of: '.implode(', ', self::RESET_PERIODS).'.');
        }

        if (array_key_exists('checksum', $rule)
            && (! is_string($rule['checksum']) || ! in_array($rule['checksum'], self::CODING_CHECKSUMS, true))) {
            $this->fail($key, 'checksum must be one of: '.implode(', ', self::CODING_CHECKSUMS).'.');
        }

        if (array_key_exists('dedupe', $rule)
            && (! is_string($rule['dedupe']) || ! in_array($rule['dedupe'], self::DEDUPE_POLICIES, true))) {
            $this->fail($key, 'dedupe must be one of: '.implode(', ', self::DEDUPE_POLICIES).'.');
        }

        if (array_key_exists('date_format', $rule)
            && (! is_string($rule['date_format'])
                || strlen($rule['date_format']) > 32
                || preg_match('/^[A-Za-z0-9_.:\/-]*$/', $rule['date_format']) !== 1)) {
            $this->fail($key, 'date_format must be a safe format string (letters, digits and common separators only).');
        }
    }

    private function validateApprovalRoute(string $key, mixed $value): void
    {
        if (! is_array($value) || array_is_list($value)) {
            $this->fail($key, 'Approval route config must be an object.');
        }

        /** @var array<string, mixed> $config */
        $config = $value;
        $allowed = ['routes', 'timeout', 'allow_transfer', 'allow_withdraw', 'fallback', 'fallback_approver_id'];

        foreach (array_keys($config) as $field) {
            if (! in_array($field, $allowed, true)) {
                $this->fail($key, "Unknown approval route field [{$field}]. Allowed: ".implode(', ', $allowed).'.');
            }
        }

        if (! array_key_exists('routes', $config) || ! is_array($config['routes']) || ! array_is_list($config['routes']) || $config['routes'] === []) {
            $this->fail($key, 'routes must be a non-empty array.');
        }

        $hasFallback = false;

        if (array_key_exists('fallback', $config)) {
            $this->assertApproverReference($key, $config['fallback'], 'fallback');
            $hasFallback = true;
        }

        if (array_key_exists('fallback_approver_id', $config)) {
            $fallbackId = $config['fallback_approver_id'];

            if (! (is_int($fallbackId) && $fallbackId > 0) && ! (is_string($fallbackId) && preg_match(self::APPROVER_REF_PATTERN, $fallbackId) === 1)) {
                $this->fail($key, 'fallback_approver_id must be a positive integer or an approver reference.');
            }

            $hasFallback = true;
        }

        $hasDefault = false;
        /** @var list<mixed> $routes */
        $routes = $config['routes'];

        foreach ($routes as $i => $route) {
            if (! is_array($route) || array_is_list($route)) {
                $this->fail($key, "routes[{$i}] must be an object.");
            }

            /** @var array<string, mixed> $entry */
            $entry = $route;

            foreach (array_keys($entry) as $field) {
                if (! in_array($field, ['when', 'default', 'approvers', 'fallback'], true)) {
                    $this->fail($key, "routes[{$i}] has unknown field [{$field}].");
                }
            }

            $hasWhen = array_key_exists('when', $entry);

            if ($hasWhen) {
                $this->validateWhenConditions($key, $i, $entry['when']);
            }

            $default = $entry['default'] ?? false;

            if (array_key_exists('default', $entry) && ! is_bool($default)) {
                $this->fail($key, "routes[{$i}].default must be a boolean.");
            }

            if ($default === true) {
                $hasDefault = true;
            }

            if ($default !== true && ! $hasWhen) {
                $this->fail($key, "routes[{$i}] must set default=true or a non-empty when condition.");
            }

            if (! array_key_exists('approvers', $entry) || ! is_array($entry['approvers']) || ! array_is_list($entry['approvers']) || $entry['approvers'] === []) {
                $this->fail($key, "routes[{$i}].approvers must be a non-empty array of approver references.");
            }

            foreach ($entry['approvers'] as $approver) {
                $this->assertApproverReference($key, $approver, "routes[{$i}].approvers");
            }

            if (array_key_exists('fallback', $entry)) {
                $this->assertApproverReference($key, $entry['fallback'], "routes[{$i}].fallback");
                $hasFallback = true;
            }
        }

        if (! $hasDefault && ! $hasFallback) {
            $this->fail($key, 'Approval route config must define at least one default route or a fallback approver.');
        }

        if (array_key_exists('timeout', $config)) {
            $this->validateTimeout($key, $config['timeout']);
        }

        foreach (['allow_transfer', 'allow_withdraw'] as $flag) {
            if (array_key_exists($flag, $config) && ! is_bool($config[$flag])) {
                $this->fail($key, "{$flag} must be a boolean.");
            }
        }
    }

    private function validateWhenConditions(string $key, int $routeIndex, mixed $when): void
    {
        if (! is_array($when) || array_is_list($when)) {
            $this->fail($key, "routes[{$routeIndex}].when must be a non-empty condition mapping.");
        }

        foreach ($when as $field => $condition) {
            if (! is_string($field) || $field === '') {
                $this->fail($key, "routes[{$routeIndex}].when keys must be non-empty strings.");
            }

            if (is_array($condition)) {
                if (! array_is_list($condition) || $condition === []) {
                    $this->fail($key, "routes[{$routeIndex}].when.{$field} must be a scalar or a non-empty list of scalars.");
                }

                foreach ($condition as $item) {
                    if (! is_scalar($item)) {
                        $this->fail($key, "routes[{$routeIndex}].when.{$field} must contain only scalars.");
                    }
                }

                continue;
            }

            if (! is_scalar($condition)) {
                $this->fail($key, "routes[{$routeIndex}].when.{$field} must be a scalar or a non-empty list of scalars.");
            }
        }
    }

    private function validateTimeout(string $key, mixed $timeout): void
    {
        if (! is_array($timeout) || array_is_list($timeout)) {
            $this->fail($key, 'timeout must be a non-empty object.');
        }

        foreach ($timeout as $field => $timeoutValue) {
            if (! is_string($field) || $field === '') {
                $this->fail($key, 'timeout field names must be non-empty strings.');
            }

            if ($field === 'escalate_to') {
                $this->assertApproverReference($key, $timeoutValue, 'timeout.escalate_to');

                continue;
            }

            if (! (is_int($timeoutValue) || is_float($timeoutValue))
                || (is_float($timeoutValue) && ! is_finite($timeoutValue))
                || $timeoutValue < 0) {
                $this->fail($key, "timeout.{$field} must be a non-negative finite number.");
            }
        }
    }

    private function assertApproverReference(string $key, mixed $value, string $field): void
    {
        if (! is_string($value) || preg_match(self::APPROVER_REF_PATTERN, $value) !== 1) {
            $this->fail($key, "{$field} must be an approver reference such as role:R1 or user:1.");
        }
    }

    private function validateThreshold(string $key, mixed $value): void
    {
        if (! (is_int($value) || is_float($value))
            || (is_float($value) && ! is_finite($value))
            || $value < 0) {
            $this->fail($key, 'Threshold value must be a non-negative finite number.');
        }
    }

    private function validateAttachment(string $key, mixed $value): void
    {
        $suffix = substr($key, strlen('attachment.'));

        if ($suffix === 'max_mb') {
            if (! (is_int($value) || is_float($value))
                || (is_float($value) && ! is_finite($value))
                || $value < 1
                || $value > 100) {
                $this->fail($key, 'attachment.max_mb must be a number between 1 and 100.');
            }

            return;
        }

        if ($suffix === 'max_count') {
            if (! is_int($value) || $value < 1) {
                $this->fail($key, 'attachment.max_count must be a positive integer.');
            }

            return;
        }

        if ($suffix === 'allowed_extensions') {
            if (! is_array($value) || ! array_is_list($value) || $value === []) {
                $this->fail($key, 'attachment.allowed_extensions must be a non-empty list of extensions.');
            }

            foreach ($value as $extension) {
                if (! is_string($extension)) {
                    $this->fail($key, 'attachment.allowed_extensions entries must be strings.');
                }

                $normalized = strtolower(ltrim($extension, '.'));

                if (preg_match(self::EXTENSION_PATTERN, $normalized) !== 1) {
                    $this->fail($key, "Invalid file extension [{$extension}].");
                }

                if (in_array($normalized, self::DANGEROUS_EXTENSIONS, true)) {
                    $this->fail($key, "File extension [{$extension}] is not allowed.");
                }
            }

            return;
        }

        $this->fail($key, 'Unknown attachment config key; allowed: attachment.max_mb, attachment.max_count, attachment.allowed_extensions.');
    }

    private function validateRetention(string $key, mixed $value): void
    {
        $suffix = substr($key, strlen('retention.'));

        if (preg_match('/^[a-z][a-z0-9_]*_days$/', $suffix) !== 1) {
            $this->fail($key, 'Retention key must end with _days (e.g. retention.log_days).');
        }

        if (! is_int($value) || $value < 0) {
            $this->fail($key, 'Retention days must be a non-negative integer.');
        }
    }

    private function validateNotification(string $key, mixed $value): void
    {
        if (! is_array($value) || $value === []) {
            $this->fail($key, 'Notification config must be a non-empty object or array.');
        }

        $this->assertJsonSafe($key, $value, 'notification');

        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->fail($key, 'Notification config must be JSON serializable.');
        }
    }

    private function validateQuota(string $key, mixed $value): void
    {
        $metric = substr($key, strlen('quota.'));

        if (! array_key_exists($metric, TenantUsageService::METRICS)) {
            $this->fail($key, 'Unknown quota metric; allowed: '.implode(', ', array_keys(TenantUsageService::METRICS)).'.');
        }

        if (! is_int($value) || $value < 0) {
            $this->fail($key, 'Quota limit must be a non-negative integer (0 = unlimited).');
        }
    }

    private function validateSecurity(string $key, mixed $value): void
    {
        if ($key === 'security.mfa.require_all') {
            if (! is_bool($value)) {
                $this->fail($key, 'MFA require_all must be a boolean.');
            }

            return;
        }

        if ($key === 'security.mfa.required_roles') {
            if (! is_array($value) || ! array_is_list($value)) {
                $this->fail($key, 'MFA required_roles must be a list of role codes or archetypes.');
            }

            foreach ($value as $role) {
                if (! is_string($role) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $role) !== 1) {
                    $this->fail($key, 'MFA required_roles entries must be 1..64 safe role codes or archetypes.');
                }
            }

            return;
        }

        $this->fail($key, 'Unknown security config key; allowed: security.mfa.require_all, security.mfa.required_roles.');
    }

    private function assertJsonSafe(string $key, mixed $value, string $path): void
    {
        if (is_array($value)) {
            foreach ($value as $itemKey => $item) {
                $childPath = is_string($itemKey) ? "{$path}.{$itemKey}" : "{$path}[{$itemKey}]";
                $this->assertJsonSafe($key, $item, $childPath);
            }

            return;
        }

        if (is_object($value) || is_resource($value)) {
            $this->fail($key, "{$path} contains a value that is not JSON serializable.");
        }

        if (is_float($value) && ! is_finite($value)) {
            $this->fail($key, "{$path} contains a non-finite number.");
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            $this->fail($key, "{$path} contains invalid UTF-8.");
        }
    }

    private function fail(string $key, string $message): never
    {
        throw new ConfigValidationException("[{$key}] {$message}");
    }
}
