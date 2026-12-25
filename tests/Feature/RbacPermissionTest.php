<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\PermissionName;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/RbacFixtures.php';

class RbacPermissionTest extends TestCase
{
    use RbacFixtures, RefreshDatabase;

    private PermissionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(PermissionService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_archetype_permission_matrix(): void
    {
        $tenant = $this->makeTenant();

        [$executive] = $this->makeUserWithRole($tenant, 'executive');
        [$domainAdmin] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'transition']],
                'forms' => ['F1'],
            ],
        ]);
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'export']],
                'forms' => ['F1'],
                'actions' => ['task.claim'],
            ],
            'data_scope' => ['type' => 'self'],
        ]);
        [$observer] = $this->makeUserWithRole($tenant, 'observer', [
            'permissions' => ['entities' => ['mold_project' => ['read', 'create']], 'forms' => ['F1']],
        ]);
        [$systemAdmin] = $this->makeUserWithRole($tenant, 'system_admin');
        [$platformAdmin] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);
        [$tenantOwner] = $this->makeUserWithRole($tenant, 'executive', [
            'role_code' => RolePermissionMatcher::BASE_TENANT_OWNER,
        ]);

        $this->assertTrue($this->service->can($executive, 'entity:mold_project:read', 'mold_project'));
        $this->assertTrue($this->service->can($executive, 'entity:mold_project:export', 'mold_project'));
        $this->assertTrue($this->service->can($executive, 'dashboard:DB1:view', 'DB1'));
        $this->assertTrue($this->service->can($executive, 'ai.ask', 'ai'));
        $this->assertTrue($this->service->can($executive, 'approval.approve', 'approval'));
        $this->assertTrue($this->service->can($executive, 'admin:data:destroy', 'data'));
        $this->assertFalse($this->service->can($executive, 'entity:mold_project:update', 'mold_project'));
        $this->assertFalse($this->service->can($executive, 'form:F1:submit', 'F1'));
        $this->assertFalse($this->service->can($executive, 'admin:user:manage', 'user'));

        $this->assertTrue($this->service->can($domainAdmin, 'entity:mold_project:read', 'mold_project'));
        $this->assertTrue($this->service->can($domainAdmin, 'entity:mold_project:create', 'mold_project'));
        $this->assertTrue($this->service->can($domainAdmin, 'entity:mold_project:transition', 'mold_project'));
        $this->assertFalse($this->service->can($domainAdmin, 'entity:mold_project:delete', 'mold_project'));
        $this->assertTrue($this->service->can($domainAdmin, 'entity:partner_master:read', 'partner_master'));
        $this->assertFalse($this->service->can($domainAdmin, 'entity:partner_master:update', 'partner_master'));
        $this->assertTrue($this->service->can($domainAdmin, 'form:F1:submit', 'F1'));
        $this->assertFalse($this->service->can($domainAdmin, 'form:F2:submit', 'F2'));
        $this->assertTrue($this->service->can($domainAdmin, 'approval.approve', 'approval'));
        $this->assertFalse($this->service->can($domainAdmin, 'admin:user:manage', 'user'));

        $this->assertTrue($this->service->can($operator, 'entity:mold_project:read', 'mold_project'));
        $this->assertFalse($this->service->can($operator, 'entity:mold_project:create', 'mold_project'));
        $this->assertSame('operator_entry_restricted', $this->service->explain($operator, 'entity:mold_project:create', 'mold_project')['reason']);
        $this->assertFalse($this->service->can($operator, 'entity:mold_project:export', 'mold_project'));
        $this->assertTrue($this->service->can($operator, 'form:F1:submit', 'F1'));
        $this->assertTrue($this->service->can($operator, 'task.claim', 'task'));
        $this->assertFalse($this->service->can($operator, 'admin:user:manage', 'user'));
        $this->assertFalse($this->service->can($operator, 'dashboard:DB1:view', 'DB1'));

        $this->assertTrue($this->service->can($observer, 'entity:mold_project:read', 'mold_project'));
        $this->assertFalse($this->service->can($observer, 'entity:mold_project:create', 'mold_project'));
        $this->assertFalse($this->service->can($observer, 'form:F1:submit', 'F1'));
        $this->assertFalse($this->service->can($observer, 'entity:mold_project:export', 'mold_project'));
        $this->assertSame('readonly_role', $this->service->explain($observer, 'entity:mold_project:create', 'mold_project')['reason']);

        $adminPermissions = [
            'admin:config:update', 'admin:user:manage', 'admin:role:manage', 'admin:audit:read',
            'admin:notification:update', 'admin:data:submit', 'admin:import:run', 'admin:export:run',
            'admin:pack:install', 'admin:pack:upgrade', 'admin:pack:switch',
        ];
        foreach ($adminPermissions as $permission) {
            $this->assertTrue($this->service->can($systemAdmin, $permission, ''), $permission);
        }
        $this->assertFalse($this->service->can($systemAdmin, 'admin:pack:publish', 'pack'));
        $this->assertTrue($this->service->can($systemAdmin, 'entity:partner_master:update', 'partner_master'));
        $this->assertTrue($this->service->can($systemAdmin, 'entity:dictionary_item:create', 'dictionary_item'));
        $this->assertTrue($this->service->can($systemAdmin, 'entity:master_data:delete', 'master_data'));
        $this->assertTrue($this->service->can($systemAdmin, 'entity:mold_project:export', 'mold_project'));
        $this->assertFalse($this->service->can($systemAdmin, 'entity:mold_project:update', 'mold_project'));

        $this->assertTrue($this->service->can($platformAdmin, 'admin:pack:publish', 'pack'));
        $this->assertTrue($this->service->can($platformAdmin, 'admin:tenant:provision', 'tenant'));
        $this->assertTrue($this->service->can($platformAdmin, 'admin:archive:cleanup', 'archive'));
        $this->assertTrue($this->service->can($platformAdmin, 'admin:audit:platform', 'audit'));
        $this->assertFalse($this->service->can($platformAdmin, 'entity:mold_project:read', 'mold_project'));
        $this->assertSame('base_role_restricted', $this->service->explain($platformAdmin, 'entity:mold_project:read', 'mold_project')['reason']);
        $this->assertFalse($this->service->can($platformAdmin, 'form:F1:submit', 'F1'));
        $this->assertFalse($this->service->can($platformAdmin, 'admin:config:update', 'config'));

        $this->assertTrue($this->service->can($tenantOwner, 'admin:override:approve', 'override'));
        $this->assertTrue($this->service->can($tenantOwner, 'admin:data:destroy', 'data'));
        $this->assertTrue($this->service->can($tenantOwner, 'admin:pack:confirm', 'pack'));
        $this->assertTrue($this->service->can($tenantOwner, 'approval.approve', 'approval'));
        $this->assertFalse($this->service->can($tenantOwner, 'admin:pack:publish', 'pack'));
        $this->assertFalse($this->service->can($tenantOwner, 'entity:mold_project:read', 'mold_project'));
    }

    public function test_user_lock_role_and_tenant_status_checks(): void
    {
        $tenant = $this->makeTenant();
        [$user, $role] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['entities' => ['mold_project' => ['read', 'create']]],
            'data_scope' => ['type' => 'all'],
        ]);

        $this->assertSame(
            ['allowed' => true, 'reason' => 'allowed', 'matched_role' => $role->role_code],
            $this->service->explain($user, 'entity:mold_project:create', 'mold_project'),
        );

        $role->update(['enabled' => false]);
        $this->assertSame('no_enabled_role', $this->service->explain($user, 'entity:mold_project:read', 'mold_project')['reason']);
        $role->update(['enabled' => true]);

        $user->update(['status' => 'disabled']);
        $this->assertSame('user_disabled', $this->service->explain($user, 'entity:mold_project:read', 'mold_project')['reason']);
        $user->update(['status' => 'active']);

        $user->update(['locked_until' => now()->addMinutes(10)]);
        $this->assertSame('account_locked', $this->service->explain($user, 'entity:mold_project:read', 'mold_project')['reason']);
        $user->update(['locked_until' => now()->subMinute()]);
        $this->assertTrue($this->service->can($user, 'entity:mold_project:read', 'mold_project'));
        $user->update(['locked_until' => null]);

        $tenant->update(['status' => 'frozen']);
        $this->assertTrue($this->service->can($user, 'entity:mold_project:read', 'mold_project'));
        $this->assertSame('tenant_frozen', $this->service->explain($user, 'entity:mold_project:create', 'mold_project')['reason']);

        [$platformAdmin] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);
        $this->assertTrue($this->service->can($platformAdmin, 'admin:pack:switch', 'pack'));
        $this->assertSame('tenant_frozen', $this->service->explain($platformAdmin, 'admin:pack:publish', 'pack')['reason']);

        [$sysAdmin] = $this->makeUserWithRole($tenant, 'system_admin');
        $this->assertTrue($this->service->can($sysAdmin, 'admin:audit:read', 'audit'));
        $this->assertSame('tenant_frozen', $this->service->explain($sysAdmin, 'admin:config:update', 'config')['reason']);

        $tenant->update(['status' => 'terminated']);
        $this->assertSame('tenant_terminated', $this->service->explain($user, 'entity:mold_project:read', 'mold_project')['reason']);
        $this->assertSame('tenant_terminated', $this->service->explain($platformAdmin, 'admin:pack:switch', 'pack')['reason']);
        $this->assertSame('tenant_terminated', $this->service->explain($sysAdmin, 'admin:audit:read', 'audit')['reason']);

        $tenant->update(['status' => 'provisioning']);
        $this->assertSame('tenant_inactive', $this->service->explain($user, 'entity:mold_project:read', 'mold_project')['reason']);
        $this->assertTrue($this->service->can($platformAdmin, 'admin:tenant:provision', 'tenant'));
        $this->assertSame('tenant_inactive', $this->service->explain($sysAdmin, 'admin:config:update', 'config')['reason']);
    }

    public function test_readonly_and_operator_entry_floors(): void
    {
        $tenant = $this->makeTenant();

        [$readonlyUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'is_readonly' => true,
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'delete', 'export', 'transition']],
                'forms' => ['F1'],
                'actions' => ['entity:mold_project:create', 'task.claim'],
            ],
        ]);
        $this->assertTrue($this->service->can($readonlyUser, 'entity:mold_project:read', 'mold_project'));

        $writePermissions = [
            'entity:mold_project:create', 'entity:mold_project:update', 'entity:mold_project:delete',
            'entity:mold_project:export', 'entity:mold_project:transition', 'form:F1:submit', 'task.claim',
        ];
        foreach ($writePermissions as $permission) {
            $this->assertFalse($this->service->can($readonlyUser, $permission, ''), $permission);
            $this->assertSame(
                'readonly_role',
                $this->service->explain($readonlyUser, $permission, '')['reason'],
                $permission,
            );
        }

        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'delete', 'export']],
                'forms' => ['F1'],
                'admin' => ['user' => ['manage']],
                'dashboards' => ['DB1'],
                'actions' => ['task.claim'],
            ],
            'data_scope' => ['type' => 'self'],
        ]);
        $this->assertTrue($this->service->can($operator, 'entity:mold_project:read', 'mold_project'));
        $this->assertTrue($this->service->can($operator, 'form:F1:submit', 'F1'));
        $this->assertTrue($this->service->can($operator, 'task.claim', 'task'));

        $blockedForOperator = [
            'entity:mold_project:create', 'entity:mold_project:update', 'entity:mold_project:delete',
            'entity:mold_project:export', 'admin:user:manage', 'dashboard:DB1:view', 'dashboard.view',
        ];
        foreach ($blockedForOperator as $permission) {
            $this->assertFalse($this->service->can($operator, $permission, 'mold_project'), $permission);
            $this->assertSame(
                'operator_entry_restricted',
                $this->service->explain($operator, $permission, 'mold_project')['reason'],
                $permission,
            );
        }

        [$owner] = $this->makeUserWithRole($tenant, 'observer', [
            'role_code' => RolePermissionMatcher::BASE_TENANT_OWNER,
            'is_readonly' => true,
            'permissions' => ['entities' => ['mold_project' => ['read', 'update']]],
        ]);
        $this->assertTrue($this->service->can($owner, 'entity:mold_project:update', 'mold_project'));
        $this->assertTrue($this->service->can($owner, 'admin:override:approve', 'override'));
    }

    public function test_multi_role_union_and_role_permission_overrides(): void
    {
        $tenant = $this->makeTenant();

        [$limitedExecutive] = $this->makeUserWithRole($tenant, 'executive', [
            'role_code' => 'EXEC_LIMITED',
            'permissions' => [
                'deny' => ['entity:secret_ledger:read', 'approval.approve'],
                'entities' => ['mold_project' => ['update']],
            ],
        ]);
        $this->assertTrue($this->service->can($limitedExecutive, 'entity:mold_project:read', 'mold_project'));
        $this->assertTrue($this->service->can($limitedExecutive, 'entity:mold_project:update', 'mold_project'));
        $this->assertFalse($this->service->can($limitedExecutive, 'entity:secret_ledger:read', 'secret_ledger'));
        $this->assertFalse($this->service->can($limitedExecutive, 'approval.approve', 'approval'));

        [$multiUser] = $this->makeUserWithRole($tenant, 'observer', [
            'role_code' => 'OBS_READ',
            'permissions' => ['entities' => ['mold_project' => ['read']]],
        ]);
        $operatorRole = $this->makeRole($tenant, 'operator', [
            'role_code' => 'OP_FORM',
            'permissions' => ['forms' => ['F1']],
            'data_scope' => ['type' => 'self'],
        ]);
        $this->assignRole($multiUser, $operatorRole);
        $disabledRole = $this->makeRole($tenant, 'domain_admin', [
            'role_code' => 'DISABLED_GRANT',
            'enabled' => false,
            'permissions' => ['admin' => ['config' => ['update']]],
        ]);
        $this->assignRole($multiUser, $disabledRole);
        $execRole = $this->makeRole($tenant, 'executive', ['role_code' => 'EXEC_BACKUP']);
        $this->assignRole($multiUser, $execRole);

        $readDecision = $this->service->explain($multiUser, 'entity:mold_project:read', 'mold_project');
        $this->assertTrue($readDecision['allowed']);
        $this->assertSame('OBS_READ', $readDecision['matched_role']);

        $formDecision = $this->service->explain($multiUser, 'form:F1:submit', 'F1');
        $this->assertTrue($formDecision['allowed']);
        $this->assertSame('OP_FORM', $formDecision['matched_role']);

        $exportDecision = $this->service->explain($multiUser, 'entity:mold_project:export', 'mold_project');
        $this->assertTrue($exportDecision['allowed']);
        $this->assertSame('EXEC_BACKUP', $exportDecision['matched_role']);

        $this->assertFalse($this->service->can($multiUser, 'entity:mold_project:create', 'mold_project'));
        $this->assertFalse($this->service->can($multiUser, 'admin:config:update', 'config'));

        [$customUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => [
                'archetype_defaults' => false,
                'forms' => ['F2' => ['submit', 'approve'], '*' => ['view']],
                'entities' => ['*' => ['read']],
                'admin' => ['audit' => ['read']],
                'dashboards' => ['DB1'],
                'actions' => ['entity:mold_project:update', 'admin:config:update'],
            ],
        ]);
        $this->assertFalse($this->service->can($customUser, 'approval.approve', 'approval'));
        $this->assertTrue($this->service->can($customUser, 'entity:mold_project:read', 'mold_project'));
        $this->assertTrue($this->service->can($customUser, 'entity:anything:read', 'anything'));
        $this->assertFalse($this->service->can($customUser, 'entity:anything:update', 'anything'));
        $this->assertTrue($this->service->can($customUser, 'form:F2:approve', 'F2'));
        $this->assertTrue($this->service->can($customUser, 'form:F2:submit', 'F2'));
        $this->assertFalse($this->service->can($customUser, 'form:F2:delete', 'F2'));
        $this->assertTrue($this->service->can($customUser, 'form:F9:view', 'F9'));
        $this->assertTrue($this->service->can($customUser, 'admin:audit:read', 'audit'));
        $this->assertFalse($this->service->can($customUser, 'admin:audit:delete', 'audit'));
        $this->assertTrue($this->service->can($customUser, 'dashboard:DB1:view', 'DB1'));
        $this->assertFalse($this->service->can($customUser, 'dashboard:DB2:view', 'DB2'));
        $this->assertTrue($this->service->can($customUser, 'dashboard.view', 'dashboard'));
        $this->assertTrue($this->service->can($customUser, 'entity:mold_project:update', 'mold_project'));
        $this->assertTrue($this->service->can($customUser, 'admin:config:update', 'config'));
    }

    public function test_permission_name_parsing_and_bare_verb_normalization(): void
    {
        $entity = PermissionName::parse('entity:mold_project:transition');
        $this->assertSame('entity', $entity->kind);
        $this->assertSame('mold_project', $entity->target);
        $this->assertSame('transition', $entity->verb);
        $this->assertTrue($entity->isWrite());

        $form = PermissionName::fromAction('submit', 'F1');
        $this->assertSame('form:F1:submit', $form->name);
        $this->assertSame('form', $form->kind);
        $this->assertTrue($form->isWrite());

        $admin = PermissionName::fromAction('switch', 'pack');
        $this->assertSame('admin:pack:switch', $admin->name);
        $this->assertSame('admin', $admin->kind);

        $generic = PermissionName::parse('approval.approve');
        $this->assertSame('generic', $generic->kind);
        $this->assertSame('approval', $generic->target);
        $this->assertTrue($generic->isWrite());
        $this->assertFalse(PermissionName::parse('entity:mold_project:read')->isWrite());
        $this->assertFalse(PermissionName::parse('dashboard:DB1:view')->isWrite());
        $this->assertTrue(PermissionName::patternMatches('entity:*:read', 'entity:mold_project:read'));
        $this->assertFalse(PermissionName::patternMatches('entity:mold_project:read', 'entity:other:read'));

        $tenant = $this->makeTenant();
        [$executive] = $this->makeUserWithRole($tenant, 'executive');
        [$operator] = $this->makeUserWithRole($tenant, 'operator', ['permissions' => ['forms' => ['F1']]]);
        [$platformAdmin] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);

        $this->assertTrue($this->service->can($executive, 'read', 'mold_project'));
        $this->assertTrue($this->service->can($operator, 'submit', 'F1'));
        $this->assertTrue($this->service->can($platformAdmin, 'switch', 'pack'));

        $this->expectException(InvalidArgumentException::class);
        PermissionName::fromAction('   ');
    }

    public function test_record_level_scope_participates_in_can_explain_and_authorize(): void
    {
        $tenant = $this->makeTenant();
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => ['entities' => ['mold_project' => ['read']]],
            'data_scope' => ['type' => 'self'],
        ]);

        $ownRecord = ['id' => 8, 'tenant_id' => $tenant->id, 'owner_id' => (int) $operator->id];
        $otherRecord = ['id' => 9, 'tenant_id' => $tenant->id, 'owner_id' => (int) $operator->id + 1000];

        $this->assertTrue($this->service->can($operator, 'entity:mold_project:read', 'mold_project', $ownRecord));
        $this->assertFalse($this->service->can($operator, 'entity:mold_project:read', 'mold_project', $otherRecord));
        $this->assertSame(
            'record_out_of_scope',
            $this->service->explain($operator, 'entity:mold_project:read', 'mold_project', $otherRecord)['reason'],
        );

        $this->expectException(RbacAccessDeniedException::class);
        $this->service->authorize($operator, 'entity:mold_project:read', 'mold_project', $otherRecord);
    }

    public function test_authorize_logs_denied_audit_and_throws_forbidden(): void
    {
        $tenant = $this->makeTenant();
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => ['entities' => ['mold_project' => ['read']], 'forms' => ['F1']],
            'data_scope' => ['type' => 'self'],
        ]);

        $this->service->authorize($operator, 'form:F1:submit', 'F1');
        $this->assertSame(0, OperationLog::query()->count());

        $record = ['id' => 7, 'tenant_id' => $tenant->id, 'owner_id' => (int) $operator->id];

        try {
            $this->service->authorize(
                $operator,
                'entity:mold_project:create',
                'mold_project',
                $record,
                ['route' => 'POST /api/v1/mold-projects'],
            );
            $this->fail('Expected RbacAccessDeniedException.');
        } catch (RbacAccessDeniedException $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('operator_entry_restricted', $e->reason);
            $this->assertSame('无权限', $e->getMessage());
        }

        $log = OperationLog::query()->where('action', 'access')->where('result', 'denied')->first();
        $this->assertInstanceOf(OperationLog::class, $log);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame($operator->id, $log->actor_id);
        $this->assertSame('mold_project', $log->object_type);
        $this->assertSame('7', $log->object_id);
        $this->assertSame('operator_entry_restricted', $log->reason);
        $this->assertSame('entity:mold_project:create', $log->after_json['permission'] ?? null);
        $this->assertSame('mold_project', $log->after_json['resource'] ?? null);
        $this->assertSame('7', $log->after_json['record_id'] ?? null);
        $this->assertSame('POST /api/v1/mold-projects', $log->after_json['route'] ?? null);
    }
}
