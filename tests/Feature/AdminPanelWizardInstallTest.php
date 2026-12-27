<?php

namespace Tests\Feature;

use App\Filament\Pages\TenantWizard;
use App\Jobs\PackInstallJob;
use App\Models\OperationLog;
use App\Models\PackOperationRecord;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class AdminPanelWizardInstallTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_wizard_init5_queues_install_replays_idempotently_and_shows_progress_and_rollback(): void
    {
        Queue::fake();
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $key = 'wizard-ui-'.bin2hex(random_bytes(4));

        $component = Livewire::actingAs($admin, 'admin')
            ->withQueryParams(['tenantId' => $tenant->id])
            ->test(TenantWizard::class)
            ->call('selectPack', 'MOLD', '1.0.0')
            ->call('setStep', 5)
            ->assertSee('步骤 5 · 确认安装')
            ->set('packId', 'MOLD')
            ->set('packVersion', '1.0.0')
            ->set('idempotencyKey', $key)
            ->call('confirmInstall')
            ->assertSet('step', 6)
            ->assertSet('replayed', false)
            ->assertSet('operation.status', 'pending')
            ->assertSee('步骤 6 · 安装进度与日志')
            ->assertSee('wire:poll.3s="refreshOperation"', false)
            ->assertSee($key);

        $operationId = (int) $component->get('operationId');
        $this->assertGreaterThan(0, $operationId);
        $record = PackOperationRecord::query()->findOrFail($operationId);
        $this->assertSame('pending', $record->status);
        $this->assertSame($tenant->id, $record->tenant_id);

        Queue::assertPushed(PackInstallJob::class, 1);
        Queue::assertPushed(PackInstallJob::class, fn (PackInstallJob $job): bool => $job->tenantId === $tenant->id
            && $job->packId === 'MOLD'
            && $job->version === '1.0.0'
            && $job->idempotencyKey === $key
            && $job->requestedBy === $admin->id);

        $confirmLog = $this->lastLog('pack.install.confirm');
        $this->assertSame(['pack_operation_record', (string) $operationId, $tenant->id, 'MOLD', '1.0.0', $admin->id], [
            $confirmLog->object_type, $confirmLog->object_id, $confirmLog->tenant_id,
            $confirmLog->pack_id, $confirmLog->pack_version, $confirmLog->actor_id,
        ]);

        $component->call('confirmInstall')
            ->assertSet('step', 6)
            ->assertSet('replayed', true)
            ->assertSet('operationId', $operationId)
            ->assertSee('幂等重放');
        Queue::assertPushed(PackInstallJob::class, 1);
        $this->assertSame(1, PackOperationRecord::query()->where('idempotency_key', $key)->count());

        $record->forceFill([
            'status' => 'failed',
            'error_message' => 'Failed at '.base_path().'/app/Foo.php',
            'rollback_point' => '/var/www/private/backup.sql',
            'migration_log' => [
                ['step' => 'execute_ddl', 'status' => 'failed', 'at' => '2026-01-01T00:00:00+00:00', 'detail' => '/tmp/leak.txt'],
                ['step' => 'compensate_schema', 'status' => 'succeeded', 'at' => '2026-01-01T00:00:01+00:00', 'detail' => '/home/deploy/schema'],
            ],
        ])->save();

        $component->call('refreshOperation')
            ->assertSet('operation.status', 'failed')
            ->assertSee('compensate_schema')
            ->assertSee('回滚点')
            ->assertSee('[path]');

        $html = (string) $component->html();
        $this->assertStringNotContainsString('/var/www', $html);
        $this->assertStringNotContainsString('/home/deploy', $html);
        $this->assertStringNotContainsString('/tmp/leak.txt', $html);
        $this->assertNoInternalPaths($html);

        $otherTenant = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($otherTenant);
        Livewire::actingAs($otherSystemAdmin, 'admin')
            ->withQueryParams(['tenantId' => $otherTenant->id])
            ->test(TenantWizard::class)
            ->set('operationId', $operationId)
            ->call('refreshOperation')
            ->assertSet('operation', null)
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && $message !== '');
    }

    public function test_wizard_sync_install_progress_health_activation_and_bootstrap_report(): void
    {
        config(['queue.default' => 'sync']);
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $secret = 'sk-wizard-secret-1234';
        $key = 'wizard-sync-'.bin2hex(random_bytes(4));

        $component = Livewire::actingAs($admin, 'admin')
            ->withQueryParams(['tenantId' => $tenant->id])
            ->test(TenantWizard::class)
            ->call('selectPack', 'MOLD', '1.0.0')
            ->call('goToPreview')
            ->call('goToParams')
            ->set('paramsTimezone', 'Asia/Tokyo')
            ->set('paramsJson', json_encode([
                'config' => [
                    'threshold.scan_interval_min' => 15,
                    'llm.default_provider' => 'openai',
                    'llm.providers' => ['openai' => ['api_key' => $secret, 'model' => 'gpt-4o-mini']],
                ],
                'attachment' => ['max_mb' => 30],
            ], JSON_THROW_ON_ERROR))
            ->call('saveParams')
            ->assertSee('threshold.scan_interval_min')
            ->call('goToConfirm')
            ->set('idempotencyKey', $key)
            ->call('confirmInstall')
            ->assertSet('step', 6)
            ->assertSet('replayed', false)
            ->assertSet('operation.status', 'succeeded')
            ->assertSee('execute_ddl')
            ->assertSee('create_binding');

        $operationId = (int) $component->get('operationId');
        $this->assertGreaterThan(0, $operationId);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $this->assertSame('MOLD', $binding->pack_id);
        $this->assertSame('provisioning', $tenant->refresh()->status);

        $component->call('goToHealth')
            ->assertSet('step', 8)
            ->assertSet('health.ok', true)
            ->assertSee('健康检查通过')
            ->assertSee('indexes');

        $healthLog = $this->lastLog('pack.health');
        $this->assertSame(['pack_operation_record', (string) $operationId, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $healthLog->object_type, $healthLog->object_id, $healthLog->tenant_id,
            $healthLog->pack_id, $healthLog->pack_version, $healthLog->actor_type, $healthLog->actor_id, $healthLog->result,
        ]);
        $this->assertSame([
            'ok' => true,
            'tenant_id' => $tenant->id,
            'errors_count' => 0,
            'operation_id' => $operationId,
        ], $healthLog->after_json);

        $component->call('goToActivation')
            ->assertSet('step', 9)
            ->assertSee('启动报告')
            ->assertSee('****1234')
            ->assertDontSee($secret);

        $component->call('activateTenant')
            ->assertSet('step', 9)
            ->assertSet('activation.activated', true)
            ->assertSet('activation.idempotent', false)
            ->assertSet('tenant.status', 'active')
            ->assertSee('已激活')
            ->assertSee('active');

        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('MOLD', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);
        $this->assertSame('active', $binding->refresh()->binding_status);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.activate')->where('result', 'success')->count());

        $component->call('activateTenant')
            ->assertSet('activation.activated', true)
            ->assertSet('activation.idempotent', true);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.activate')->where('result', 'success')->count());

        $html = (string) $component->html();
        $this->assertStringNotContainsString($secret, $html);
        $this->assertNoInternalPaths($html);
    }

    public function test_wizard_health_failure_blocks_activation_and_displays_issues(): void
    {
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $this->installMoldDirect($tenant, 'wizard-health-'.bin2hex(random_bytes(4)), (int) $admin->id);
        $index = $this->dropFirstPackIndex($tenant);

        $component = Livewire::actingAs($admin, 'admin')
            ->withQueryParams(['tenantId' => $tenant->id])
            ->test(TenantWizard::class)
            ->call('setStep', 8)
            ->assertSet('step', 8)
            ->assertSet('health.ok', false)
            ->assertSee('健康检查失败')
            ->assertSee('Missing index ['.$index.']')
            ->assertSet('errorMessage', fn (mixed $message): bool => is_string($message) && str_contains($message, '健康检查发现'));

        $healthLog = $this->lastLog('pack.health');
        $this->assertSame('success', $healthLog->result);
        $this->assertSame(false, $healthLog->after_json['ok'] ?? null);
        $this->assertGreaterThan(0, $healthLog->after_json['errors_count'] ?? 0);

        $component->call('setStep', 9)
            ->assertSet('step', 9)
            ->assertSee('未通过')
            ->call('activateTenant')
            ->assertSet('step', 9)
            ->assertSet('activation', null)
            ->assertSee('Pack self-check failed')
            ->assertSee('Missing index ['.$index.']')
            ->assertSet('tenant.status', 'provisioning')
            ->assertSet('stepErrors', fn (mixed $errors): bool => is_array($errors) && isset($errors['__form']));

        $tenant->refresh();
        $this->assertSame('provisioning', $tenant->status);
        $this->assertNull($tenant->current_pack_id);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $this->assertNull($binding->activated_at);
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.activate')->count());

        $activationLog = $this->lastLog('tenant.activate');
        $this->assertSame(['error', 'PACK_SELF_CHECK_FAILED'], [$activationLog->result, $activationLog->reason]);
        $this->assertSame(false, $activationLog->after_json['ok'] ?? null);
        $this->assertNoInternalPaths((string) $component->html());
    }

    public function test_wizard_denies_install_and_activation_without_pack_install_permission(): void
    {
        $this->publishMoldFixture();
        $tenant = $this->makeTenant(['status' => 'active']);
        [$reader] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['admin' => ['pack' => ['read']]],
        ]);

        $component = Livewire::actingAs($reader, 'admin')
            ->withQueryParams(['tenantId' => $tenant->id])
            ->test(TenantWizard::class)
            ->call('selectPack', 'MOLD', '1.0.0')
            ->call('setStep', 5)
            ->set('idempotencyKey', 'denied-'.bin2hex(random_bytes(4)))
            ->call('confirmInstall')
            ->assertSet('step', 5)
            ->assertSet('errorMessage', '无权限执行该操作。');

        $this->assertSame(0, PackOperationRecord::query()->count());
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->count());

        $component->call('activateTenant')
            ->assertSet('errorMessage', '无权限执行该操作。');
        $this->assertSame('active', SysTenant::query()->findOrFail($tenant->id)->status);
        $this->assertNull(SysTenant::query()->findOrFail($tenant->id)->current_pack_id);
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.activate')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.install.confirm')->count());
    }
}
