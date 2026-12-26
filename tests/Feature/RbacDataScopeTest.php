<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\DataScope;
use App\Domain\Pack\SqlNaming;
use App\Models\SysOrg;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/RbacFixtures.php';

class RbacDataScopeTest extends TestCase
{
    use RbacFixtures, RefreshDatabase;

    private const FIELDS = ['id', 'tenant_id', 'owner_id', 'created_by', 'pm_id', 'org_id', 'title'];

    private const TENANT_TITLES = [
        'r1-owner-pm-A',
        'r2-created-by-A-same-dept',
        'r3-subtree',
        'r4-other-dept',
        'r5-unassigned',
        'r7-team-owned',
    ];

    private DataScope $scope;

    private SysTenant $tenant;

    private SysOrg $root;

    private SysOrg $deptA;

    private SysOrg $teamA1;

    private SysOrg $deptB;

    private SysUser $userA;

    private SysUser $userTeam;

    private SysUser $userB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scope = $this->app->make(DataScope::class);

        $physical = 'public.'.SqlNaming::quote(SqlNaming::physicalTable('rbac_scope_records'));
        DB::statement('drop table if exists '.$physical);
        DB::statement('create table '.$physical.' (
            id bigint generated always as identity primary key,
            tenant_id bigint not null,
            owner_id bigint,
            created_by bigint,
            pm_id bigint,
            org_id bigint,
            title varchar(64) not null
        )');

        $this->tenant = $this->makeTenant();
        $otherTenant = $this->makeTenant();

        $this->root = SysOrg::create([
            'tenant_id' => $this->tenant->id, 'code' => 'HQ', 'name' => 'HQ', 'path' => '/', 'status' => 'enabled',
        ]);
        $rootId = $this->root->id;

        $this->deptA = SysOrg::create([
            'tenant_id' => $this->tenant->id, 'parent_id' => $rootId, 'code' => 'A', 'name' => 'Dept A',
            'path' => "/{$rootId}/", 'status' => 'enabled',
        ]);
        $this->deptA->update(['path' => "/{$rootId}/{$this->deptA->id}/"]);

        $this->teamA1 = SysOrg::create([
            'tenant_id' => $this->tenant->id, 'parent_id' => $this->deptA->id, 'code' => 'A1', 'name' => 'Team A1',
            'path' => "/{$rootId}/{$this->deptA->id}/", 'status' => 'enabled',
        ]);
        $this->teamA1->update(['path' => "/{$rootId}/{$this->deptA->id}/{$this->teamA1->id}/"]);

        $this->deptB = SysOrg::create([
            'tenant_id' => $this->tenant->id, 'parent_id' => $rootId, 'code' => 'B', 'name' => 'Dept B',
            'path' => "/{$rootId}/", 'status' => 'enabled',
        ]);
        $this->deptB->update(['path' => "/{$rootId}/{$this->deptB->id}/"]);

        $this->userA = $this->makeUser($this->tenant, ['org_id' => $this->deptA->id]);
        $this->userTeam = $this->makeUser($this->tenant, ['org_id' => $this->teamA1->id]);
        $this->userB = $this->makeUser($this->tenant, ['org_id' => $this->deptB->id]);

        $a = $this->userA->id;
        $b = $this->userB->id;
        $t = $this->tenant->id;

