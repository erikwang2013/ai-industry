<?php

namespace App\Domain\Dashboard;

use App\Models\PackInstalledDefinition;
use App\Models\TenantPackOverride;

/**
 * Loads dashboard definitions from core.pack_installed_definition
 * (def_type=dashboard) for a tenant and merges the latest effective B20
 * tenant override (override_type=dashboard, target_ref=code).
 *
 * Validation is intentionally structural: code/name/roles/layout/widgets
 * (key, type, title, query, drilldown). The widget query DSL itself is
 * validated against the tenant entity schema when data is fetched, so an
 * invalid DSL returns a structured 422.
 */
final class DashboardDefinitionLoader
{
    private const CODE_PATTERN = '/^DB[0-9]+$/';

    private const ROLE_CODE_PATTERN = '/^[A-Za-z0-9_]{1,32}$/';

    private const WIDGET_KEY_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/';

    /**
     * @return list<array<string, mixed>>
     */
    public function all(int $tenantId): array
    {
        $rows = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'dashboard')
            ->orderBy('code')
            ->get()
            ->all();

        $definitions = [];

        foreach ($rows as $row) {
            $definitions[] = $this->hydrate($row);
        }

        return $definitions;
    }

    /**
     * @return array<string, mixed>
     */
    public function find(int $tenantId, string $code): array
    {
        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw DashboardException::notFound();
        }

        $row = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'dashboard')
            ->where('code', $code)
            ->first();

        if (! $row instanceof PackInstalledDefinition) {
            throw DashboardException::notFound();
        }

        return $this->hydrate($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function hydrate(PackInstalledDefinition $row): array
    {
        $code = (string) $row->code;

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw DashboardException::invalid("Dashboard code [{$code}] is invalid.");
        }

        $body = $row->getAttribute('body_json');

        if (! is_array($body) || array_is_list($body)) {
            throw DashboardException::invalid("Dashboard [{$code}] body_json must be an object.");
        }

        $override = $this->effectiveOverride((int) $row->tenant_id, (string) $row->pack_id, $code);

        if ($override !== null) {
            // B20 override extension point: top-level keys of override_json
            // replace the base definition keys (widgets/roles lists replace whole).
            $payload = $override->getAttribute('override_json');

            if (! is_array($payload) || array_is_list($payload)) {
                throw DashboardException::invalid("Dashboard override for [{$code}] must be an object.");
            }

            $body = array_replace($body, $payload);
        }

        return $this->validate($code, $body, (string) $row->pack_id, (string) $row->pack_version);
    }

    private function effectiveOverride(int $tenantId, string $packId, string $code): ?TenantPackOverride
    {
        $override = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->where('pack_id', $packId)
            ->where('override_type', 'dashboard')
            ->where('target_ref', $code)
            ->where('status', 'effective')
            ->where(function ($query): void {
                $query->whereNull('effective_at')->orWhere('effective_at', '<=', now());
            })
            ->orderByDesc('id')
            ->first();

        return $override instanceof TenantPackOverride ? $override : null;
    }

    /**
     * @param  array<mixed>  $body
     * @return array<string, mixed>
     */
    private function validate(string $code, array $body, string $packId, string $packVersion): array
    {
        if (array_key_exists('code', $body) && $body['code'] !== $code) {
            throw DashboardException::invalid("Dashboard [{$code}] body code does not match.");
        }

        $name = $body['name'] ?? null;
        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            throw DashboardException::invalid("Dashboard [{$code}] name is required.");
        }

        $roles = [];
        if (array_key_exists('roles', $body)) {
            $rawRoles = $body['roles'];
            if (! is_array($rawRoles) || ! array_is_list($rawRoles) || count($rawRoles) > 50) {
                throw DashboardException::invalid("Dashboard [{$code}] roles must be a list.");
            }
            foreach ($rawRoles as $roleCode) {
                if (! is_string($roleCode) || preg_match(self::ROLE_CODE_PATTERN, $roleCode) !== 1) {
                    throw DashboardException::invalid("Dashboard [{$code}] roles must be valid role codes.");
                }
                if (! in_array($roleCode, $roles, true)) {
                    $roles[] = $roleCode;
                }
            }
        }

        $layout = $body['layout'] ?? [];
        if (! is_array($layout)) {
            throw DashboardException::invalid("Dashboard [{$code}] layout must be an object.");
        }

        $widgetsRaw = $body['widgets'] ?? null;
        if (! is_array($widgetsRaw) || ! array_is_list($widgetsRaw) || $widgetsRaw === [] || count($widgetsRaw) > 50) {
            throw DashboardException::invalid("Dashboard [{$code}] widgets must be a non-empty list.");
        }

        $widgets = [];
        $seenKeys = [];
        foreach ($widgetsRaw as $index => $widget) {
            if (! is_array($widget) || array_is_list($widget)) {
                throw DashboardException::invalid("Dashboard [{$code}] widget [{$index}] must be an object.");
            }

            $key = $widget['key'] ?? 'w'.($index + 1);
            if (! is_string($key) || preg_match(self::WIDGET_KEY_PATTERN, $key) !== 1) {
                throw DashboardException::invalid("Dashboard [{$code}] widget key is invalid.");
            }
            if (isset($seenKeys[$key])) {
                throw DashboardException::invalid("Dashboard [{$code}] widget key [{$key}] is duplicated.");
            }
            $seenKeys[$key] = true;

            $type = $widget['type'] ?? 'table';
            if (! is_string($type) || trim($type) === '' || mb_strlen($type) > 32) {
                throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] type is invalid.");
            }

            $title = $widget['title'] ?? '';
            if (! is_string($title) || mb_strlen($title) > 128) {
                throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] title is invalid.");
            }

            $query = $widget['query'] ?? null;
            if (! is_array($query) || $query === [] || array_is_list($query)) {
                throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] query must be an object.");
            }

            $normalized = [
                'key' => $key,
                'type' => $type,
                'title' => $title,
                'query' => $query,
            ];

            if (array_key_exists('drilldown', $widget)) {
                $drilldown = $widget['drilldown'];
                if (! is_array($drilldown) || array_is_list($drilldown)) {
                    throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] drilldown must be an object.");
                }
                if (array_key_exists('route', $drilldown) && (! is_string($drilldown['route']) || trim($drilldown['route']) === '' || mb_strlen($drilldown['route']) > 200)) {
                    throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] drilldown route is invalid.");
                }
                if (array_key_exists('params', $drilldown) && ! is_array($drilldown['params'])) {
                    throw DashboardException::invalid("Dashboard [{$code}] widget [{$key}] drilldown params must be an object.");
                }
                $normalized['drilldown'] = $drilldown;
            }

            $widgets[] = $normalized;
        }

        return [
            'code' => $code,
            'name' => trim($name),
            'roles' => $roles,
            'layout' => $layout,
            'widgets' => $widgets,
            'pack_id' => $packId,
            'pack_version' => $packVersion,
        ];
    }
}
