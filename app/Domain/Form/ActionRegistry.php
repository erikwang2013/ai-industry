<?php

namespace App\Domain\Form;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Meta\FormSchema;
use App\Domain\Tenancy\TenantContext;
use App\Models\SysUser;

/**
 * Resolves form actions (submit/save_draft/custom) and authorizes them through
 * RBAC with permission names form:<code>:<action>.
 */
class ActionRegistry
{
    /** @var array<string, array<string, array<string, mixed>>> */
    private array $registered = [];

    public function __construct(
        private readonly FormSchema $schemas,
        private readonly PermissionService $permissions,
        private readonly ?TenantContext $tenantContext = null,
    ) {}

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    public function register(string $formCode, array $action, ?int $tenantId = null): array
    {
        $descriptor = self::describe($formCode, $action);
        $this->registered[$this->cacheKey($formCode, $tenantId)][$descriptor['code']] = $descriptor;

        return $descriptor;
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    public function registerSchema(array $schema, ?int $tenantId = null): void
    {
        $formCode = $schema['code'] ?? null;

        if (! is_string($formCode) || $formCode === '') {
            throw new FormException('FORM_INVALID', 422, 'Form schema is missing its code.');
        }

        $actions = $schema['actions'] ?? [];

        if (! is_array($actions)) {
            return;
        }

        foreach ($actions as $action) {
            if (is_array($action)) {
                $this->register($formCode, $action, $tenantId);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveAction(string $formCode, string $actionCode, ?int $tenantId = null): array
    {
        $tenantId ??= $this->tenantContext?->tenantId();

        if ($tenantId === null) {
            $descriptor = $this->registered[$this->cacheKey($formCode, null)][$actionCode] ?? null;

            if ($descriptor !== null) {
                return $descriptor;
            }
        } else {
            $descriptor = $this->registered[$this->cacheKey($formCode, $tenantId)][$actionCode] ?? null;

            if ($descriptor !== null) {
                return $descriptor;
            }

            $schema = $this->schemas->load($tenantId, $formCode);
            $this->registerSchema($schema, $tenantId);
            $descriptor = $this->registered[$this->cacheKey($formCode, $tenantId)][$actionCode] ?? null;

            if ($descriptor !== null) {
                return $descriptor;
            }
        }

        throw new FormException('ACTION_NOT_FOUND', 404, "Action [{$actionCode}] is not defined for form [{$formCode}].");
    }

    /**
     * @return array<string, mixed>
     */
    public function authorizeAction(SysUser $user, string $formCode, string $actionCode): array
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new FormException('TENANT_NOT_FOUND', 404, 'User has no tenant.');
        }

        $descriptor = $this->resolveAction($formCode, $actionCode, $tenantId);
        $permission = is_string($descriptor['permission'] ?? null)
            ? $descriptor['permission']
            : "form:{$formCode}:{$actionCode}";

        $this->permissions->authorize($user, $permission, $formCode, null, ['kind' => 'form']);

        $descriptor['permission'] = $permission;

        return $descriptor;
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    public static function describe(string $formCode, array $action): array
    {
        $code = $action['code'] ?? null;

        if (! is_string($code) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $code) !== 1) {
            throw new FormException('FORM_ACTION_INVALID', 422, 'Form action code is missing or invalid.');
        }

        $permission = $action['permission'] ?? null;

        if (! is_string($permission) || trim($permission) === '') {
            $permission = "form:{$formCode}:{$code}";
        }

        $type = $action['type'] ?? null;

        if (! is_string($type) || $type === '') {
            $type = match ($code) {
                'submit' => 'submit',
                'save_draft' => 'draft',
                default => 'action',
            };
        }

        $action['code'] = $code;
        $action['permission'] = $permission;
        $action['type'] = $type;

        return $action;
    }

    private function cacheKey(string $formCode, ?int $tenantId): string
    {
        return ($tenantId ?? 0).':'.$formCode;
    }
}
