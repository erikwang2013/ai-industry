<?php

namespace Tests\Feature;

use App\Domain\Audit\OperationLogger;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantContextMiddleware;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\SetTenantAttributeMiddleware;
use Tests\Support\TenantAuthenticatable;
use Tests\Support\TestAuthTenantMiddleware;
use Tests\TestCase;

class TenantContextMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        TestAuthTenantMiddleware::$tenantId = 7;
        TestAuthTenantMiddleware::$userId = 77;

        Route::middleware(['api', 'tenant'])->get('/api/v1/_test/tenant-context', function (Request $request) {
            $context = app(TenantContext::class);

            return response()->json([
                'tenant_id' => $context->tenantId(),
                'tenant_status' => $context->tenant()?->status,
                'attr_tenant_id' => $request->attributes->get('tenant_id'),
                'attr_pack_id' => $request->attributes->get('pack_id'),
                'attr_pack_version' => $request->attributes->get('pack_version'),
                'context_tenant_id' => Context::get('tenant_id'),
                'context_pack_id' => Context::get('pack_id'),
                'context_pack_version' => Context::get('pack_version'),
            ]);
        });

        Route::middleware(['api', 'tenant'])->get('/api/v1/_test/tenant-audit', function () {
            $log = app(OperationLogger::class)->log(
                action: 'read_sensitive',
                objectType: 'tenant_probe',
            );

            return response()->json(['log_id' => $log->id]);
        });

        Route::match(['post', 'put', 'patch', 'delete'], '/api/v1/_test/tenant-write', fn () => response()->json(['written' => true]))
            ->middleware(['api', 'tenant']);

        Route::middleware(['api', 'tenant'])->post('/api/v1/auth/logout', fn () => response()->json(['logged_out' => true]));

        Route::middleware(['api', SetTenantAttributeMiddleware::class, 'tenant'])
            ->get('/api/v1/_test/tenant-platform-admin', fn (Request $request) => response()->json([
                'tenant_id' => app(TenantContext::class)->tenantId(),
                'attr_tenant_id' => $request->attributes->get('tenant_id'),
                'attr_pack_id' => $request->attributes->get('pack_id'),
                'context_tenant_id' => Context::get('tenant_id'),
                'context_pack_id' => Context::get('pack_id'),
                'context_pack_version' => Context::get('pack_version'),
            ]));

        Route::middleware(['api', 'tenant', TestAuthTenantMiddleware::class])
            ->get('/api/v1/_test/tenant-route-auth', fn () => response()->json([
                'tenant_id' => app(TenantContext::class)->tenantId(),
            ]));
    }

    protected function tearDown(): void
    {
        TestAuthTenantMiddleware::$tenantId = 7;
        TestAuthTenantMiddleware::$userId = 77;

        parent::tearDown();
    }

    private function makeTenant(string $status = 'active'): SysTenant
    {
        return SysTenant::create([
            'tenant_code' => 't_'.Str::lower(Str::random(8)),
            'name' => 'Tenant '.$status,
            'status' => $status,
        ]);
    }

    private function bindPack(SysTenant $tenant, string $packId = 'MOLD', string $version = '1.0.0', string $status = 'active'): TenantPackBinding
    {
        return TenantPackBinding::create([
            'tenant_id' => $tenant->id,
            'pack_id' => $packId,
            'pack_version' => $version,
            'binding_status' => $status,
            'schema_name' => 'tenant_'.$tenant->id,
        ]);
    }

    public function test_active_tenant_and_active_pack_are_published_to_attributes_context_and_audit(): void
    {
        $tenant = $this->makeTenant('active');
        $this->bindPack($tenant, 'MOLD', '1.0.0');
        $user = new TenantAuthenticatable(21, $tenant->id);

        $response = $this->actingAs($user)
            ->withHeaders(['X-Request-Id' => 'tenant-ctx-1'])
            ->getJson('/api/v1/_test/tenant-context');

        $response->assertOk()
            ->assertHeader('X-Request-Id', 'tenant-ctx-1')
            ->assertJson([
                'tenant_id' => $tenant->id,
                'tenant_status' => 'active',
                'attr_tenant_id' => $tenant->id,
                'attr_pack_id' => 'MOLD',
                'attr_pack_version' => '1.0.0',
                'context_tenant_id' => $tenant->id,
                'context_pack_id' => 'MOLD',
                'context_pack_version' => '1.0.0',
            ]);

        $audit = $this->withHeaders(['X-Request-Id' => 'tenant-audit-1'])
            ->getJson('/api/v1/_test/tenant-audit');

        $audit->assertOk();
        $log = OperationLog::query()->findOrFail($audit->json('log_id'));
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame(21, $log->actor_id);
        $this->assertSame('MOLD', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertSame('read_sensitive', $log->action);
        $this->assertSame('tenant_probe', $log->object_type);
        $this->assertSame('tenant-audit-1', $log->request_id);
        $this->assertSame('success', $log->result);
    }

    public function test_tenant_without_active_binding_leaves_pack_unset(): void
    {
        $tenant = $this->makeTenant('active');
        $this->bindPack($tenant, 'ARCHIVED', '0.9.0', 'archived');
        $user = new TenantAuthenticatable(22, $tenant->id);

        $this->actingAs($user)
            ->getJson('/api/v1/_test/tenant-context')
            ->assertOk()
            ->assertJson([
                'tenant_id' => $tenant->id,
                'attr_tenant_id' => $tenant->id,
                'attr_pack_id' => null,
                'attr_pack_version' => null,
                'context_tenant_id' => $tenant->id,
                'context_pack_id' => null,
                'context_pack_version' => null,
            ]);

        $audit = $this->actingAs($user)->getJson('/api/v1/_test/tenant-audit')->assertOk();
        $log = OperationLog::query()->findOrFail($audit->json('log_id'));
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertNull($log->pack_id);
        $this->assertNull($log->pack_version);
    }

    public function test_frozen_tenant_allows_reads_and_rejects_writes_with_423_envelope(): void
    {
        $tenant = $this->makeTenant('frozen');
        $this->bindPack($tenant, 'MOLD', '1.1.0');
        $this->actingAs(new TenantAuthenticatable(23, $tenant->id));

        $this->withHeaders(['X-Request-Id' => 'frozen-read-1'])
            ->getJson('/api/v1/_test/tenant-context')
            ->assertOk()
            ->assertJson([
                'tenant_id' => $tenant->id,
                'tenant_status' => 'frozen',
                'context_pack_id' => 'MOLD',
            ]);

        foreach (['post' => 'postJson', 'put' => 'putJson', 'patch' => 'patchJson', 'delete' => 'deleteJson'] as $method => $helper) {
            $requestId = 'frozen-'.$method.'-1';
            $response = $this->withHeaders(['X-Request-Id' => $requestId])
                ->{$helper}('/api/v1/_test/tenant-write', []);

            $response->assertStatus(423)
                ->assertHeader('X-Request-Id', $requestId)
                ->assertJson([
                    'code' => 'TENANT_FROZEN',
                    'message' => 'Tenant is frozen; write operations are not allowed.',
                    'request_id' => $requestId,
                ]);
            $this->assertSame(['code', 'message', 'request_id'], array_keys($response->json()));

            $log = OperationLog::query()->where('request_id', $requestId)->sole();
            $this->assertSame('denied', $log->result);
            $this->assertSame($tenant->id, $log->tenant_id);
            $this->assertSame('human', $log->actor_type);
            $this->assertSame(23, $log->actor_id);
            $this->assertSame('MOLD', $log->pack_id);
            $this->assertSame('1.1.0', $log->pack_version);
            $this->assertSame($method, $log->action);
            $this->assertSame('api/v1/_test/tenant-write', $log->object_type);
            $this->assertStringContainsString('423', (string) $log->reason);
        }

        $this->postJson('/api/v1/auth/logout')
            ->assertOk()
            ->assertJson(['logged_out' => true]);
    }

    public function test_terminated_tenant_is_rejected_with_403_envelope_and_denied_audit(): void
    {
        $tenant = $this->makeTenant('terminated');
        $this->actingAs(new TenantAuthenticatable(24, $tenant->id));

        $response = $this->withHeaders(['X-Request-Id' => 'terminated-req-1'])
            ->getJson('/api/v1/_test/tenant-context');

        $response->assertStatus(403)
            ->assertHeader('X-Request-Id', 'terminated-req-1')
            ->assertJson([
                'code' => 'TENANT_TERMINATED',
                'message' => 'Tenant has been terminated.',
                'request_id' => 'terminated-req-1',
            ]);
        $this->assertSame(['code', 'message', 'request_id'], array_keys($response->json()));

        $log = OperationLog::query()->where('request_id', 'terminated-req-1')->sole();
        $this->assertSame('denied', $log->result);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame(24, $log->actor_id);
        $this->assertStringContainsString('403', (string) $log->reason);
    }

    public function test_missing_tenant_returns_403_tenant_not_found(): void
    {
        $this->actingAs(new TenantAuthenticatable(25, 999999));

        $this->withHeaders(['X-Request-Id' => 'missing-tenant-1'])
            ->getJson('/api/v1/_test/tenant-context')
            ->assertStatus(403)
            ->assertHeader('X-Request-Id', 'missing-tenant-1')
            ->assertJson([
                'code' => 'TENANT_NOT_FOUND',
                'message' => 'Tenant not found.',
                'request_id' => 'missing-tenant-1',
            ]);

        $log = OperationLog::query()->where('request_id', 'missing-tenant-1')->sole();
        $this->assertSame('denied', $log->result);
        $this->assertSame(999999, $log->tenant_id);
        $this->assertSame(25, $log->actor_id);
    }

    public function test_platform_admin_missing_target_tenant_is_recorded_as_denied_for_requested_tenant(): void
    {
        $adminTenant = $this->makeTenant('active');
        $this->actingAs(new TenantAuthenticatable(33, $adminTenant->id));

        $this->withHeaders([
            'X-Request-Id' => 'missing-platform-tenant-1',
            'X-Test-Tenant' => '999999',
        ])->getJson('/api/v1/_test/tenant-platform-admin')
            ->assertStatus(403)
            ->assertHeader('X-Request-Id', 'missing-platform-tenant-1')
            ->assertJson([
                'code' => 'TENANT_NOT_FOUND',
                'message' => 'Tenant not found.',
                'request_id' => 'missing-platform-tenant-1',
            ]);

        $log = OperationLog::query()->where('request_id', 'missing-platform-tenant-1')->sole();
        $this->assertSame('denied', $log->result);
        $this->assertSame(999999, $log->tenant_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame(33, $log->actor_id);
        $this->assertStringContainsString('403', (string) $log->reason);
    }

    public function test_unauthenticated_and_tenantless_requests_pass_through_without_db_queries(): void
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->getJson('/api/v1/_test/tenant-context')
            ->assertOk()
            ->assertJson([
                'tenant_id' => null,
                'attr_tenant_id' => null,
                'context_tenant_id' => null,
            ]);

        $this->actingAs(new TenantAuthenticatable(26, null))
            ->getJson('/api/v1/_test/tenant-context')
            ->assertOk()
            ->assertJson([
                'tenant_id' => null,
                'attr_tenant_id' => null,
                'context_tenant_id' => null,
            ]);

        $this->assertSame([], $queries);
        $this->assertNull($this->app->make(TenantContext::class)->tenantId());
    }

    public function test_healthz_never_touches_database_even_with_tenant_user(): void
    {
        $terminated = $this->makeTenant('terminated');
        $this->actingAs(new TenantAuthenticatable(27, $terminated->id));
        $middleware = $this->app->make(TenantContextMiddleware::class);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $request = Request::create('/healthz', 'GET');
        $response = $middleware->handle($request, fn () => response('ok'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $queries);
        $this->assertNull($this->app->make(TenantContext::class)->tenantId());
    }

    public function test_route_auth_middleware_runs_before_tenant_middleware(): void
    {
        $tenant = $this->makeTenant('active');
        TestAuthTenantMiddleware::$tenantId = $tenant->id;
        TestAuthTenantMiddleware::$userId = 77;

        $this->getJson('/api/v1/_test/tenant-route-auth')
            ->assertOk()
            ->assertJson(['tenant_id' => $tenant->id]);
    }

    public function test_trusted_tenant_attribute_overrides_user_tenant_for_platform_admin_flow(): void
    {
        $userTenant = $this->makeTenant('active');
        $target = $this->makeTenant('active');
        $this->bindPack($target, 'TEXT', '2.0.0');
        $this->actingAs(new TenantAuthenticatable(31, $userTenant->id));

        $this->withHeaders([
            'X-Request-Id' => 'platform-admin-1',
            'X-Test-Tenant' => (string) $target->id,
        ])->getJson('/api/v1/_test/tenant-platform-admin')
            ->assertOk()
            ->assertJson([
                'tenant_id' => $target->id,
                'attr_tenant_id' => $target->id,
                'attr_pack_id' => 'TEXT',
                'context_tenant_id' => $target->id,
                'context_pack_id' => 'TEXT',
                'context_pack_version' => '2.0.0',
            ]);
    }

    public function test_x_tenant_id_header_is_never_trusted(): void
    {
        $userTenant = $this->makeTenant('active');
        $other = $this->makeTenant('active');
        $this->actingAs(new TenantAuthenticatable(32, $userTenant->id));

        $this->withHeaders(['X-Tenant-Id' => (string) $other->id])
            ->getJson('/api/v1/_test/tenant-context')
            ->assertOk()
            ->assertJson([
                'tenant_id' => $userTenant->id,
                'context_tenant_id' => $userTenant->id,
            ]);
    }
}
