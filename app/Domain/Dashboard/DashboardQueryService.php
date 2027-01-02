<?php

namespace App\Domain\Dashboard;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Cache\SafeCache;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Pack\PackI18n;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Query\QueryValue;
use App\Models\SysUser;

/**
 * Dashboard listing and widget data execution.
 *
 * Visibility: PermissionService dashboard:{code}:view / dashboard.view plus,
 * when the definition declares roles, membership of one of those enabled role
 * codes. Widget queries run through QueryService (whitelisted fields, bound
 * parameters, DataScope + FieldMasker, sensitive-read audit). Responses are
 * cached for 60 seconds per tenant + user scope + code + params hash via
 * SafeCache and every data access writes a dashboard.data B12 audit row.
 */
class DashboardQueryService
{
    public function __construct(
        private readonly DashboardDefinitionLoader $definitions,
        private readonly QueryService $queries,
        private readonly SafeCache $cache,
        private readonly OperationLogger $logger,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return list<array{code: string, name: string, layout: array<mixed>}>
     */
    public function listFor(SysUser $user, int $tenantId): array
    {
        if ((int) $user->tenant_id !== $tenantId) {
            throw DashboardException::forbidden();
        }

        app(FeatureFlagService::class)->assertEnabled('dashboards', $tenantId);

        $visible = [];

        foreach ($this->definitions->all($tenantId) as $definition) {
            if (! $this->canView($user, $definition)) {
                continue;
            }
            $visible[] = [
                'code' => (string) $definition['code'],
                'name' => (string) PackI18n::t($definition['name']),
                'layout' => is_array($definition['layout']) ? $definition['layout'] : [],
            ];
        }

        return $visible;
    }

    /**
     * @param  array{date_from?: mixed, date_to?: mixed}  $params
     * @return array{widgets: list<array<string, mixed>>, generated_at: string}
     */
    public function data(SysUser $user, int $tenantId, string $code, array $params = [], ?string $requestId = null): array
    {
        if ((int) $user->tenant_id !== $tenantId) {
            throw DashboardException::forbidden();
        }

        app(FeatureFlagService::class)->assertEnabled('dashboards', $tenantId);

        $definition = $this->definitions->find($tenantId, $code);
        $this->authorizeView($user, $definition);

        $dateFrom = QueryValue::normalizeDate($this->emptyToNull($params['date_from'] ?? null), 'date_from');
        $dateTo = QueryValue::normalizeDate($this->emptyToNull($params['date_to'] ?? null), 'date_to');
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw QueryException::validation(['date_to' => ['date_to must be on or after date_from.']]);
        }
        $normalizedParams = ['date_from' => $dateFrom, 'date_to' => $dateTo];

        $cacheKey = $this->cacheKey($tenantId, $user, $code, $normalizedParams);
        $result = $this->cache->remember(
            $cacheKey,
            fn (): array => $this->compute($tenantId, $user, $definition, $normalizedParams, $requestId),
            ['ttl' => 60, 'jitter' => 0, 'negative_ttl' => 0, 'stale_ttl' => 0],
        );

        if (! is_array($result)) {
            throw DashboardException::invalid("Dashboard [{$code}] data could not be loaded.");
        }

        $overrides = [
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
            'pack_id' => $definition['pack_id'] ?? null,
            'pack_version' => $definition['pack_version'] ?? null,
        ];
        if ($requestId !== null && $requestId !== '') {
            $overrides['request_id'] = $requestId;
        }

        $this->logger->log(
            action: 'dashboard.data',
            objectType: 'dashboard',
            objectId: $code,
            after: [
                'params' => $normalizedParams,
                'widgets' => count($definition['widgets']),
            ],
            overrides: $overrides,
        );

        /** @var array{widgets: list<array<string, mixed>>, generated_at: string} $result */
        return $result;
    }

    private function emptyToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function canView(SysUser $user, array $definition): bool
    {
        $code = (string) $definition['code'];
        $roles = is_array($definition['roles'] ?? null) ? $definition['roles'] : [];

        if ($roles !== []) {
            $userRoles = [];
            foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
                $userRoles[] = $role->role_code;
            }
            if (array_intersect($userRoles, $roles) === []) {
                return false;
            }
        }

