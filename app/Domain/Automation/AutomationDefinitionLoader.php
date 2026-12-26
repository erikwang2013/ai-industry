<?php

namespace App\Domain\Automation;

use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledDefinition;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Loads and validates tenant automation definitions from
 * core.pack_installed_definition (def_type=automation). body_json is accepted
 * as an array, a JSON string, or a YAML string so hand-imported definitions
 * normalize the same way as pack installs.
 *
 * @phpstan-type AutomationRule array{
 *     code: string,
 *     name: string,
 *     trigger: array{type: string, event: string|null, cron: string|null, scan: mixed},
 *     conditions: list<string>,
 *     actions: list<array<string, mixed>>,
 *     idempotency: string|null,
 *     thresholds: array<string, mixed>,
 *     pack_id: string|null,
 *     pack_version: string|null
 * }
 */
final class AutomationDefinitionLoader
{
    public const ACTION_TYPES = [
        'create_record',
        'update_record',
        'transition',
        'create_task',
        'update_ai_field',
        'notify',
        'create_approval',
        'invoke_agent',
        'call_webhook',
    ];

    private const ENTITY_ACTIONS = ['create_record', 'update_record', 'transition', 'create_task', 'update_ai_field'];

    /**
     * @return list<AutomationRule>
     */
    public function loadForTenant(int $tenantId): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        $definitions = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'automation')
            ->orderBy('code')
            ->get();

        $rules = [];

        foreach ($definitions as $definition) {
            /** @var array<string, mixed> $body */
            $body = $this->normalizeBody($definition->body_json, $definition->code);
            $rules[] = $this->normalizeRule($definition->code, $definition->pack_id, $definition->pack_version, $body);
        }

        return $rules;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeBody(mixed $body, string $rowCode): array
    {
        if (is_string($body)) {
            $trimmed = trim($body);

            if ($trimmed === '') {
                throw $this->invalid($rowCode, 'body_json is empty.');
            }

            if (str_starts_with($trimmed, '{') || str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);

                if (! is_array($decoded)) {
                    throw $this->invalid($rowCode, 'body_json contains invalid JSON.');
                }

                $body = $decoded;
            } else {
                try {
                    $parsed = Yaml::parse($trimmed);
                } catch (Throwable $exception) {
                    throw $this->invalid($rowCode, 'body_json contains invalid YAML: '.$exception->getMessage());
                }

                if (! is_array($parsed)) {
                    throw $this->invalid($rowCode, 'body_json YAML must decode to a mapping.');
                }

                $body = $parsed;
            }
        }

        if (! is_array($body)) {
            throw $this->invalid($rowCode, 'body_json must be a mapping.');
        }

        if (isset($body['automations']) && is_array($body['automations'])) {
            $selected = null;

            foreach ($body['automations'] as $candidate) {
                if (is_array($candidate) && ($candidate['code'] ?? null) === $rowCode) {
                    $selected = $candidate;

                    break;
                }
            }

            if ($selected === null && count($body['automations']) === 1 && is_array($body['automations'][0] ?? null)) {
                $selected = $body['automations'][0];
            }

            if (! is_array($selected)) {
                throw $this->invalid($rowCode, 'body_json automations list has no matching automation code.');
            }

            /** @var array<string, mixed> $selected */
            $body = $selected;
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return AutomationRule
     */
    private function normalizeRule(string $rowCode, string $packId, string $packVersion, array $body): array
    {
        $code = $body['code'] ?? $rowCode;

        if (! is_string($code) || $code === '' || $code !== $rowCode) {
            throw $this->invalid($rowCode, 'Automation code must match the definition row code.');
        }

        $name = $body['name'] ?? $code;

        if (! is_string($name) || trim($name) === '') {
            throw $this->invalid($code, 'Automation name must be a non-empty string.');
        }

        $trigger = $this->normalizeTrigger($code, $body['trigger'] ?? null);
        $conditions = $this->normalizeConditions($code, $body['conditions'] ?? []);
        $actions = $this->normalizeActions($code, $body['actions'] ?? null);
        $idempotency = $body['idempotency'] ?? null;

        if ($idempotency !== null && ! is_string($idempotency)) {
            throw $this->invalid($code, 'idempotency must be a string.');
        }

        $thresholds = [];

        foreach (['thresholds', 'threshold'] as $thresholdKey) {
            if (! array_key_exists($thresholdKey, $body)) {
                continue;
            }

            $raw = $body[$thresholdKey];

            if (! is_array($raw)) {
                throw $this->invalid($code, "{$thresholdKey} must be a mapping.");
            }

            foreach ($raw as $key => $value) {
                if (! is_string($key) || $key === '') {
                    throw $this->invalid($code, "{$thresholdKey} keys must be non-empty strings.");
                }

                if (! is_int($value) && ! is_float($value)) {
                    throw $this->invalid($code, "threshold [{$key}] must be a number.");
                }

                $thresholds[$key] = $value;
            }
        }

        return [
            'code' => $code,
            'name' => $name,
            'trigger' => $trigger,
            'conditions' => $conditions,
            'actions' => $actions,
            'idempotency' => $idempotency === '' ? null : $idempotency,
            'thresholds' => $thresholds,
            'pack_id' => $packId === '' ? null : $packId,
            'pack_version' => $packVersion === '' ? null : $packVersion,
        ];
    }

    /**
     * @return array{type: string, event: string|null, cron: string|null, scan: mixed}
     */
    private function normalizeTrigger(string $code, mixed $trigger): array
    {
        if (! is_array($trigger)) {
            throw $this->invalid($code, 'trigger is required and must be a mapping.');
        }

        $type = $trigger['type'] ?? null;

        if (! is_string($type) || ! in_array($type, ['event', 'schedule', 'manual'], true)) {
            throw $this->invalid($code, 'trigger.type must be event, schedule or manual.');
        }

        $event = null;
        $cron = null;
        $scan = null;

        if ($type === 'event') {
            $rawEvent = $trigger['event'] ?? null;

            if (! is_string($rawEvent)) {
                throw $this->invalid($code, 'Event trigger requires trigger.event.');
            }

            $event = trim($rawEvent);

            if (preg_match('/^[a-z][a-z0-9_]*\.(\*|[a-z][a-z0-9_.]*)$/', $event) !== 1) {
                throw $this->invalid($code, 'trigger.event must be <entity>.<event>.');
            }
        }

        if ($type === 'schedule') {
            $rawCron = $trigger['cron'] ?? null;

            if (! is_string($rawCron) || trim($rawCron) === '') {
                throw $this->invalid($code, 'Schedule trigger requires trigger.cron.');
            }

            $cron = trim($rawCron);

            if (array_key_exists('scan', $trigger)) {
                $scan = $trigger['scan'];

                if (is_string($scan)) {
                    if (trim($scan) === '') {
                        throw $this->invalid($code, 'trigger.scan must not be empty.');
                    }

                    $scan = trim($scan);
                } elseif (is_array($scan)) {
                    $this->validateScanConfig($code, $scan);
                } else {
                    throw $this->invalid($code, 'trigger.scan must be a scan name or mapping.');
                }
            }
        }

        return ['type' => $type, 'event' => $event, 'cron' => $cron, 'scan' => $scan];
    }

    /**
     * @param  array<mixed>  $scan
     */
    private function validateScanConfig(string $code, array $scan): void
    {
        $entity = $scan['entity'] ?? null;
        $timeField = $scan['time_field'] ?? null;

        if (! is_string($entity) || ! SchemaManager::isValidIdentifier($entity)) {
            throw $this->invalid($code, 'Generic scan requires a valid entity.');
        }

        if (! is_string($timeField) || ! SchemaManager::isValidColumnIdentifier($timeField)) {
            throw $this->invalid($code, 'Generic scan requires a valid time_field.');
        }

        if (array_key_exists('filters', $scan) && ! is_array($scan['filters'])) {
            throw $this->invalid($code, 'Generic scan filters must be a mapping.');
        }
    }

    /**
     * @return list<string>
     */
    private function normalizeConditions(string $code, mixed $conditions): array
    {
        if (! is_array($conditions) || ! array_is_list($conditions)) {
            throw $this->invalid($code, 'conditions must be a list of guard expressions.');
        }

        $normalized = [];

        foreach ($conditions as $condition) {
            if (! is_string($condition) || trim($condition) === '') {
                throw $this->invalid($code, 'Each condition must be a non-empty string.');
            }

            $normalized[] = $condition;
        }

        return $normalized;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeActions(string $code, mixed $actions): array
    {
        if (! is_array($actions) || ! array_is_list($actions) || $actions === []) {
            throw $this->invalid($code, 'actions must be a non-empty list.');
        }

        $normalized = [];

        foreach ($actions as $index => $action) {
            if (! is_array($action)) {
                throw $this->invalid($code, "actions[{$index}] must be a mapping.");
            }

            if (array_key_exists('sql', $action)) {
                throw $this->invalid($code, "actions[{$index}] must not contain SQL.");
            }

            $type = $action['type'] ?? null;

            if (! is_string($type) || ! in_array($type, self::ACTION_TYPES, true)) {
                throw $this->invalid($code, "actions[{$index}].type is not whitelisted.");
            }

            if (in_array($type, self::ENTITY_ACTIONS, true)) {
                $entity = $action['entity'] ?? null;

                if (! is_string($entity) || ! SchemaManager::isValidIdentifier($entity)) {
                    throw $this->invalid($code, "actions[{$index}].entity is required for [{$type}].");
                }
            }

            $this->validateActionArguments($code, $index, $type, $action);
            $normalized[] = $action;
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function validateActionArguments(string $code, int $index, string $type, array $action): void
    {
        $path = "actions[{$index}]";

        if (in_array($type, ['create_record', 'update_record', 'create_task'], true)
            && array_key_exists('data', $action) && ! is_array($action['data'])) {
            throw $this->invalid($code, "{$path}.data must be a mapping.");
        }

        if ($type === 'transition') {
            $transition = $action['action'] ?? null;

            if (! is_string($transition) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $transition) !== 1) {
                throw $this->invalid($code, "{$path}.action must be a valid transition code.");
            }
        }

        if ($type === 'update_ai_field') {
            $field = $action['field'] ?? null;

            if (! is_string($field) || ! SchemaManager::isValidColumnIdentifier($field)) {
                throw $this->invalid($code, "{$path}.field must be a valid field name.");
            }
        }

        if ($type === 'notify') {
            $recipients = $action['recipients'] ?? [];

            if (! is_array($recipients) || ! array_is_list($recipients)) {
                throw $this->invalid($code, "{$path}.recipients must be a list.");
            }

            foreach ($recipients as $recipient) {
                if (! is_string($recipient) && ! is_array($recipient)) {
                    throw $this->invalid($code, "{$path}.recipients entries must be strings or mappings.");
                }
            }

            if (array_key_exists('vars', $action) && ! is_array($action['vars'])) {
                throw $this->invalid($code, "{$path}.vars must be a mapping.");
            }
        }

        if ($type === 'create_approval') {
            $businessType = $action['business_type'] ?? null;

            if (! is_string($businessType) || trim($businessType) === '') {
                throw $this->invalid($code, "{$path}.business_type is required.");
            }

            if (! array_key_exists('business_id', $action)) {
                throw $this->invalid($code, "{$path}.business_id is required.");
            }

            if (array_key_exists('route_context', $action) && ! is_array($action['route_context'])) {
                throw $this->invalid($code, "{$path}.route_context must be a mapping.");
            }
        }

        if ($type === 'invoke_agent') {
            $agent = $action['agent'] ?? $action['code'] ?? null;

            if (! is_string($agent) || trim($agent) === '') {
                throw $this->invalid($code, "{$path}.agent is required.");
            }
        }
    }

    private function invalid(string $code, string $message): AutomationException
    {
        return AutomationException::failed(AutomationException::INVALID_DEFINITION, "Automation [{$code}] invalid: {$message}");
    }
}