        DB::table('rbac_scope_records')->insert([
            ['tenant_id' => $t, 'owner_id' => $a, 'created_by' => $b, 'pm_id' => $a, 'org_id' => $this->deptA->id, 'title' => 'r1-owner-pm-A'],
            ['tenant_id' => $t, 'owner_id' => $b, 'created_by' => $a, 'pm_id' => $b, 'org_id' => $this->deptA->id, 'title' => 'r2-created-by-A-same-dept'],
            ['tenant_id' => $t, 'owner_id' => $b, 'created_by' => $b, 'pm_id' => $b, 'org_id' => $this->teamA1->id, 'title' => 'r3-subtree'],
            ['tenant_id' => $t, 'owner_id' => $b, 'created_by' => $b, 'pm_id' => $b, 'org_id' => $this->deptB->id, 'title' => 'r4-other-dept'],
            ['tenant_id' => $t, 'owner_id' => $b, 'created_by' => $b, 'pm_id' => null, 'org_id' => $this->deptB->id, 'title' => 'r5-unassigned'],
            ['tenant_id' => $otherTenant->id, 'owner_id' => $a, 'created_by' => $b, 'pm_id' => $a, 'org_id' => $this->deptB->id, 'title' => 'r6-other-tenant'],
            ['tenant_id' => $t, 'owner_id' => $this->userTeam->id, 'created_by' => $b, 'pm_id' => $b, 'org_id' => $this->deptB->id, 'title' => 'r7-team-owned'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function grant(SysUser $user, string $archetype, array $overrides = []): void
    {
        $tenant = SysTenant::query()->findOrFail($user->tenant_id);
        $role = $this->makeRole($tenant, $archetype, $overrides);
        $this->assignRole($user, $role);
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function titles(SysUser $user, string $entity = 'mold_project', array $fields = self::FIELDS, string $action = 'read'): array
    {
        $query = DB::table('rbac_scope_records')->select('title')->orderBy('id');
        $this->scope->apply($query, $user, $entity, $fields, $action);

        return array_values(array_map(
            static function (mixed $title): string {
                return (string) $title;
            },
            $query->pluck('title')->all(),
        ));
    }

    public function test_all_scope_returns_only_current_tenant_records(): void
    {
        $this->grant($this->userA, 'domain_admin', ['data_scope' => ['type' => 'all']]);

        $this->assertSame(self::TENANT_TITLES, $this->titles($this->userA));
        $this->assertSame(self::TENANT_TITLES, $this->titles($this->userA, 'mold_project', ['id', 'owner_id']));

        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userB->id,
        ]));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id + 1000, 'owner_id' => $this->userA->id,
        ]));
    }

    public function test_self_scope_uses_configured_or_default_owner_fields(): void
    {
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'self', 'owner_field' => 'pm_id'],
        ]);
        $this->assertSame(['r1-owner-pm-A'], $this->titles($this->userA));
        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => $this->userA->id,
        ]));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => $this->userB->id, 'owner_id' => $this->userA->id,
        ]));

        $this->grant($this->userTeam, 'domain_admin', ['data_scope' => ['type' => 'self']]);
        $this->assertSame(['r7-team-owned'], $this->titles($this->userTeam));
        $this->assertTrue($this->scope->matchesRecord($this->userTeam, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userTeam->id,
        ]));
    }

    public function test_owner_or_org_scope_matches_owner_field_or_org_subtree(): void
    {
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'owner_or_org', 'owner_field' => 'pm_id', 'org_field' => 'org_id'],
        ]);
        $this->assertSame(
            ['r1-owner-pm-A', 'r2-created-by-A-same-dept', 'r3-subtree'],
            $this->titles($this->userA),
        );
        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => $this->userA->id, 'org_id' => $this->deptB->id,
        ]));
        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => $this->userB->id, 'org_id' => $this->teamA1->id,
        ]));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => $this->userB->id, 'org_id' => $this->deptB->id,
        ]));

        $this->grant($this->userTeam, 'domain_admin', [
            'data_scope' => ['type' => 'owner_or_org', 'owner_field' => 'pm_id', 'org_field' => 'org_id'],
        ]);
        $this->assertSame(['r3-subtree'], $this->titles($this->userTeam));
    }

    public function test_org_tree_scope_uses_sys_org_path_prefix_and_own_dept_alias(): void
    {
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'org_tree', 'org_field' => 'org_id'],
        ]);
        $this->assertSame(
            ['r1-owner-pm-A', 'r2-created-by-A-same-dept', 'r3-subtree'],
            $this->titles($this->userA),
        );

        $this->grant($this->userTeam, 'domain_admin', ['data_scope' => ['type' => 'own_dept']]);
        $this->assertSame(['r3-subtree'], $this->titles($this->userTeam));
        $this->assertTrue($this->scope->matchesRecord($this->userTeam, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'org_id' => $this->teamA1->id,
        ]));
        $this->assertFalse($this->scope->matchesRecord($this->userTeam, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'org_id' => $this->deptA->id,
        ]));
    }

    public function test_dynamic_rules_match_entity_action_owner_and_self_assign(): void
    {
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'dynamic'],
            'dynamic_rules' => [
                ['entity' => 'mold_project', 'owner_field' => 'owner_id', 'actions' => ['read'], 'allow_self_assign' => false],
                ['entity' => 'mold_project', 'owner_field' => 'pm_id', 'actions' => ['update'], 'allow_self_assign' => true],
                ['entity' => 'other_entity', 'owner_field' => 'owner_id', 'actions' => ['read']],
            ],
        ]);

        $this->assertSame(['r1-owner-pm-A'], $this->titles($this->userA, 'mold_project', self::FIELDS, 'read'));
        $this->assertSame(['r1-owner-pm-A', 'r5-unassigned'], $this->titles($this->userA, 'mold_project', self::FIELDS, 'update'));
        $this->assertSame([], $this->titles($this->userA, 'mold_project', self::FIELDS, 'delete'));
        $this->assertSame(['r1-owner-pm-A'], $this->titles($this->userA, 'other_entity', self::FIELDS, 'read'));
        $this->assertSame([], $this->titles($this->userA, 'unknown_entity', self::FIELDS, 'read'));

        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userA->id,
        ], 'read'));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => null,
        ], 'read'));
        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'pm_id' => null,
        ], 'update'));
    }

    public function test_multi_role_scope_union_and_readonly_write_exclusion(): void
    {
        $this->grant($this->userA, 'observer', ['data_scope' => ['type' => 'all']]);
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'self', 'owner_field' => 'pm_id'],
        ]);

        $this->assertSame(self::TENANT_TITLES, $this->titles($this->userA, 'mold_project', self::FIELDS, 'read'));
        $this->assertSame(['r1-owner-pm-A'], $this->titles($this->userA, 'mold_project', self::FIELDS, 'update'));
    }

    public function test_operator_scope_is_forced_to_self_and_excluded_from_write_scope(): void
    {
        $this->grant($this->userA, 'operator', ['data_scope' => ['type' => 'all']]);
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'self', 'owner_field' => 'pm_id'],
        ]);

        $this->assertSame(
            ['r1-owner-pm-A', 'r2-created-by-A-same-dept'],
            $this->titles($this->userA, 'mold_project', self::FIELDS, 'read'),
        );
        $this->assertSame(['r1-owner-pm-A'], $this->titles($this->userA, 'mold_project', self::FIELDS, 'update'));
    }

    public function test_empty_scope_and_inactive_status_deny_access(): void
    {
        $this->grant($this->userA, 'domain_admin', ['data_scope' => []]);
        $this->assertSame([], $this->titles($this->userA));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userA->id,
        ]));

        $this->grant($this->userTeam, 'domain_admin', ['data_scope' => ['type' => 'nonsense']]);
        $this->assertSame([], $this->titles($this->userTeam));

        [$disabled] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'data_scope' => ['type' => 'all'],
        ], ['status' => 'disabled']);
        $this->assertSame([], $this->titles($disabled));

        [$locked] = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'data_scope' => ['type' => 'all'],
        ], ['locked_until' => now()->addMinutes(10)]);
        $this->assertSame([], $this->titles($locked));

        $this->grant($this->userB, 'domain_admin', [
            'data_scope' => ['type' => 'self'],
        ]);
        $this->assertSame([], $this->titles($this->userB, 'mold_project', ['id', 'title']));
    }

    public function test_tenant_status_guards_read_and_write_scope(): void
    {
        $this->grant($this->userA, 'domain_admin', ['data_scope' => ['type' => 'all']]);

        $this->tenant->update(['status' => 'frozen']);
        $this->assertSame(self::TENANT_TITLES, $this->titles($this->userA, 'mold_project', self::FIELDS, 'read'));
        $this->assertSame([], $this->titles($this->userA, 'mold_project', self::FIELDS, 'update'));
        $this->assertTrue($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userA->id,
        ], 'read'));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userA->id,
        ], 'update'));

        $this->tenant->update(['status' => 'terminated']);
        $this->assertSame([], $this->titles($this->userA));

        $this->tenant->update(['status' => 'provisioning']);
        $this->assertSame([], $this->titles($this->userA, 'mold_project', ['id', 'owner_id', 'created_by', 'pm_id', 'org_id', 'title'], 'update'));
        $this->assertFalse($this->scope->matchesRecord($this->userA, 'mold_project', [
            'tenant_id' => $this->tenant->id, 'owner_id' => $this->userA->id,
        ], 'read'));
    }

    public function test_identifiers_and_like_prefix_are_safe_against_injection(): void
    {
        $this->grant($this->userA, 'domain_admin', [
            'data_scope' => ['type' => 'self', 'owner_field' => 'owner_id = 1 OR 1=1 --'],
        ]);
        $this->assertSame(
            ['r1-owner-pm-A', 'r2-created-by-A-same-dept'],
            $this->titles($this->userA, 'mold_project', ['id', 'owner_id', 'created_by', 'pm_id', 'org_id) OR 1=1 --', 'title']),
        );

        $this->grant($this->userTeam, 'domain_admin', [
            'data_scope' => ['type' => 'dynamic'],
            'dynamic_rules' => [
                ['entity' => 'mold_project', 'owner_field' => 'owner_id) OR (1=1', 'actions' => ['read']],
            ],
        ]);
        $this->assertSame([], $this->titles($this->userTeam));

        $percentOrg = SysOrg::create([
            'tenant_id' => $this->tenant->id, 'parent_id' => $this->root->id, 'code' => 'PCT', 'name' => 'Percent',
            'path' => "/{$this->root->id}/%/", 'status' => 'enabled',
        ]);
        $percentUser = $this->makeUser($this->tenant, ['org_id' => $percentOrg->id]);
        DB::table('rbac_scope_records')->insert([
            ['tenant_id' => $this->tenant->id, 'owner_id' => $this->userB->id, 'created_by' => $this->userB->id, 'pm_id' => $this->userB->id, 'org_id' => $percentOrg->id, 'title' => 'r8-percent-org'],
        ]);
        $this->grant($percentUser, 'domain_admin', ['data_scope' => ['type' => 'org_tree']]);
        $this->assertSame(['r8-percent-org'], $this->titles($percentUser));
    }
}
