<?php

namespace App\Providers;

use App\Domain\Auth\Rbac\DataScope;
use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Models\SysUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Registers RBAC services and connects PermissionService to Laravel's Gate.
 *
 * Permission-shaped abilities (entity:*, form:*, admin:*, dashboard:*, or
 * generic <domain>.<action>) are evaluated through PermissionService; the
 * first Gate argument may be a record (object or associative array) for
 * data-scope checks. Other users/abilities return null so existing Gate
 * definitions keep working.
 */
class AuthorizationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PermissionService::class);
        $this->app->scoped(DataScope::class);
        $this->app->scoped(FieldMasker::class);
    }

    public function boot(): void
    {
        Gate::before(function (?Authenticatable $user, string $ability, array $arguments = []): ?bool {
            if (! $user instanceof SysUser) {
                return null;
            }

            if (! str_contains($ability, ':') && ! str_contains($ability, '.')) {
                return null;
            }

            $record = self::extractRecord($arguments);
            $resource = self::resourceFromAbility($ability);
            $allowed = $this->app->make(PermissionService::class)->can($user, $ability, $resource, $record);

            // Dotted generic abilities fall through to other Gate definitions when not granted.
            if (! $allowed && ! str_contains($ability, ':')) {
                return null;
            }

            return $allowed;
        });
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<mixed>|object|null
     */
    private static function extractRecord(array $arguments): object|array|null
    {
        if ($arguments === []) {
            return null;
        }

        // Gate wraps non-array arguments but leaves a record array as-is.
        if (! array_is_list($arguments)) {
            return $arguments;
        }

        $first = $arguments[0];

        return is_object($first) || is_array($first) ? $first : null;
    }

    private static function resourceFromAbility(string $ability): string
    {
        if (preg_match('/^(?:entity|form|admin|dashboard):([^:]+):/', $ability, $matches) === 1) {
            return $matches[1] === '*' ? '' : $matches[1];
        }

        return '';
    }
}
