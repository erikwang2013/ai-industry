<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use App\Domain\Approval\ApprovalRouter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ApprovalFixtures;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';

class ApprovalRouterTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    private ApprovalRouter $router;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApproval();
        $this->router = $this->app->make(ApprovalRouter::class);
    }

    public function test_resolve_matches_first_route_in_order_and_normalizes_config(): void
    {
        $tenant = $this->makeApprovalTenant();
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [
                ['when' => ['change_type' => ['pause', 'terminate'], 'affects_delivery' => true], 'approvers' => ['role:R1'], 'fallback' => 'user:11'],
                ['when' => ['change_type' => ['pause', 'terminate']], 'approvers' => ['role:R2']],
                ['default' => true, 'approvers' => ['role:R8']],
            ],
            'fallback' => 'user:12',
            'timeout' => ['remind_after_minutes' => 1440, 'escalate_after_minutes' => 2880, 'escalate_to' => 'role:R1'],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ]);

        $first = $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'pause', 'affects_delivery' => true]);
        $this->assertSame(0, $first['route_index']);
        $this->assertSame(['role:R1'], $first['approvers']);
        $this->assertSame('user:11', $first['fallback']);
        $this->assertSame(['remind_after_minutes' => 1440, 'escalate_after_minutes' => 2880, 'escalate_to' => 'role:R1'], $first['timeout']);
        $this->assertTrue($first['allow_transfer']);
        $this->assertTrue($first['allow_withdraw']);

        $second = $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'terminate']);
        $this->assertSame(1, $second['route_index']);
        $this->assertSame(['role:R2'], $second['approvers']);
        $this->assertSame('user:12', $second['fallback']);

        $default = $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'resume']);
        $this->assertSame(2, $default['route_index']);
        $this->assertSame(['role:R8'], $default['approvers']);
        $this->assertSame('user:12', $default['fallback']);
    }

    public function test_route_config_defaults_allow_flags_true_and_timeout_nulls(): void
    {
        $tenant = $this->makeApprovalTenant();
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [
                ['default' => true, 'approvers' => ['role:R1']],
            ],
        ]);

        $config = $this->router->routeConfig($tenant->id, 'change_order');
        $this->assertTrue($config['allow_transfer']);
        $this->assertTrue($config['allow_withdraw']);
        $this->assertSame(['remind_after_minutes' => null, 'escalate_after_minutes' => null, 'escalate_to' => null], $config['timeout']);
        $this->assertNull($config['fallback']);

        $this->setRoute($tenant->id, 'strict_flow', [
            'routes' => [
                ['default' => true, 'approvers' => ['role:R1']],
            ],
            'allow_transfer' => false,
            'allow_withdraw' => false,
            'timeout' => ['remind_after_minutes' => 30.5],
        ]);

        $strict = $this->router->resolve($tenant->id, 'strict_flow');
        $this->assertFalse($strict['allow_transfer']);
        $this->assertFalse($strict['allow_withdraw']);
        $this->assertSame(30.5, $strict['timeout']['remind_after_minutes']);
        $this->assertNull($strict['timeout']['escalate_after_minutes']);
        $this->assertNull($strict['timeout']['escalate_to']);
    }

    public function test_when_matching_is_type_safe_and_requires_top_level_fields(): void
    {
        $tenant = $this->makeApprovalTenant();
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [
                ['when' => ['flag' => true], 'approvers' => ['user:1']],
                ['when' => ['level' => 2], 'approvers' => ['user:2']],
                ['when' => ['changes' => ['a', 'b']], 'approvers' => ['user:3']],
                ['when' => ['name' => 'urgent'], 'approvers' => ['user:4']],
                ['default' => true, 'approvers' => ['user:9']],
            ],
        ]);

        $this->assertSame(0, $this->router->resolve($tenant->id, 'change_order', ['flag' => true])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', ['flag' => 1])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', ['flag' => 'true'])['route_index']);
        $this->assertSame(1, $this->router->resolve($tenant->id, 'change_order', ['level' => 2])['route_index']);
        $this->assertSame(1, $this->router->resolve($tenant->id, 'change_order', ['level' => 2.0])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', ['level' => '2'])['route_index']);
        $this->assertSame(2, $this->router->resolve($tenant->id, 'change_order', ['changes' => 'b'])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', ['changes' => 'c'])['route_index']);
        $this->assertSame(3, $this->router->resolve($tenant->id, 'change_order', ['name' => 'urgent'])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', [])['route_index']);
        $this->assertSame(4, $this->router->resolve($tenant->id, 'change_order', ['nested' => ['flag' => true]])['route_index']);
    }

    public function test_resolve_requires_all_when_fields_and_supports_numeric_list_membership(): void
    {
        $tenant = $this->makeApprovalTenant();
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [
                ['when' => ['change_type' => 'pause', 'affects_delivery' => true], 'approvers' => ['user:1']],
                ['when' => ['amount' => [100, 200.5]], 'approvers' => ['user:2']],
                ['default' => true, 'approvers' => ['user:9']],
            ],
        ]);

        $this->assertSame(0, $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'pause', 'affects_delivery' => true])['route_index']);
        $this->assertSame(2, $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'pause'])['route_index']);
        $this->assertSame(2, $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'pause', 'affects_delivery' => false])['route_index']);
        $this->assertSame(1, $this->router->resolve($tenant->id, 'change_order', ['amount' => 100])['route_index']);
        $this->assertSame(1, $this->router->resolve($tenant->id, 'change_order', ['amount' => 200.5])['route_index']);
        $this->assertSame(2, $this->router->resolve($tenant->id, 'change_order', ['amount' => 201])['route_index']);
    }

    public function test_resolve_throws_for_missing_unmatched_or_invalid_config(): void
    {
        $tenant = $this->makeApprovalTenant();

        $missing = $this->assertApprovalError(
            ApprovalException::ROUTE_NOT_FOUND,
            422,
            fn () => $this->router->resolve($tenant->id, 'change_order'),
            ['business_type', 'reason'],
        );
        $this->assertSame('config_missing', $missing->errors['reason']);

        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [
                ['when' => ['change_type' => 'pause'], 'approvers' => ['user:1']],
            ],
            'fallback' => 'user:1',
        ]);
        $unmatched = $this->assertApprovalError(
            ApprovalException::ROUTE_NOT_FOUND,
            422,
            fn () => $this->router->resolve($tenant->id, 'change_order', ['change_type' => 'resume']),
        );
        $this->assertSame('no_matching_route', $unmatched->errors['reason']);

        $this->assertApprovalError(
            ApprovalException::VALIDATION_FAILED,
            422,
            fn () => $this->router->resolve($tenant->id, 'Bad-Type'),
            ['business_type'],
        );
    }

    public function test_route_lookup_prefers_tenant_scope_and_uses_tenant_current_pack(): void
    {
        $tenant = $this->makeApprovalTenant(['current_pack_id' => 'MOLD']);
        $mold = ['routes' => [['default' => true, 'approvers' => ['user:11']]]];
        $text = ['routes' => [['default' => true, 'approvers' => ['user:22']]]];
        $tenantWide = ['routes' => [['default' => true, 'approvers' => ['user:33']]]];

        $this->setPackRoute($tenant->id, 'MOLD', 'change_order', $mold);
        $this->setPackRoute($tenant->id, 'TEXT', 'change_order', $text);

        $this->assertSame(['user:11'], $this->router->resolve($tenant->id, 'change_order')['approvers']);
        $this->assertSame(['user:22'], $this->router->resolve($tenant->id, 'change_order', [], 'TEXT')['approvers']);

        $this->setRoute($tenant->id, 'change_order', $tenantWide);
        $this->assertSame(['user:33'], $this->router->resolve($tenant->id, 'change_order')['approvers']);
        $this->assertSame(['user:33'], $this->router->resolve($tenant->id, 'change_order', [], 'TEXT')['approvers']);
    }

    public function test_resolve_approver_orders_role_candidates_by_id_and_excludes_submitter(): void
    {
        $tenant = $this->makeApprovalTenant();
        [$submitter, $role] = $this->makeRoleUser($tenant, 'R1');
        [$locked] = $this->makeRoleUser($tenant, 'R1', [], ['locked_until' => CarbonImmutable::now()->addHour()]);
        [$disabled] = $this->makeRoleUser($tenant, 'R1', [], ['status' => 'disabled']);
        [$approver] = $this->makeRoleUser($tenant, 'R1');
        [$later] = $this->makeRoleUser($tenant, 'R1');
        $fallback = $this->makeApprovalUser($tenant);

        $route = ['approvers' => ['role:R1'], 'fallback' => 'user:'.$fallback->id];
        $resolved = $this->router->resolveApprover($submitter, $route);

        $this->assertSame((int) $approver->id, $resolved['approver_id']);
        $this->assertSame('role:R1', $resolved['approver_ref']);
        $this->assertSame('route', $resolved['source']);
        $this->assertNotSame((int) $submitter->id, $resolved['approver_id']);
        $this->assertNotSame((int) $locked->id, $resolved['approver_id']);
        $this->assertNotSame((int) $disabled->id, $resolved['approver_id']);
        $this->assertNotSame((int) $later->id, $resolved['approver_id']);

        $explicit = $this->router->resolveApprover($submitter, ['approvers' => ['user:'.$later->id], 'fallback' => null]);
        $this->assertSame((int) $later->id, $explicit['approver_id']);
        $this->assertSame('user:'.$later->id, $explicit['approver_ref']);
        $this->assertSame('route', $explicit['source']);
        $this->assertSame((int) $role->id, (int) $role->fresh()->id);
    }

    public function test_resolve_approver_skips_disabled_role_and_uses_fallback(): void
    {
        $tenant = $this->makeApprovalTenant();
        $submitter = $this->makeApprovalUser($tenant);
        $this->makeRoleUser($tenant, 'R_OFF', ['enabled' => false]);
        $fallback = $this->makeApprovalUser($tenant);

        $route = ['approvers' => ['dept:D1', 'role:R_OFF'], 'fallback' => 'user:'.$fallback->id];
        $resolved = $this->router->resolveApprover($submitter, $route);

        $this->assertSame((int) $fallback->id, $resolved['approver_id']);
        $this->assertSame('user:'.$fallback->id, $resolved['approver_ref']);
        $this->assertSame('fallback', $resolved['source']);
    }

    public function test_top_level_fallback_approver_id_is_normalized(): void
    {
        $tenant = $this->makeApprovalTenant();
        $fallback = $this->makeApprovalUser($tenant);
        $this->setRoute($tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:MISSING']]],
            'fallback_approver_id' => (int) $fallback->id,
        ]);

        $resolved = $this->router->resolve($tenant->id, 'change_order');
        $this->assertSame('user:'.$fallback->id, $resolved['fallback']);

        $submitter = $this->makeApprovalUser($tenant);
        $approver = $this->router->resolveApprover($submitter, $resolved);
        $this->assertSame((int) $fallback->id, $approver['approver_id']);
        $this->assertSame('fallback', $approver['source']);
    }

    public function test_resolve_approver_never_resolves_cross_tenant_users(): void
    {
        $tenant = $this->makeApprovalTenant();
        $other = $this->makeApprovalTenant();
        $submitter = $this->makeApprovalUser($tenant);
        [$otherUser] = $this->makeRoleUser($other, 'R1');

        $route = ['approvers' => ['role:R1', 'user:'.$otherUser->id], 'fallback' => null];
        $this->assertApprovalError(
            ApprovalException::APPROVER_UNAVAILABLE,
            422,
            fn () => $this->router->resolveApprover($submitter, $route),
            ['ref', 'reason'],
        );
    }

    public function test_self_only_approver_raises_self_approval_forbidden(): void
    {
        $tenant = $this->makeApprovalTenant();
        [$submitter] = $this->makeRoleUser($tenant, 'R1');

        $byRole = $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->router->resolveApprover($submitter, ['approvers' => ['role:R1'], 'fallback' => null]),
            ['reason'],
        );
        $this->assertSame('self_approval', $byRole->errors['reason']);

        $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->router->resolveApprover($submitter, ['approvers' => ['user:'.$submitter->id], 'fallback' => null]),
        );

        $this->assertApprovalError(
            ApprovalException::SELF_APPROVAL_FORBIDDEN,
            422,
            fn () => $this->router->resolveApprover($submitter, ['approvers' => ['role:R1'], 'fallback' => 'user:'.$submitter->id]),
        );
    }

    public function test_unavailable_approver_raises_approver_unavailable(): void
    {
        $tenant = $this->makeApprovalTenant();
        $submitter = $this->makeApprovalUser($tenant);
        $this->makeRoleUser($tenant, 'R_OFF', ['enabled' => false]);

        $exception = $this->assertApprovalError(
            ApprovalException::APPROVER_UNAVAILABLE,
            422,
            fn () => $this->router->resolveApprover($submitter, ['approvers' => ['role:R_OFF'], 'fallback' => 'user:999999']),
            ['ref', 'reason'],
        );
        $this->assertSame('role:R_OFF', $exception->errors['ref']);
    }
}
