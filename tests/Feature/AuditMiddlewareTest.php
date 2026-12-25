<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\OperationLogger;
use App\Http\Middleware\AuditContextMiddleware;
use App\Http\Middleware\AuditIdentityMiddleware;
use App\Http\Middleware\RequestId;
use App\Models\OperationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use RuntimeException;
use Tests\Support\TestRouteAuthMiddleware;
use Tests\Support\TestTenantContextMiddleware;
use Tests\TestCase;

class AuditMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $contextSnapshot = function (): array {
            $context = app(AuditContext::class);

            return [
                'request_id' => $context->requestId(),
                'actor_type' => $context->actorType(),
                'actor_id' => $context->actorId(),
                'terminal' => $context->terminal(),
                'tenant_id' => $context->tenantId(),
                'pack_id' => $context->packId(),
                'pack_version' => $context->packVersion(),
                'ip' => $context->ip(),
                'source' => $context->source(),
            ];
        };

        Route::get('/_test/audit-context', fn () => response()->json($contextSnapshot()));
        Route::middleware('api')
            ->get('/api/v1/_test/audit-context', fn () => response()->json($contextSnapshot()));
        Route::middleware(['api', TestRouteAuthMiddleware::class, TestTenantContextMiddleware::class])
            ->get('/api/v1/_test/audit-pipeline', function () use ($contextSnapshot) {
                $log = app(OperationLogger::class)->log(
                    action: 'create',
                    objectType: 'pipeline_probe',
                    after: ['ok' => true],
                );

                return response()->json([
                    'context' => $contextSnapshot(),
                    'log_id' => $log->id,
                ]);
            });
        Route::middleware(['api', TestRouteAuthMiddleware::class, TestTenantContextMiddleware::class])
            ->get('/api/v1/_test/audit-pipeline-denied', function () {
                abort(403, 'Pipeline denied');
            });
        Route::get('/_test/denied', function () {
            abort(403, 'No module access');
        });
        Route::get('/_test/projects/{id}/export', fn () => response()->json(['message' => 'nope'], 403))
            ->name('projects.export');
        Route::get('/_test/unauthorized', function () {
            abort(401);
        });
    }

    public function test_populates_context_for_h5_api_and_pc_requests(): void
    {
        $this->withHeaders([
            'X-Request-Id' => 'ctx-trace-1',
            'X-Client' => 'h5',
        ])->getJson('/api/v1/_test/audit-context')
            ->assertOk()
            ->assertJson([
                'request_id' => 'ctx-trace-1',
                'actor_type' => 'system',
                'actor_id' => null,
                'terminal' => 'h5',
                'tenant_id' => 0,
                'pack_id' => null,
                'pack_version' => null,
                'ip' => '127.0.0.1',
                'source' => 'http',
            ]);

        $this->flushHeaders();
        $api = $this->getJson('/api/v1/_test/audit-context');
        $api->assertOk();
        $requestId = $api->headers->get('X-Request-Id');
        $this->assertIsString($requestId);
        $this->assertTrue(Str::isUuid($requestId));
        $api->assertJson([
            'request_id' => $requestId,
            'terminal' => 'api',
        ]);

        $this->getJson('/_test/audit-context')
            ->assertOk()
            ->assertJson(['terminal' => 'pc']);
    }

    public function test_middleware_reads_authenticated_user_and_shared_pack_context(): void
    {
        $user = User::factory()->make(['name' => 'Audit User']);
        $user->forceFill(['id' => 77]);
        $user->setAttribute('tenant_id', 5);

        Context::add([
            'pack_id' => 'MOLD',
            'pack_version' => '1.2.0',
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/_test/audit-context')
            ->assertOk()
            ->assertJson([
                'actor_type' => 'human',
                'actor_id' => 77,
                'tenant_id' => 5,
                'pack_id' => 'MOLD',
                'pack_version' => '1.2.0',
            ]);
    }

    public function test_middleware_reads_pack_from_request_attributes_and_uses_valid_request_id(): void
    {
        $transport = $this->app->make(AuditContextMiddleware::class);
        $identity = $this->app->make(AuditIdentityMiddleware::class);
        $request = Request::create('/api/v1/_test/pack', 'GET');
        $request->attributes->set('pack_id', 'TEXT');
        $request->attributes->set('pack_version', '2.0.0');
        $request->attributes->set('tenant_id', 9);
        $request->attributes->set(RequestId::ATTRIBUTE, 'attr-req-1');

        $response = $transport->handle($request, fn () => $identity->handle($request, fn () => response('ok')));

        $this->assertSame(200, $response->getStatusCode());

        $context = $this->app->make(AuditContext::class);
        $this->assertSame('attr-req-1', $context->requestId());
        $this->assertSame('TEXT', $context->packId());
        $this->assertSame('2.0.0', $context->packVersion());
        $this->assertSame(9, $context->tenantId());
        $this->assertSame('api', $context->terminal());
    }

    public function test_route_auth_and_tenant_context_after_global_middleware_are_captured(): void
    {
        $response = $this->withHeaders([
            'X-Request-Id' => 'pipeline-trace-1',
            'X-Client' => 'h5',
        ])->getJson('/api/v1/_test/audit-pipeline');

        $response->assertOk()->assertHeader('X-Request-Id', 'pipeline-trace-1');
        $response->assertJson([
            'context' => [
                'request_id' => 'pipeline-trace-1',
                'actor_type' => 'human',
                'actor_id' => 77,
                'tenant_id' => 7,
                'pack_id' => null,
                'pack_version' => null,
                'terminal' => 'h5',
                'ip' => '127.0.0.1',
                'source' => 'http',
            ],
        ]);

        $logId = $response->json('log_id');
        $this->assertIsInt($logId);
        $log = OperationLog::query()->findOrFail($logId);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame(77, $log->actor_id);
        // TestTenantContextMiddleware runs after AuditIdentityMiddleware; logger resolves its attributes late.
        $this->assertSame(9, $log->tenant_id);
        $this->assertSame('MOLD', $log->pack_id);
        $this->assertSame('1.2.0', $log->pack_version);
        $this->assertSame('h5', $log->terminal);
        $this->assertSame('pipeline-trace-1', $log->request_id);
        $this->assertSame('127.0.0.1', $log->ip);
        $this->assertSame('success', $log->result);

        $this->flushHeaders();
        $this->withHeaders(['X-Request-Id' => 'pipeline-deny-1'])
            ->getJson('/api/v1/_test/audit-pipeline-denied')
            ->assertForbidden()
            ->assertHeader('X-Request-Id', 'pipeline-deny-1');

        $denied = OperationLog::query()->where('request_id', 'pipeline-deny-1')->sole();
        $this->assertSame('denied', $denied->result);
        $this->assertSame('human', $denied->actor_type);
        $this->assertSame(77, $denied->actor_id);
        $this->assertSame(9, $denied->tenant_id);
        $this->assertSame('MOLD', $denied->pack_id);
        $this->assertSame('1.2.0', $denied->pack_version);
        $this->assertSame('api', $denied->terminal);
        $this->assertStringContainsString('Pipeline denied', (string) $denied->reason);
    }

    public function test_403_exception_response_writes_denied_audit_row(): void
    {
        $response = $this->withHeaders([
            'X-Request-Id' => 'deny-trace-1',
            'X-Client' => 'h5',
        ])->getJson('/_test/denied');

        $response->assertForbidden()->assertHeader('X-Request-Id', 'deny-trace-1');

        $log = OperationLog::query()->sole();
        $this->assertSame(0, $log->tenant_id);
        $this->assertSame('system', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame('h5', $log->terminal);
        $this->assertSame('get', $log->action);
        $this->assertSame('_test/denied', $log->object_type);
        $this->assertNull($log->object_id);
        $this->assertSame('denied', $log->result);
        $this->assertStringContainsString('No module access', (string) $log->reason);
        $this->assertSame('deny-trace-1', $log->request_id);
        $this->assertSame('127.0.0.1', $log->ip);
        $this->assertNull($log->before_json);
        $this->assertNull($log->after_json);
    }

    public function test_403_response_uses_route_name_and_id_parameter(): void
    {
        $this->getJson('/_test/projects/42/export')->assertForbidden();

        $log = OperationLog::query()->sole();
        $this->assertSame('projects.export', $log->object_type);
        $this->assertSame('42', $log->object_id);
        $this->assertSame('HTTP 403 Forbidden', $log->reason);
        $this->assertSame('denied', $log->result);
        $this->assertSame('get', $log->action);
    }

    public function test_401_response_writes_denied_audit_row(): void
    {
        $this->getJson('/_test/unauthorized')->assertUnauthorized();

        $log = OperationLog::query()->sole();
        $this->assertSame('denied', $log->result);
        $this->assertSame('get', $log->action);
        $this->assertStringContainsString('401', (string) $log->reason);
    }

    public function test_authenticated_denied_request_records_human_actor_and_tenant(): void
    {
        $user = User::factory()->make(['name' => 'Audit User']);
        $user->forceFill(['id' => 77]);
        $user->setAttribute('tenant_id', 5);

        $this->actingAs($user)->getJson('/_test/denied')->assertForbidden();

        $log = OperationLog::query()->sole();
        $this->assertSame('human', $log->actor_type);
        $this->assertSame(77, $log->actor_id);
        $this->assertSame(5, $log->tenant_id);
    }

    public function test_denial_logging_failure_does_not_mask_original_response(): void
    {
        $this->mock(OperationLogger::class, function (MockInterface $mock): void {
            $mock->shouldReceive('denied')->andThrow(new RuntimeException('audit storage unavailable'));
        });

        $this->getJson('/_test/denied')->assertForbidden();
        $this->assertSame(0, OperationLog::count());
    }

    public function test_healthz_does_not_write_operation_log_rows(): void
    {
        $this->getJson('/healthz')->assertOk();

        $this->assertSame(0, OperationLog::count());
    }
}
