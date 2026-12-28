<?php

namespace Tests\Feature;

use App\Jobs\PackInstallJob;
use App\Models\OperationLog;
use App\Models\PackOperationRecord;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class TenantPackInstallApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_init5_confirm_creates_pending_operation_dispatches_job_and_replays_idempotently(): void
    {
        Queue::fake();
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $key = 'wizard-install-'.bin2hex(random_bytes(4));

        $response = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'params' => ['config' => ['threshold.scan_interval_min' => 20]],
            'idempotency_key' => $key,
            'confirmed' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.version', '1.0.0')
            ->assertJsonPath('data.idempotency_key', $key)
            ->assertJsonPath('data.confirmed_by', $admin->id)
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.operation.status', 'pending')
            ->assertJsonPath('data.operation.op_type', 'install')
            ->assertJsonPath('data.operation.tenant_id', $tenant->id)
            ->assertJsonPath('data.operation.to_pack_id', 'MOLD')
            ->assertJsonPath('data.operation.to_version', '1.0.0')
            ->assertJsonPath('data.operation.requested_by', $admin->id)
            ->assertJsonPath('data.operation.error_message', null)
            ->assertJsonPath('data.operation.migration_log', []);
        $opId = (int) $response->json('data.operation_id');
        $this->assertGreaterThan(0, $opId);
        $this->assertIsString($response->json('data.confirmed_at'));

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('pending', $record->status);
        $this->assertSame($key, $record->idempotency_key);
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('provisioning', $tenant->refresh()->status);

        Queue::assertPushed(PackInstallJob::class, 1);
        Queue::assertPushed(PackInstallJob::class, fn (PackInstallJob $job): bool => $job->tenantId === $tenant->id
            && $job->packId === 'MOLD'
            && $job->version === '1.0.0'
            && $job->idempotencyKey === $key
            && $job->requestedBy === $admin->id
            && $job->params === ['config' => ['threshold.scan_interval_min' => 20]]);

        $log = $this->lastLog('pack.install.confirm');
        $this->assertSame(['pack_operation_record', (string) $opId, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version, $log->actor_type, $log->actor_id, $log->result,
        ]);
        $this->assertSame($tenant->id, $log->after_json['tenant_id'] ?? null);
        $this->assertSame($opId, $log->after_json['operation_id'] ?? null);
        $this->assertSame('MOLD', $log->after_json['pack_id'] ?? null);
        $this->assertSame('1.0.0', $log->after_json['version'] ?? null);
        $this->assertSame($key, $log->after_json['idempotency_key'] ?? null);
        $this->assertSame($admin->id, $log->after_json['confirmed_by'] ?? null);
        $this->assertIsString($log->after_json['confirmed_at'] ?? null);
        $this->assertSame(['config'], $log->after_json['params_keys'] ?? null);
        $this->assertSame(['threshold.scan_interval_min'], $log->after_json['config_keys'] ?? null);

        $logsBeforeReplay = OperationLog::query()->count();
        $replay = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => $key,
            'confirmed' => true,
        ]);
        $replay->assertOk()
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.confirmed_by', $admin->id);
        Queue::assertPushed(PackInstallJob::class, 1);
        $this->assertSame($logsBeforeReplay, OperationLog::query()->count());
        $this->assertSame(1, PackOperationRecord::query()->where('idempotency_key', $key)->count());

        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD2',
            'idempotency_key' => $key,
        ])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'version' => '9.9.9',
            'idempotency_key' => $key,
        ])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');

        // Idempotency keys are scoped per tenant: another tenant can reuse the same key.
        $other = $this->wizardTenant();
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$other->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => $key,
            'confirmed' => true,
        ])->assertOk()->assertJsonPath('data.replayed', false);
        $this->assertSame(1, PackOperationRecord::query()->where('tenant_id', $other->id)->where('idempotency_key', $key)->count());
        Queue::assertPushed(PackInstallJob::class, 2);
    }

    public function test_init5_confirm_validates_payload_and_guards_preconditions(): void
    {
        Queue::fake();
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $operationsBefore = PackOperationRecord::query()->count();

        $invalidCases = [
            [['pack_id' => 'MOLD'], 'idempotency_key', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => ''], 'idempotency_key', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => str_repeat('k', 129)], 'idempotency_key', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => 'k-confirmed-false', 'confirmed' => false], 'confirmed', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => 'k-params-list', 'params' => ['x']], 'params', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => 'k-config-list', 'params' => ['config' => ['a', 'b']]], 'params.config', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => 'k-llm', 'params' => ['config' => ['llm.providers' => []]]], 'params.config.llm.providers', 'VALIDATION_FAILED'],
            [['pack_id' => 'MOLD', 'idempotency_key' => 'k-bad-config', 'params' => ['config' => ['threshold.x' => -1]]], 'params.config.threshold.x', 'VALIDATION_FAILED'],
            [['pack_id' => 'bad id!', 'idempotency_key' => 'k-bad-pack-id'], 'pack_id', 'VALIDATION_FAILED'],
        ];

        foreach ($invalidCases as [$payload, $errorKey, $code]) {
            $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", $payload)
                ->assertStatus(422)
                ->assertJsonPath('code', $code)
                ->assertJsonValidationErrors([$errorKey]);
        }

        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => '   ',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors(['idempotency_key']);

        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'NOPE',
            'idempotency_key' => 'k-missing-pack',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'version' => '9.9.9',
            'idempotency_key' => 'k-missing-version',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $active = $this->wizardTenant(['status' => 'active']);
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$active->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-active-tenant',
        ])->assertStatus(409)->assertJsonPath('code', 'PACK_TENANT_NOT_PROVISIONING');

        $bound = $this->wizardTenant();
        TenantPackBinding::create([
            'tenant_id' => $bound->id,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'binding_status' => 'installing',
            'schema_name' => 'tenant_'.$bound->id,
            'config_snapshot' => ['manifest_checksum' => 'dummy'],
        ]);
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$bound->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-already-bound',
        ])->assertStatus(409)->assertJsonPath('code', 'PACK_ALREADY_BOUND');

        config(['app.core_version' => '9.9.9']);
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-incompatible',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'PACK_INCOMPATIBLE')
            ->assertJsonPath('errors.issues.0', 'Core version [9.9.9] does not satisfy pack requirement [>=1.0.0 <2.0.0].');
        config(['app.core_version' => '1.0.0']);

        $this->asUser($admin)->postJson('/api/v1/admin/tenants/999999/pack-install', [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-missing-tenant',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/tenants/not-a-number/pack-install', [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-bad-tenant-id',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $otherTenant = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($otherTenant);
        $this->asUser($otherSystemAdmin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'k-cross-tenant',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->assertSame($operationsBefore, PackOperationRecord::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_init5_sync_install_init6_operation_init8_health_and_redaction(): void
    {
        config(['queue.default' => 'sync']);
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $key = 'wizard-sync-'.bin2hex(random_bytes(4));

        $install = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'params' => ['config' => ['threshold.scan_interval_min' => 25]],
            'idempotency_key' => $key,
            'confirmed' => true,
        ]);
        $install->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.operation.status', 'succeeded')
            ->assertJsonPath('data.operation.executed_by', $admin->id)
            ->assertJsonPath('data.operation.requested_by', $admin->id);
        $opId = (int) $install->json('data.operation_id');

        $this->assertSame('provisioning', $tenant->refresh()->status);
        $this->assertNull($tenant->current_pack_id);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $this->assertSame('MOLD', $binding->pack_id);
        $this->assertSame('1.0.0', $binding->pack_version);
        $this->assertSame('tenant_'.$tenant->id, $binding->schema_name);
        $this->assertNull($binding->activated_at);
        $this->assertTrue(DB::selectOne(
            'select 1 as found from information_schema.tables where table_schema = ? and table_name = ?',
            ['tenant_'.$tenant->id, 'erik_mold_project'],
        ) !== null);

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('succeeded', $record->status);
        $this->assertSame($admin->id, $record->executed_by);
        $this->assertSame($admin->id, $record->requested_by);
        $this->assertIsArray($record->migration_log);
        $this->assertNotEmpty($record->migration_log);
        $loggedSteps = array_map(
            fn (mixed $entry): string => is_array($entry) && is_string($entry['step'] ?? null) ? $entry['step'] : '',
            $record->migration_log,
        );
        foreach (['create_operation', 'create_binding', 'plan_ddl', 'create_schema', 'execute_ddl', 'write_metadata', 'finalize'] as $step) {
            $this->assertContains($step, $loggedSteps);
        }

        $replay = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => $key,
            'confirmed' => true,
        ]);
        $replay->assertOk()
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.confirmed_by', $admin->id);
        $this->assertSame(1, PackOperationRecord::query()->where('idempotency_key', $key)->count());

        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'idempotency_key' => 'wizard-second-'.bin2hex(random_bytes(4)),
        ])->assertStatus(409)->assertJsonPath('code', 'PACK_ALREADY_BOUND');

        $operation = $this->asUser($admin)->getJson("/api/v1/admin/pack-operations/{$opId}");
        $operation->assertOk()
            ->assertJsonPath('data.id', $opId)
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.op_type', 'install')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.to_pack_id', 'MOLD')
            ->assertJsonPath('data.to_version', '1.0.0')
            ->assertJsonPath('data.idempotency_key', $key)
            ->assertJsonPath('data.requested_by', $admin->id)
            ->assertJsonPath('data.executed_by', $admin->id);
        $this->assertIsArray($operation->json('data.steps'));
        $this->assertIsArray($operation->json('data.step_log'));
        $this->assertIsArray($operation->json('data.migration_log'));
        $this->assertIsArray($operation->json('data.rollback_plan'));
        $this->assertNoInternalPaths((string) $operation->getContent());

        $health = $this->asUser($admin)->getJson("/api/v1/admin/pack-operations/{$opId}/health");
        $health->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.pack_version', '1.0.0')
            ->assertJsonPath('data.binding_status', 'installing')
            ->assertJsonPath('data.errors', []);
        $checks = $health->json('data.checks');
        $this->assertIsArray($checks);
        $this->assertSame(
            ['tenant', 'binding', 'manifest', 'schema', 'tables', 'columns', 'indexes', 'constraints', 'roles', 'definitions', 'dictionaries', 'config'],
            array_map(fn (mixed $check): string => is_array($check) && is_string($check['name'] ?? null) ? $check['name'] : '', $checks),
        );
        foreach ($checks as $check) {
            $this->assertIsArray($check);
            $this->assertTrue($check['ok'] ?? false);
        }
        $this->assertNoInternalPaths((string) $health->getContent());
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $this->assertSame('installing', $binding->refresh()->binding_status);
        $healthLog = $this->lastLog('pack.health');
        $this->assertSame(['pack_operation_record', (string) $opId, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $healthLog->object_type, $healthLog->object_id, $healthLog->tenant_id, $healthLog->pack_id, $healthLog->pack_version,
            $healthLog->actor_type, $healthLog->actor_id, $healthLog->result,
        ]);
        $this->assertSame([
            'ok' => true,
            'tenant_id' => $tenant->id,
            'errors_count' => 0,
            'operation_id' => $opId,
        ], $healthLog->after_json);

        $otherTenant = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($otherTenant);
        $operator = $this->operatorUser($otherTenant);
        $this->asUser($otherSystemAdmin)->getJson("/api/v1/admin/pack-operations/{$opId}")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($otherSystemAdmin)->getJson("/api/v1/admin/pack-operations/{$opId}/health")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($operator)->getJson("/api/v1/admin/pack-operations/{$opId}")
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->getJson("/api/v1/admin/pack-operations/{$opId}/health")
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($admin)->getJson('/api/v1/admin/pack-operations/999999')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/pack-operations/not-a-number')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/pack-operations/not-a-number/health')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $record->migration_log = [
            ['step' => 'create_schema', 'status' => 'succeeded', 'at' => '2026-01-01T00:00:00+00:00', 'detail' => base_path().'/storage/secret'],
            ['step' => 'compensate_schema', 'status' => 'succeeded', 'at' => '2026-01-01T00:00:01+00:00', 'detail' => '/var/www/private/schema'],
        ];
        $record->error_message = 'Failed at '.base_path().'/app/Foo.php and /tmp/leak.txt';
        $record->rollback_point = '/home/deploy/backup.sql';
        $record->preview_report = ['rollback_plan' => ['drop_schema:tenant_'.$tenant->id], 'note' => '/var/log/app.log'];
        $record->save();

        $redacted = $this->asUser($admin)->getJson("/api/v1/admin/pack-operations/{$opId}");
        $redacted->assertOk()
            ->assertJsonPath('data.rollback_point', '[path]')
            ->assertJsonPath('data.rollback_log.0.step', 'compensate_schema')
            ->assertJsonPath('data.rollback_log.0.detail', '[path]');
        $this->assertSame($redacted->json('data.error'), $redacted->json('data.error_message'));
        $this->assertStringContainsString('[path]', (string) $redacted->json('data.error_message'));
        $this->assertStringStartsWith('[path]', (string) $redacted->json('data.steps.0.detail'));
        $content = (string) $redacted->getContent();
        $this->assertNoInternalPaths($content);
        $this->assertStringNotContainsString('/var/www', $content);
        $this->assertStringNotContainsString('/var/log', $content);
        $this->assertStringNotContainsString('/home/deploy', $content);

        $index = $this->dropFirstPackIndex($tenant);
        $failedHealth = $this->asUser($admin)->getJson("/api/v1/admin/pack-operations/{$opId}/health");
        $failedHealth->assertOk()->assertJsonPath('data.ok', false);
        $errors = $failedHealth->json('data.errors');
        $this->assertIsArray($errors);
        $joined = implode("\n", array_map(fn (mixed $error): string => is_string($error) ? $error : '', $errors));
        $this->assertStringContainsString('Missing index ['.$index.']', $joined);
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $this->assertSame('installing', $binding->refresh()->binding_status);
    }
}
