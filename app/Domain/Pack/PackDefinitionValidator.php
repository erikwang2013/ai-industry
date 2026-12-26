<?php

namespace App\Domain\Pack;

/**
 * Structural validation of installed pack_installed_definition bodies used by
 * the INIT8 self-check (forms, states, automations, agents, dashboards, roles,
 * poka_yoke). Returns the first problem found, or null when valid.
 */
final class PackDefinitionValidator
{
    private const ROLE_ARCHETYPES = ['executive', 'domain_admin', 'operator', 'observer', 'system_admin'];

    private const TRIGGER_TYPES = ['event', 'schedule', 'manual'];

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $entityKeys
     */
    public function validate(string $defType, string $code, array $body, array $entityKeys): ?string
    {
        if ($body === []) {
            return 'body_json must be a non-empty object.';
        }

        if (array_key_exists('sql', $body)) {
            return 'sql is not allowed in definitions.';
        }

        return match ($defType) {
            'state' => $this->validateState($code, $body),
            'form' => $this->validateForm($code, $body),
            'automation' => $this->validateAutomation($code, $body),
            'agent' => $this->validateAgent($code, $body),
            'dashboard' => $this->validateDashboard($code, $body, $entityKeys),
            'role' => $this->validateRole($code, $body),
            'poka_yoke' => $this->validatePokaYoke($body),
            default => "Unknown definition type [{$defType}].",
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validateState(string $code, array $body): ?string
    {
        $mainEntity = $body['main_entity'] ?? null;

        if (! is_string($mainEntity) || trim($mainEntity) === '') {
            return 'main_entity is required.';
        }

        if ($mainEntity !== $code) {
            return 'main_entity does not match definition code.';
        }

        $states = $body['states'] ?? null;

        if (! is_array($states) || ! array_is_list($states) || $states === []) {
            return 'states must be a non-empty list.';
        }

        $codes = [];

        foreach ($states as $index => $state) {
            if (! is_array($state) || ! is_string($state['code'] ?? null) || trim($state['code']) === '') {
                return "states[{$index}].code is required.";
            }

            $codes[$state['code']] = true;
        }

        $initial = $body['initial'] ?? null;

        if (! is_string($initial) || $initial === '') {
            return 'initial state is required.';
        }

        if (! isset($codes[$initial])) {
            return "initial state [{$initial}] is not declared in states.";
        }

        $transitions = $body['transitions'] ?? [];

        if (! is_array($transitions) || ($transitions !== [] && ! array_is_list($transitions))) {
            return 'transitions must be a list.';
        }

        foreach ($transitions as $index => $transition) {
            if (! is_array($transition)) {
                return "transitions[{$index}] must be an object.";
            }

            $transitionCode = $transition['code'] ?? null;
            $to = $transition['to'] ?? null;
            $from = $transition['from'] ?? null;

            if (! is_string($transitionCode) || trim($transitionCode) === '') {
                return "transitions[{$index}].code is required.";
            }

            if (! is_string($to) || $to === '') {
                return "transitions[{$index}].to is required.";
            }

            if (! isset($codes[$to])) {
                return "transitions[{$index}].to [{$to}] is not declared in states.";
            }

            if (is_string($from)) {
                $from = [$from];
            }

            if (! is_array($from) || ! array_is_list($from) || $from === []) {
                return "transitions[{$index}].from must be a non-empty list or string.";
            }

            foreach ($from as $source) {
                if (! is_string($source) || ($source !== '*' && ! isset($codes[$source]))) {
                    return "transitions[{$index}].from references an undeclared state.";
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validateForm(string $code, array $body): ?string
    {
        if (($body['code'] ?? null) !== $code) {
            return 'code must match the definition code.';
        }

        if (! is_string($body['name'] ?? null) || trim($body['name']) === '') {
            return 'name is required.';
        }

        if (! is_string($body['entity'] ?? null) || trim($body['entity']) === '') {
            return 'entity is required.';
        }

        foreach (['sections', 'fields', 'actions', 'roles'] as $listField) {
            if (array_key_exists($listField, $body) && ! $this->isList($body[$listField])) {
                return "{$listField} must be a list.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validateAutomation(string $code, array $body): ?string
    {
        if (($body['code'] ?? null) !== $code) {
            return 'code must match the definition code.';
        }

        if (! is_string($body['name'] ?? null) || trim($body['name']) === '') {
            return 'name is required.';
        }

        $trigger = $body['trigger'] ?? null;

        if (! is_array($trigger) || array_is_list($trigger)
            || ! is_string($trigger['type'] ?? null)
            || ! in_array($trigger['type'], self::TRIGGER_TYPES, true)) {
            return 'trigger.type must be one of: '.implode(', ', self::TRIGGER_TYPES).'.';
        }

        $actions = $body['actions'] ?? null;

        if (! is_array($actions) || ! array_is_list($actions) || $actions === []) {
            return 'actions must be a non-empty list.';
        }

        foreach ($actions as $index => $action) {
            if (! is_array($action) || array_is_list($action)) {
                return "actions[{$index}] must be an object.";
            }

            if (! is_string($action['type'] ?? null) || trim($action['type']) === '') {
                return "actions[{$index}].type is required.";
            }

            if (array_key_exists('sql', $action)) {
                return "actions[{$index}].sql is not allowed.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validateAgent(string $code, array $body): ?string
    {
        if (($body['code'] ?? null) !== $code) {
            return 'code must match the definition code.';
        }

        if (! is_string($body['name'] ?? null) || trim($body['name']) === '') {
            return 'name is required.';
        }

        foreach (['triggers', 'read', 'write_tools', 'write_fields', 'human_gate'] as $listField) {
            if (array_key_exists($listField, $body) && ! $this->isList($body[$listField])) {
                return "{$listField} must be a list.";
            }
        }

        foreach (['output_schema', 'prompt'] as $pathField) {
            if (! array_key_exists($pathField, $body)) {
                continue;
            }

            $path = $body[$pathField];

            if (! is_string($path) || $path === '' || strlen($path) > 255
                || str_starts_with($path, '/') || str_contains($path, '..')) {
                return "{$pathField} must be a safe relative path.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $entityKeys
     */
    private function validateDashboard(string $code, array $body, array $entityKeys): ?string
    {
        if (($body['code'] ?? null) !== $code) {
            return 'code must match the definition code.';
        }

        if (! is_string($body['name'] ?? null) || trim($body['name']) === '') {
            return 'name is required.';
        }

        $widgets = $body['widgets'] ?? null;

        if (! is_array($widgets) || ! array_is_list($widgets) || $widgets === []) {
            return 'widgets must be a non-empty list.';
        }

        $configured = config('pack.dashboard_query_keys', []);
        $whitelist = is_array($configured) ? array_values(array_filter($configured, 'is_string')) : [];

        foreach ($widgets as $index => $widget) {
            if (! is_array($widget) || array_is_list($widget)) {
                return "widgets[{$index}] must be an object.";
            }

            $query = $widget['query'] ?? null;

            if (! is_array($query) || array_is_list($query)) {
                return "widgets[{$index}].query must be a non-empty object.";
            }

            if (array_key_exists('sql', $query)) {
                return "widgets[{$index}].query.sql is not allowed.";
            }

            foreach (array_keys($query) as $key) {
                if (! is_string($key) || ! in_array($key, $whitelist, true)) {
                    $label = is_string($key) ? $key : (string) $key;

                    return "widgets[{$index}].query has disallowed key [{$label}].";
                }
            }

            $entity = $query['entity'] ?? null;

            if (! is_string($entity) || trim($entity) === '') {
                return "widgets[{$index}].query.entity is required.";
            }

            if ($entityKeys !== [] && ! in_array($entity, $entityKeys, true)) {
                return "widgets[{$index}].query.entity [{$entity}] is not a known entity.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validateRole(string $code, array $body): ?string
    {
        if (($body['code'] ?? null) !== $code) {
            return 'code must match the definition code.';
        }

        if (! is_string($body['name'] ?? null) || trim($body['name']) === '') {
            return 'name is required.';
        }

        $archetype = $body['archetype'] ?? null;

        if (! is_string($archetype) || ! in_array($archetype, self::ROLE_ARCHETYPES, true)) {
            return 'archetype must be one of: '.implode(', ', self::ROLE_ARCHETYPES).'.';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function validatePokaYoke(array $body): ?string
    {
        if (array_key_exists('code', $body)
            && (! is_string($body['code']) || trim($body['code']) === '')) {
            return 'code must be a non-empty string when present.';
        }

        return null;
    }

    private function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }
}
