<?php

namespace Tests\Support;

use App\Domain\Approval\ApprovalException;
use App\Domain\Approval\ApprovalService;
use App\Domain\Approval\ApprovalSubjectStore;
use App\Domain\Config\ConfigService;
use App\Models\OperationLog;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Self-contained approval test fixtures (does not depend on the composer
 * autoloaded Tests\Support traits, matching the manual require_once pattern
 * used by other worktree tests).
 */
trait ApprovalFixtures
{
    protected ApprovalSubjectStoreFake $store;

    protected ApprovalService $service;

    protected ConfigService $configs;

    private int $approvalSeq = 0;

    protected function setUpApproval(): void
    {
        $this->store = new ApprovalSubjectStoreFake;
        $this->app->instance(ApprovalSubjectStore::class, $this->store);
        $this->configs = $this->app->make(ConfigService::class);
        $this->service = $this->app->make(ApprovalService::class);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function setRoute(int $tenantId, string $businessType, array $config): void
    {
        $this->configs->set($tenantId, 'tenant', null, 'approval.route.'.$businessType, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function setPackRoute(int $tenantId, string $packId, string $businessType, array $config): void
    {
        $this->configs->set($tenantId, 'pack', $packId, 'approval.route.'.$businessType, $config);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeApprovalTenant(array $overrides = []): SysTenant
    {
        $seq = ++$this->approvalSeq;

        return SysTenant::create(array_merge([
            'tenant_code' => 'approval_tenant_'.$seq,
            'name' => 'Approval Tenant '.$seq,
            'status' => 'active',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeApprovalUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        $seq = ++$this->approvalSeq;

        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'approval_user_'.$seq,
            'name' => 'Approval User '.$seq,
            'password_hash' => 'hash',
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $roleOverrides
     * @param  array<string, mixed>  $userOverrides
     * @return array{0: SysUser, 1: SysRole}
     */
    protected function makeRoleUser(SysTenant $tenant, string $roleCode, array $roleOverrides = [], array $userOverrides = []): array
    {
        $seq = ++$this->approvalSeq;
        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', $roleCode)->first();

        if (! $role instanceof SysRole) {
            $role = SysRole::create(array_merge([
                'tenant_id' => $tenant->id,
                'role_code' => $roleCode,
                'name' => $roleCode.' '.$seq,
                'archetype' => 'domain_admin',
                'permissions' => [],
                'data_scope' => ['type' => 'all'],
            ], $roleOverrides));
        }

        $user = $this->makeApprovalUser($tenant, $userOverrides);
        $user->roles()->attach($role->id, ['tenant_id' => $tenant->id]);

        return [$user, $role];
    }

    /**
     * B12 rows written by approval actions (excludes config.set audit rows).
     *
     * @return Builder<OperationLog>
     */
    protected function approvalLogs(): Builder
    {
        return OperationLog::query()->where('action', 'like', 'approval.%');
    }

    /**
     * Tenant with one role user as approver, one submitter, and a default route.
     *
     * @param  array<string, mixed>  $routeOverrides
     * @param  array<string, mixed>  $tenantOverrides
     * @return array{0: SysTenant, 1: SysUser, 2: SysUser}
     */
    protected function makeApprovalSetup(
        string $businessType = 'change_order',
        array $routeOverrides = [],
        array $tenantOverrides = [],
        string $roleCode = 'R1',
    ): array {
        $tenant = $this->makeApprovalTenant($tenantOverrides);
        [$approver] = $this->makeRoleUser($tenant, $roleCode);
        $submitter = $this->makeApprovalUser($tenant);
        $this->setRoute($tenant->id, $businessType, array_merge([
            'routes' => [['default' => true, 'approvers' => ['role:'.$roleCode], 'fallback' => 'user:'.$approver->id]],
        ], $routeOverrides));

        return [$tenant, $submitter, $approver];
    }

    protected function seedSubject(
        SysTenant $tenant,
        string $businessType,
        int $businessId,
        SysUser $submitter,
        string $status = 'draft',
        ?int $approverId = null,
        ?string $submittedAt = null,
        ?string $decidedAt = null,
    ): void {
        $this->store->seed($tenant->id, $businessType, $businessId, (int) $submitter->id, $status, $approverId, $submittedAt, $decidedAt);
    }

    protected function seedPending(
        SysTenant $tenant,
        string $businessType,
        int $businessId,
        SysUser $submitter,
        SysUser $approver,
        ?CarbonImmutable $submittedAt = null,
    ): void {
        $this->seedSubject(
            $tenant,
            $businessType,
            $businessId,
            $submitter,
            'pending',
            (int) $approver->id,
            ($submittedAt ?? CarbonImmutable::now())->toIso8601String(),
        );
    }

    /**
     * @param  list<string>  $errorKeys
     */
    protected function assertApprovalError(string $code, int $status, callable $callback, array $errorKeys = []): ApprovalException
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if (! $exception instanceof ApprovalException) {
                throw $exception;
            }

            $this->assertSame($code, $exception->errorCode);
            $this->assertSame($status, $exception->httpStatus);

            foreach ($errorKeys as $key) {
                $this->assertArrayHasKey($key, $exception->errors);
            }

            return $exception;
        }

        $this->fail("Expected ApprovalException [{$code}] to be thrown.");
    }
}
