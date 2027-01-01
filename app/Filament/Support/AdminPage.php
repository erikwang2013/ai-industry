<?php

namespace App\Filament\Support;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Models\SysUser;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;

/**
 * Base for hand-written admin pages: shared RBAC check (nav visibility and
 * route mount) plus notice/error properties rendered by page views.
 */
abstract class AdminPage extends Page
{
    public ?string $notice = null;

    public ?string $errorMessage = null;

    protected static string $requiredPermission = '';

    protected static string $permissionResource = '';

    public static function canAccess(): bool
    {
        $user = Auth::guard('admin')->user();

        if (! $user instanceof SysUser) {
            return false;
        }

        if (static::$requiredPermission === '') {
            return true;
        }

        return app(PermissionService::class)->can($user, static::$requiredPermission, static::$permissionResource);
    }

    protected function ctx(): AdminContext
    {
        return app(AdminContext::class);
    }

    protected function user(): SysUser
    {
        return $this->ctx()->requireUser();
    }

    protected function currentTenantId(): int
    {
        return $this->ctx()->tenantId();
    }

    protected function authorizePermission(string $permission, string $resource): void
    {
        try {
            $this->ctx()->authorize($permission, $resource);
        } catch (RbacAccessDeniedException $exception) {
            abort(403, $exception->getMessage());
        }
    }

    protected function notify(string $message): void
    {
        $this->notice = $message;
        $this->errorMessage = null;
    }

    protected function fail(string $message): void
    {
        $this->errorMessage = $message;
        $this->notice = null;
    }

    protected function clearMessages(): void
    {
        $this->notice = null;
        $this->errorMessage = null;
    }

    protected function ensurePermission(string $permission, string $resource): bool
    {
        try {
            $this->ctx()->authorize($permission, $resource);

            return true;
        } catch (RbacAccessDeniedException) {
            $this->fail(__('No permission to perform this action.'));

            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    protected function firstError(array $errors): string
    {
        foreach ($errors as $messages) {
            if (is_array($messages)) {
                foreach ($messages as $message) {
                    if (is_string($message) && $message !== '') {
                        return $message;
                    }
                }
            } elseif (is_string($messages) && $messages !== '') {
                return $messages;
            }
        }

        return __('Operation failed.');
    }
}