        return $this->permissions->can($user, "dashboard:{$code}:view", $code)
            || $this->permissions->can($user, 'dashboard.view', 'dashboard');
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function authorizeView(SysUser $user, array $definition): void
    {
        $code = (string) $definition['code'];
        $roles = is_array($definition['roles'] ?? null) ? $definition['roles'] : [];

        $specific = $this->permissions->can($user, "dashboard:{$code}:view", $code);
        $general = $this->permissions->can($user, 'dashboard.view', 'dashboard');

        if (! $specific && ! $general) {
            // Writes the denied B12 audit row and throws RbacAccessDeniedException (403).
            $this->permissions->authorize($user, "dashboard:{$code}:view", $code);
        }

        if ($roles === []) {
            return;
        }

        $userRoles = [];
        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            $userRoles[] = $role->role_code;
        }

        if (array_intersect($userRoles, $roles) === []) {
            $this->logger->denied(
                action: 'access',
                objectType: 'dashboard',
                reason: 'role_not_allowed',
                objectId: $code,
                after: ['permission' => "dashboard:{$code}:view", 'roles' => $roles],
                overrides: [
                    'tenant_id' => (int) $user->tenant_id,
                    'actor_type' => 'human',
                    'actor_id' => (int) $user->id,
                ],
            );

            throw DashboardException::forbidden();
        }
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array{date_from: string|null, date_to: string|null}  $params
     * @return array{widgets: list<array<string, mixed>>, generated_at: string}
     */
    private function compute(int $tenantId, SysUser $user, array $definition, array $params, ?string $requestId): array
    {
        $widgets = [];
        $queryContext = [
            'user' => $user,
            'operation' => 'dashboard',
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];
        if ($requestId !== null && $requestId !== '') {
            $queryContext['request_id'] = $requestId;
        }

        $widgetDefs = is_array($definition['widgets'] ?? null) ? $definition['widgets'] : [];
        foreach ($widgetDefs as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            $query = is_array($widget['query'] ?? null) ? $widget['query'] : [];

            if ($params['date_from'] !== null) {
                $query['date_from'] = $params['date_from'];
            }
            if ($params['date_to'] !== null) {
                $query['date_to'] = $params['date_to'];
            }
            if (($params['date_from'] !== null || $params['date_to'] !== null) && ! array_key_exists('time_field', $query)) {
                $query['time_field'] = 'created_at';
            }

            $entity = $query['entity'] ?? null;
            if (! is_string($entity) || $entity === '') {
                throw QueryException::validation(['query.entity' => ['Widget query must declare an entity.']]);
            }

            $result = $this->queries->run($tenantId, $entity, $query, $queryContext);

            $widgetOut = [
                'key' => (string) ($widget['key'] ?? ''),
                'type' => (string) ($widget['type'] ?? 'table'),
                'title' => (string) PackI18n::t($widget['title'] ?? ''),
                'data' => $this->widgetData($result),
                'total' => count($result['rows']),
            ];
            if (isset($widget['drilldown']) && is_array($widget['drilldown'])) {
                $widgetOut['drilldown'] = $widget['drilldown'];
            }
            $widgets[] = $widgetOut;
        }

        return [
            'widgets' => $widgets,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, group_by: list<string>, aggregates: list<array{fn: string, field: string|null, as: string}>}  $result
     * @return array<string, mixed>
     */
    private function widgetData(array $result): array
    {
        $groupBy = $result['group_by'];
        $rows = $result['rows'];

        if ($groupBy === []) {
            return ['items' => $rows];
        }

        $labels = [];
        foreach ($rows as $row) {
            if (count($groupBy) === 1) {
                $labels[] = $row[$groupBy[0]] ?? null;

                continue;
            }

            $parts = [];
            foreach ($groupBy as $field) {
                $value = $row[$field] ?? null;
                $parts[] = is_scalar($value) ? (string) $value : '';
            }
            $labels[] = implode(' / ', $parts);
        }

        $series = [];
        foreach ($result['aggregates'] as $aggregate) {
            $values = [];
            foreach ($rows as $row) {
                $values[] = $row[$aggregate['as']] ?? null;
            }
            $series[] = ['name' => $aggregate['as'], 'data' => $values];
        }

        return ['labels' => $labels, 'series' => $series];
    }

    /**
     * @param  array{date_from: string|null, date_to: string|null}  $params
     */
    private function cacheKey(int $tenantId, SysUser $user, string $code, array $params): string
    {
        $roleData = [];
        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            $roleData[] = [
                'id' => $role->id,
                'code' => $role->role_code,
                'data_scope' => $role->data_scope,
                'permissions' => $role->permissions,
            ];
        }

        $scopeHash = substr(hash('sha256', (string) json_encode($roleData)), 0, 16);
        $paramsHash = substr(hash('sha256', (string) json_encode($params)), 0, 16);

        return "dashboard:{$tenantId}:{$user->id}:{$scopeHash}:{$code}:{$paramsHash}";
    }
}
