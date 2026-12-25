<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\OperationLogger;
use App\Http\Middleware\RequestId;
use App\Models\OperationLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class OperationLoggerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Route::post('/api/v1/_test/audit', function (Request $request) {
            $log = app(OperationLogger::class)->log(
                action: 'create',
                objectType: 'audit_probe',
                after: ['note' => $request->input('note')],
            );

            return response()->json(['id' => $log->id]);
        });
    }

    public function test_log_writes_all_b12_fields_with_context_defaults(): void
    {
        $log = $this->app->make(OperationLogger::class)->log(
            action: 'create',
            objectType: 'mold_project',
            objectId: '42',
            before: ['status' => 'draft'],
            after: ['status' => 'active'],
            relatedApprovalId: 7,
            businessNo: 'PRJ-001',
        )->refresh();

        $this->assertTrue($log->exists);
        $this->assertSame(0, $log->tenant_id);
        $this->assertSame('system', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame('service', $log->terminal);
        $this->assertSame('create', $log->action);
        $this->assertSame('mold_project', $log->object_type);
        $this->assertSame('42', $log->object_id);
        $this->assertSame(['status' => 'draft'], $log->before_json);
        $this->assertSame(['status' => 'active'], $log->after_json);
        $this->assertTrue(RequestId::isValid($log->request_id));
        $this->assertTrue(Str::isUuid($log->request_id));
        $this->assertNull($log->pack_id);
        $this->assertNull($log->pack_version);
        $this->assertSame(7, $log->related_approval_id);
        $this->assertSame('PRJ-001', $log->business_no);
        $this->assertSame('success', $log->result);
        $this->assertNull($log->reason);
        $this->assertNull($log->ip);
    }

    public function test_log_pulls_context_values_and_applies_overrides(): void
    {
        $context = $this->app->make(AuditContext::class);
        $context->setRequestId('ctx-req-1')
            ->setActor('human', 9)
            ->setTerminal('h5')
            ->setTenantId(3)
            ->setPack('MOLD', '1.2.0')
            ->setIp('10.0.0.5')
            ->setSource('queue');

        $logger = $this->app->make(OperationLogger::class);

        $fromContext = $logger->log(
            action: 'update',
            objectType: 'mold_project',
            objectId: '5',
            before: ['version' => 1],
            after: ['version' => 2],
        )->refresh();

        $this->assertSame(3, $fromContext->tenant_id);
        $this->assertSame('human', $fromContext->actor_type);
        $this->assertSame(9, $fromContext->actor_id);
        $this->assertSame('h5', $fromContext->terminal);
        $this->assertSame('MOLD', $fromContext->pack_id);
        $this->assertSame('1.2.0', $fromContext->pack_version);
        $this->assertSame('10.0.0.5', $fromContext->ip);
        $this->assertSame('ctx-req-1', $fromContext->request_id);

        $overridden = $logger->log(
            action: 'update',
            objectType: 'mold_project',
            objectId: '6',
            overrides: [
                'tenant_id' => 4,
                'actor_type' => 'automation',
                'actor_id' => null,
                'terminal' => 'service',
                'pack_id' => 'TEXT',
                'pack_version' => '2.0.0',
                'ip' => '10.0.0.6',
                'request_id' => 'override-req',
            ],
        )->refresh();

        $this->assertSame(4, $overridden->tenant_id);
        $this->assertSame('automation', $overridden->actor_type);
        $this->assertNull($overridden->actor_id);
        $this->assertSame('service', $overridden->terminal);
        $this->assertSame('TEXT', $overridden->pack_id);
        $this->assertSame('2.0.0', $overridden->pack_version);
        $this->assertSame('10.0.0.6', $overridden->ip);
        $this->assertSame('override-req', $overridden->request_id);
    }

    public function test_auth_user_becomes_human_actor_and_ai_agent_is_explicit(): void
    {
        $user = User::factory()->make(['name' => 'Audit User']);
        $user->forceFill(['id' => 77]);
        $user->setAttribute('tenant_id', 12);
        $this->actingAs($user);

        $logger = $this->app->make(OperationLogger::class);

        $human = $logger->log('export', 'mold_project', objectId: '1')->refresh();

        $this->assertSame('human', $human->actor_type);
        $this->assertSame(77, $human->actor_id);
        $this->assertSame(12, $human->tenant_id);
        $this->assertSame('export', $human->action);

        $ai = $logger->log(
            action: 'read_sensitive',
            objectType: 'mold_project',
            reason: 'agent:run-12',
            overrides: ['actor_type' => 'ai_agent'],
        )->refresh();

        $this->assertSame('ai_agent', $ai->actor_type);
        $this->assertNull($ai->actor_id);
        $this->assertSame(12, $ai->tenant_id);
        $this->assertSame('read_sensitive', $ai->action);
        $this->assertSame('agent:run-12', $ai->reason);

        $this->app->make(AuditContext::class)->setActor('automation');
        $automation = $logger->log('update', 'mold_project', '2')->refresh();

        $this->assertSame('automation', $automation->actor_type);
        $this->assertNull($automation->actor_id);
        $this->assertSame(12, $automation->tenant_id);
    }

    public function test_late_resolution_prefers_request_context_then_preserves_explicit_context_and_overrides(): void
    {
        $user = User::factory()->make(['name' => 'Audit User']);
        $user->forceFill(['id' => 77]);
        $user->setAttribute('tenant_id', 7);
        $this->actingAs($user);

        Context::add([
            'tenant_id' => 8,
            'pack_id' => 'TEXT',
            'pack_version' => '2.0.0',
        ]);

        $logger = $this->app->make(OperationLogger::class);
        $context = $this->app->make(AuditContext::class);

        $late = $logger->log('create', 'mold_project', '1')->refresh();
        $this->assertSame('human', $late->actor_type);
        $this->assertSame(77, $late->actor_id);
        $this->assertSame(8, $late->tenant_id);
        $this->assertSame('TEXT', $late->pack_id);
        $this->assertSame('2.0.0', $late->pack_version);

        $context->setTenantId(0)->setPack('CUSTOM', '9.9.9');
        $explicit = $logger->log('create', 'mold_project', '2')->refresh();
        $this->assertSame('human', $explicit->actor_type);
        $this->assertSame(77, $explicit->actor_id);
        $this->assertSame(0, $explicit->tenant_id);
        $this->assertSame('CUSTOM', $explicit->pack_id);
        $this->assertSame('9.9.9', $explicit->pack_version);

        $overridden = $logger->log('create', 'mold_project', '3', overrides: [
            'tenant_id' => 5,
            'pack_id' => 'OVERRIDE',
            'pack_version' => null,
            'actor_type' => 'automation',
            'actor_id' => null,
        ])->refresh();
        $this->assertSame('automation', $overridden->actor_type);
        $this->assertNull($overridden->actor_id);
        $this->assertSame(5, $overridden->tenant_id);
        $this->assertSame('OVERRIDE', $overridden->pack_id);
        $this->assertNull($overridden->pack_version);
    }

    public function test_redacts_sensitive_before_and_after_values_recursively(): void
    {
        $log = $this->app->make(OperationLogger::class)->log(
            action: 'update',
            objectType: 'sys_user',
            objectId: '7',
            before: [
                'name' => 'Old Name',
                'password' => 'old-secret',
                'profile' => [
                    'email' => 'old@example.com',
                    'phone' => '13800138000',
                    'mobile' => '13800138000',
                    'city' => 'Shanghai',
                ],
                'items' => [
                    ['token' => 'tok-1', 'qty' => 2],
                ],
            ],
            after: [
                'name' => 'New Name',
                'apiKey' => 'key-1',
                'secret_key' => 'sec-1',
                'Authorization' => 'Bearer x',
                'cookie' => 'sid=1',
                'id_card' => '110101199001010000',
                'cards' => [
                    ['card_no' => '6222000000000000', 'brand' => 'visa'],
                ],
            ],
        )->refresh();

        // jsonb normalizes key order, so compare arrays order-insensitively.
        $this->assertEquals([
            'name' => 'Old Name',
            'password' => '[REDACTED]',
            'profile' => [
                'email' => '[REDACTED]',
                'phone' => '[REDACTED]',
                'mobile' => '[REDACTED]',
                'city' => 'Shanghai',
            ],
            'items' => [
                ['token' => '[REDACTED]', 'qty' => 2],
            ],
        ], $log->before_json);

        $this->assertEquals([
            'name' => 'New Name',
            'apiKey' => '[REDACTED]',
            'secret_key' => '[REDACTED]',
            'Authorization' => '[REDACTED]',
            'cookie' => '[REDACTED]',
            'id_card' => '[REDACTED]',
            'cards' => [
                ['card_no' => '[REDACTED]', 'brand' => 'visa'],
            ],
        ], $log->after_json);
    }

    public function test_request_id_and_request_context_propagate_from_middleware(): void
    {
        $response = $this->withHeaders([
            'X-Request-Id' => 'trace-abc_1',
            'X-Client' => 'h5',
        ])->postJson('/api/v1/_test/audit', ['note' => 'hello']);

        $response->assertOk()->assertHeader('X-Request-Id', 'trace-abc_1');
        $id = $response->json('id');
        $this->assertIsInt($id);

        $log = OperationLog::query()->findOrFail($id);
        $this->assertSame('trace-abc_1', $log->request_id);
        $this->assertSame('h5', $log->terminal);
        $this->assertSame('127.0.0.1', $log->ip);
        $this->assertSame('system', $log->actor_type);
        $this->assertSame('audit_probe', $log->object_type);
        $this->assertSame(['note' => 'hello'], $log->after_json);

        $this->flushHeaders();
        $second = $this->postJson('/api/v1/_test/audit', ['note' => 'second']);
        $second->assertOk();
        $requestId = $second->headers->get('X-Request-Id');
        $this->assertIsString($requestId);
        $this->assertTrue(Str::isUuid($requestId));

        $secondId = $second->json('id');
        $this->assertIsInt($secondId);
        $secondLog = OperationLog::query()->findOrFail($secondId);
        $this->assertSame($requestId, $secondLog->request_id);
        $this->assertSame('api', $secondLog->terminal);
    }

    public function test_transaction_rollback_discards_audit_row(): void
    {
        $logger = $this->app->make(OperationLogger::class);

        try {
            DB::transaction(function () use ($logger): void {
                $logger->log('update', 'mold_project', '1', after: ['status' => 'voided']);
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        $this->assertSame(0, OperationLog::count());
    }

    public function test_logging_failure_propagates_and_rolls_back_caller_transaction(): void
    {
        $logger = $this->app->make(OperationLogger::class);
        $caught = null;

        try {
            DB::transaction(function () use ($logger): void {
                $logger->log('create', 'mold_project', '1');
                // Exceeds action varchar(64): DB rejects on the same connection, aborting the caller's transaction.
                $logger->log(str_repeat('a', 65), 'mold_project', '1');
            });
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertSame(0, OperationLog::count());
    }

    public function test_append_only_guards_reject_model_and_sql_mutation(): void
    {
        $log = $this->app->make(OperationLogger::class)->log('create', 'mold_project', '1');

        $log->action = 'tampered';

        try {
            $log->save();
            $this->fail('Expected append-only model save to throw.');
        } catch (LogicException $exception) {
            $this->assertSame('core.operation_log is append-only.', $exception->getMessage());
        }

        try {
            $log->delete();
            $this->fail('Expected append-only model delete to throw.');
        } catch (LogicException $exception) {
            $this->assertSame('core.operation_log is append-only.', $exception->getMessage());
        }

        $caught = null;

        try {
            DB::transaction(function () use ($log): void {
                DB::table('core.operation_log')->where('id', $log->id)->update(['action' => 'tampered']);
            });
        } catch (QueryException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(QueryException::class, $caught);
        $this->assertSame('42501', $caught->getCode());
        $this->assertSame('create', DB::table('core.operation_log')->where('id', $log->id)->value('action'));
    }

    public function test_denied_and_error_helpers_set_result_and_reason(): void
    {
        $logger = $this->app->make(OperationLogger::class);

        $denied = $logger->denied('download', 'attachment', 'scope mismatch', objectId: '9')->refresh();

        $this->assertSame('denied', $denied->result);
        $this->assertSame('scope mismatch', $denied->reason);
        $this->assertSame('download', $denied->action);
        $this->assertNull($denied->before_json);
        $this->assertNull($denied->after_json);

        $error = $logger->error('export', 'mold_project', 'queue exhausted')->refresh();

        $this->assertSame('error', $error->result);
        $this->assertSame('queue exhausted', $error->reason);
        $this->assertNull($error->before_json);
        $this->assertNull($error->after_json);
    }
}
