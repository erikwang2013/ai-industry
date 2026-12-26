<?php

namespace App\Domain\Pack;

use App\Domain\Pack\Concerns\TenantOverrideAssertions;

/**
 * Validates dashboard tenant override payloads and widget queries against the
 * pack manifest without allowing structural or executable changes.
 */
final class TenantOverrideDashboardValidator
{
    use TenantOverrideAssertions;

    private const DASHBOARD_KEYS = ['name', 'layout', 'widgets', 'roles', 'filters', 'description'];

    private const WIDGET_KEYS = ['key', 'type', 'title', 'query', 'drilldown'];

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $issues
     */
    public function validate(string $targetRef, array $payload, PackManifest $manifest, array &$issues): void
    {
        if (! isset($this->codeMap($manifest->dashboards())[$targetRef])) {
            $issues[] = "Dashboard [{$targetRef}] does not exist in the pack manifest.";

            return;
        }
        $this->assertKeys($payload, self::DASHBOARD_KEYS, 'dashboard', $issues);
        $this->assertLabel($payload, 'name', $issues);
        $this->assertOptionalString($payload, 'description', 500, $issues);

        if (array_key_exists('layout', $payload) && ! is_array($payload['layout'])) {
            $issues[] = 'Dashboard override [layout] must be an array.';
        }
        if (array_key_exists('filters', $payload) && ! is_array($payload['filters'])) {
            $issues[] = 'Dashboard override [filters] must be an array.';
        }
        if (array_key_exists('roles', $payload)) {
            $roles = $payload['roles'];
            if (! is_array($roles) || ! array_is_list($roles) || count($roles) > 50) {
                $issues[] = 'Dashboard override [roles] must be a list of at most 50 role codes.';
            } else {
                foreach ($roles as $role) {
                    if (! is_string($role) || preg_match('/^[A-Za-z0-9_]{1,32}$/', $role) !== 1) {
                        $issues[] = 'Dashboard override [roles] must contain valid role codes.';
                        break;
                    }
                }
            }
        }
        if (array_key_exists('widgets', $payload)) {
            $this->validateWidgets($payload['widgets'], $manifest, $issues);
        }
    }

    /**
     * @param  list<string>  $issues
     */
    private function validateWidgets(mixed $widgets, PackManifest $manifest, array &$issues): void
    {
        if (! is_array($widgets) || ! array_is_list($widgets) || $widgets === [] || count($widgets) > 50) {
            $issues[] = 'Dashboard override [widgets] must be a non-empty list of at most 50 widgets.';

            return;
        }

        $configured = config('pack.dashboard_query_keys', []);
        $queryKeys = is_array($configured) ? array_values(array_filter($configured, 'is_string')) : [];
        if ($queryKeys === []) {
            $queryKeys = ['entity', 'group_by', 'aggregate', 'filter', 'order', 'order_by', 'limit', 'count', 'field'];
        }
        $entities = $this->entities($manifest);
        $seen = [];

        foreach ($widgets as $widget) {
            if (! is_array($widget) || array_is_list($widget)) {
                $issues[] = 'Dashboard override widgets must be objects.';

                continue;
            }
            $this->assertKeys($widget, self::WIDGET_KEYS, 'dashboard widget', $issues);
            $key = $widget['key'] ?? 'w'.(count($seen) + 1);
            if (! is_string($key) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $key) !== 1 || isset($seen[$key])) {
                $issues[] = 'Dashboard override widget key is invalid or duplicated.';
            }
            $seen[(string) $key] = true;
            $type = $widget['type'] ?? 'table';
            if (! is_string($type) || trim($type) === '' || mb_strlen($type) > 32) {
                $issues[] = 'Dashboard override widget type is invalid.';
            }
            $title = $widget['title'] ?? '';
            if (! is_string($title) || mb_strlen($title) > 128) {
                $issues[] = 'Dashboard override widget title is invalid.';
            }
            $query = $widget['query'] ?? null;
            if (! is_array($query) || $query === [] || array_is_list($query)) {
                $issues[] = 'Dashboard override widget query must be a non-empty object.';
            } else {
                foreach (array_keys($query) as $queryKey) {
                    if (! is_string($queryKey) || ! in_array($queryKey, $queryKeys, true)) {
                        $issues[] = "Dashboard override widget query key [{$queryKey}] is not allowed.";
                    }
                }
                if (array_key_exists('entity', $query)
                    && (! is_string($query['entity']) || ! isset($entities[$query['entity']]))) {
                    $issues[] = 'Dashboard override widget query entity does not exist in the pack manifest.';
                }
            }
            if (array_key_exists('drilldown', $widget)) {
                $drilldown = $widget['drilldown'];
                if (! is_array($drilldown) || ($drilldown !== [] && array_is_list($drilldown))) {
                    $issues[] = 'Dashboard override widget drilldown must be an object.';
                } elseif (array_key_exists('route', $drilldown)
                    && (! is_string($drilldown['route']) || trim($drilldown['route']) === '' || mb_strlen($drilldown['route']) > 200)) {
                    $issues[] = 'Dashboard override widget drilldown route is invalid.';
                }
            }
        }
    }
}
