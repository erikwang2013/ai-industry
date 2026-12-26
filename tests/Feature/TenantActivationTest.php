<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class TenantActivationTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    private function installedTenant(): SysTenant
    {
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $this->installMoldDirect($tenant, 'activation-key-'.bin2hex(random_bytes(4)), 1);

        return $tenant;
    }

    public function test_init9_activation_flips_tenant_and_binding_when_healthy_and_is_idempotent(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->installedTenant();
        $logsBefore = OperationLog::query()->where('action', 'pack.activate')->count();

        $response = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate");
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant.id', $tenant->id)
            ->assertJsonPath('data.tenant.status', 'active')
            ->assertJsonPath('data.tenant.current_pack_id', 'MOLD')
            ->assertJsonPath('data.tenant.current_pack_version', '1.0.0')
            ->assertJsonPath('data.binding.tenant_id', $tenant->id)
            ->assertJsonPath('data.binding.pack_id', 'MOLD')
            ->assertJsonPath('data.binding.binding_status', 'active')
            ->assertJsonPath('data.health.ok', true)
            ->assertJsonPath('data.activation.activated', true)
            ->assertJsonPath('data.activation.idempotent', false);
        $activatedAt = $response->json('data.activation.activated_at');
        $this->assertIsString($activatedAt);

        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('MOLD', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('active', $binding->binding_status);
        $this->assertNotNull($binding->activated_at);

        $this->assertSame($logsBefore + 1, OperationLog::query()->where('action', 'pack.activate')->count());
        $log = $this->lastLog('pack.activate');
        $this->assertSame(['tenant_pack_binding', (string) $binding->id, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'success'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version,
            $log->actor_type, $log->actor_id, $log->result,
        ]);
        $this->assertSame('installing', $log->before_json['binding_status'] ?? null);
        $this->assertSame('provisioning', $log->before_json['tenant_status'] ?? null);
        $this->assertSame('active', $log->after_json['binding_status'] ?? null);
        $this->assertSame('active', $log->after_json['tenant_status'] ?? null);
        $this->assertSame('MOLD', $log->after_json['current_pack_id'] ?? null);
        $this->assertSame('1.0.0', $log->after_json['current_pack_version'] ?? null);

        $logsAfter = OperationLog::query()->count();
        $repeat = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate");
        $repeat->assertOk()
            ->assertJsonPath('data.tenant.status', 'active')
            ->assertJsonPath('data.binding.binding_status', 'active')
            ->assertJsonPath('data.health.ok', true)
            ->assertJsonPath('data.activation.activated', true)
            ->assertJsonPath('data.activation.idempotent', true);
        $this->assertSame($activatedAt, $repeat->json('data.activation.activated_at'));
        $this->assertSame($logsAfter, OperationLog::query()->count());
        $this->assertSame($logsBefore + 1, OperationLog::query()->where('action', 'pack.activate')->count());
    }

    public function test_init9_blocks_activation_when_health_check_fails(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->installedTenant();
        $index = $this->dropFirstPackIndex($tenant);

        $response = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate");
        $response->assertStatus(422)
            ->assertJsonPath('code', 'PACK_SELF_CHECK_FAILED')
            ->assertJsonPath('message', 'Pack self-check failed before activation.');
        $issues = $response->json('errors.issues');
        $this->assertIsArray($issues);
        $joined = implode("\n", array_map(fn (mixed $issue): string => is_string($issue) ? $issue : '', $issues));
        $this->assertStringContainsString('Missing index ['.$index.']', $joined);

        $tenant->refresh();
        $this->assertSame('provisioning', $tenant->status);
        $this->assertNull($tenant->current_pack_id);
        $this->assertNull($tenant->current_pack_version);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $this->assertNull($binding->activated_at);
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.activate')->count());

        $log = $this->lastLog('tenant.activate');
        $this->assertSame(['sys_tenant', (string) $tenant->id, $tenant->id, 'MOLD', '1.0.0', 'human', $admin->id, 'error', 'PACK_SELF_CHECK_FAILED'], [
            $log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version,
            $log->actor_type, $log->actor_id, $log->result, $log->reason,
        ]);
        $this->assertSame(false, $log->after_json['ok'] ?? null);
        $this->assertSame($tenant->id, $log->after_json['tenant_id'] ?? null);
        $this->assertGreaterThan(0, $log->after_json['errors_count'] ?? 0);
        $this->assertIsArray($log->after_json['errors'] ?? null);
    }

    public function test_init9_missing_binding_fails_self_check_without_activation(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->wizardTenant();

        $response = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate");
        $response->assertStatus(422)->assertJsonPath('code', 'PACK_SELF_CHECK_FAILED');
        $issues = $response->json('errors.issues');
        $this->assertIsArray($issues);
        $this->assertContains("Tenant [{$tenant->id}] has no pack binding.", $issues);
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->count());

        $log = $this->lastLog('tenant.activate');
        $this->assertSame(['error', 'PACK_SELF_CHECK_FAILED'], [$log->result, $log->reason]);
        $this->assertSame(false, $log->after_json['ok'] ?? null);
    }

    public function test_init9_activation_and_bootstrap_report_enforce_visibility_and_permissions(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->wizardTenant();
        $own = $this->makeTenant(['status' => 'active']);
        $operator = $this->operatorUser($own);
        $other = $this->makeTenant(['status' => 'active']);
        $otherSystemAdmin = $this->systemAdmin($other);

        $this->asUser($operator)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate")
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->getJson("/api/v1/admin/tenants/{$tenant->id}/bootstrap-report")
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($otherSystemAdmin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($otherSystemAdmin)->getJson("/api/v1/admin/tenants/{$tenant->id}/bootstrap-report")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/tenants/999999/activate')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/tenants/999999/bootstrap-report')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/tenants/not-a-number/activate')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/tenants/not-a-number/bootstrap-report')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
    }

    public function test_bootstrap_report_aggregates_install_activation_health_and_masked_params(): void
    {
        config(['queue.default' => 'sync']);
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $secret = 'sk-bootstrap-secret-9999';

        $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'timezone' => 'Asia/Tokyo',
            'attachment' => ['max_mb' => 25],
            'approvers' => ['role:R1'],
            'config' => [
                'threshold.scan_interval_min' => 12,
                'llm.default_provider' => 'openai',
                'llm.providers' => ['openai' => ['api_key' => $secret, 'model' => 'gpt-4o-mini']],
            ],
        ])->assertOk();

        $install = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/pack-install", [
            'pack_id' => 'MOLD',
            'params' => ['config' => ['threshold.scan_interval_min' => 18]],
            'idempotency_key' => 'bootstrap-install-'.bin2hex(random_bytes(4)),
            'confirmed' => true,
        ]);
        $install->assertOk()->assertJsonPath('data.status', 'succeeded');
        $opId = (int) $install->json('data.operation_id');

        $activate = $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$tenant->id}/activate");
        $activate->assertOk()
            ->assertJsonPath('data.activation.activated', true)
            ->assertJsonPath('data.activation.idempotent', false);
        $activationAt = (string) $activate->json('data.activation.activated_at');

        $response = $this->asUser($admin)->getJson("/api/v1/admin/tenants/{$tenant->id}/bootstrap-report");
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant.id', $tenant->id)
            ->assertJsonPath('data.tenant.tenant_code', $tenant->tenant_code)
            ->assertJsonPath('data.tenant.status', 'active')
            ->assertJsonPath('data.tenant.timezone', 'Asia/Tokyo')
            ->assertJsonPath('data.tenant.current_pack_id', 'MOLD')
            ->assertJsonPath('data.tenant.current_pack_version', '1.0.0')
            ->assertJsonPath('data.pack.pack_id', 'MOLD')
            ->assertJsonPath('data.pack.version', '1.0.0')
            ->assertJsonPath('data.pack.name', '模具行业包')
            ->assertJsonPath('data.pack.description', '模具制造行业基础包')
            ->assertJsonPath('data.pack.main_object', ['key' => 'mold_no', 'label' => '模具编号', 'entity' => 'mold_project'])
            ->assertJsonPath('data.pack.main_entity', 'mold_project')
            ->assertJsonPath('data.pack.resources', ['tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1, 'dictionaries' => 1])
            ->assertJsonPath('data.binding.pack_id', 'MOLD')
            ->assertJsonPath('data.binding.pack_version', '1.0.0')
            ->assertJsonPath('data.binding.binding_status', 'active')
            ->assertJsonPath('data.binding.schema_name', 'tenant_'.$tenant->id)
            ->assertJsonPath('data.binding.config_keys', ['threshold.scan_interval_min'])
            ->assertJsonPath('data.operation.id', $opId)
            ->assertJsonPath('data.operation.status', 'succeeded')
            ->assertJsonPath('data.operation.tenant_id', $tenant->id)
            ->assertJsonPath('data.health.ok', true)
            ->assertJsonPath('data.health.tenant_id', $tenant->id)
            ->assertJsonPath('data.activation.activated', true)
            ->assertJsonPath('data.activation.tenant_status', 'active')
            ->assertJsonPath('data.activation.activated_at', $activationAt)
            ->assertJsonPath('data.params.timezone', 'Asia/Tokyo')
            ->assertJsonPath('data.params.pack_id', 'MOLD')
            ->assertJsonPath('data.params.coding_prefixes', ['mold_no' => 'M'])
            ->assertJsonPath('data.params.coding_rules.mold_no.prefix', 'M')
            ->assertJsonPath('data.params.attachment.max_mb', 25)
            ->assertJsonPath('data.params.defaults', ['attachment_max_mb' => 25, 'scan_interval_min' => 18])
            ->assertJsonPath('data.params.llm.default_provider', 'openai')
            ->assertJsonPath('data.params.llm.providers.openai.has_api_key', true)
            ->assertJsonPath('data.params.llm.providers.openai.api_key_masked', '****9999')
            ->assertJsonPath('data.params.llm.providers.openai.model', 'gpt-4o-mini')
            ->assertJsonPath('data.params.approval_routes.default', ['routes' => [['default' => true, 'approvers' => ['role:R1']]]]);

        $data = $response->json('data');
        $this->assertIsArray($data);
        $params = $data['params'] ?? null;
        $this->assertIsArray($params);
        $config = $params['config'] ?? null;
        $this->assertIsArray($config);
        $this->assertSame(18, $config['threshold.scan_interval_min'] ?? null);
        $this->assertSame(25, $config['attachment.max_mb'] ?? null);
        $this->assertSame('M', $config['coding.mold_no']['prefix'] ?? null);
        $maskedProviders = $config['llm.providers'] ?? null;
        $this->assertIsArray($maskedProviders);
        $this->assertSame('****9999', $maskedProviders['openai']['api_key_masked'] ?? null);
        $this->assertIsString($data['generated_at'] ?? null);

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($secret, $content);
        $this->assertStringNotContainsString('enc:v1:', $content);
        $this->assertStringNotContainsString('password_hash', $content);
        $this->assertNoInternalPaths($content);

        $uninstalled = $this->wizardTenant();
        $empty = $this->asUser($admin)->getJson("/api/v1/admin/tenants/{$uninstalled->id}/bootstrap-report");
        $empty->assertOk()
            ->assertJsonPath('data.tenant.id', $uninstalled->id)
            ->assertJsonPath('data.tenant.status', 'provisioning')
            ->assertJsonPath('data.pack', null)
            ->assertJsonPath('data.binding', null)
            ->assertJsonPath('data.operation', null)
            ->assertJsonPath('data.health.ok', false)
            ->assertJsonPath('data.health.pack_id', null)
            ->assertJsonPath('data.activation.activated', false)
            ->assertJsonPath('data.activation.tenant_status', 'provisioning')
            ->assertJsonPath('data.activation.activated_at', null)
            ->assertJsonPath('data.params.pack_id', null)
            ->assertJsonPath('data.params.timezone', 'Asia/Shanghai');
    }

    public function test_cli_pack_list_supports_json_filters_human_output_and_errors(): void
    {
        $published = $this->publishMoldFixture();
        $this->publishDraftCopy($published);

        $exit = Artisan::call('pack:list', ['--json' => true]);
        $this->assertSame(0, $exit);
        $payload = $this->decodedArtisanOutput();
        $this->assertSame(1, $payload['count'] ?? null);
        $packs = $payload['packs'] ?? null;
        $this->assertIsArray($packs);
        $first = $packs[0] ?? null;
        $this->assertIsArray($first);
        $this->assertSame('MOLD', $first['pack_id'] ?? null);
        $this->assertSame('1.0.0', $first['version'] ?? null);
        $this->assertSame('published', $first['status'] ?? null);
        $this->assertSame(['tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1, 'dictionaries' => 1], $first['resources'] ?? null);
        $this->assertNoInternalPaths((string) Artisan::output());

        $exit = Artisan::call('pack:list', ['--status' => 'draft', '--json' => true]);
        $this->assertSame(0, $exit);
        $draft = $this->decodedArtisanOutput();
        $this->assertSame(1, $draft['count'] ?? null);
        $draftPacks = $draft['packs'] ?? null;
        $this->assertIsArray($draftPacks);
        $draftFirst = $draftPacks[0] ?? null;
        $this->assertIsArray($draftFirst);
        $this->assertSame('0.9.0', $draftFirst['version'] ?? null);
        $this->assertSame('draft', $draftFirst['status'] ?? null);

        $exit = Artisan::call('pack:list', ['--status' => 'bogus', '--json' => true]);
        $this->assertSame(1, $exit);
        $error = $this->decodedArtisanOutput();
        $this->assertSame('PACK_STATUS_INVALID', $error['error_code'] ?? null);
        $this->assertStringContainsString('bogus', (string) ($error['message'] ?? ''));

        $exit = Artisan::call('pack:list');
        $this->assertSame(0, $exit);
        $human = Artisan::output();
        $this->assertStringContainsString('MOLD v1.0.0 [published] 模具行业包 tables=1 roles=2 forms=1 automations=2 agents=1 dashboards=1', $human);
        $this->assertNoInternalPaths($human);

        $exit = Artisan::call('pack:list', ['--status' => 'deprecated']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No packs with status [deprecated].', Artisan::output());

        $exit = Artisan::call('pack:list', ['--status' => 'bogus']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('PACK_STATUS_INVALID', Artisan::output());
    }

    public function test_cli_pack_health_supports_id_code_json_human_and_failure_exit_codes(): void
    {
        $tenant = $this->installedTenant();

        $exit = Artisan::call('pack:health', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = $this->decodedArtisanOutput();
        $this->assertSame(true, $report['ok'] ?? null);
        $this->assertSame($tenant->id, $report['tenant_id'] ?? null);
        $this->assertSame('MOLD', $report['pack_id'] ?? null);
        $checks = $report['checks'] ?? null;
        $this->assertIsArray($checks);
        $this->assertCount(12, $checks);
        $this->assertNoInternalPaths((string) Artisan::output());

        $exit = Artisan::call('pack:health', ['--tenant' => $tenant->tenant_code, '--json' => true]);
        $this->assertSame(0, $exit);
        $byCode = $this->decodedArtisanOutput();
        $this->assertSame(true, $byCode['ok'] ?? null);
        $this->assertSame($tenant->id, $byCode['tenant_id'] ?? null);

        $exit = Artisan::call('pack:health', ['--tenant' => $tenant->tenant_code]);
        $this->assertSame(0, $exit);
        $human = Artisan::output();
        $this->assertStringContainsString("Tenant {$tenant->tenant_code} (#{$tenant->id}) pack MOLD v1.0.0 health: OK", $human);
        $this->assertStringContainsString('[ok] tenant - status=provisioning', $human);
        $this->assertStringContainsString('[ok] schema', $human);
        $this->assertNoInternalPaths($human);

        $index = $this->dropFirstPackIndex($tenant);
        $exit = Artisan::call('pack:health', ['--tenant' => $tenant->tenant_code, '--json' => true]);
        $this->assertSame(1, $exit);
        $failed = $this->decodedArtisanOutput();
        $this->assertSame(false, $failed['ok'] ?? null);
        $errors = $failed['errors'] ?? null;
        $this->assertIsArray($errors);
        $joined = implode("\n", array_map(fn (mixed $error): string => is_string($error) ? $error : '', $errors));
        $this->assertStringContainsString('Missing index ['.$index.']', $joined);

        $exit = Artisan::call('pack:health', ['--tenant' => (string) $tenant->id]);
        $this->assertSame(1, $exit);
        $humanFailed = Artisan::output();
        $this->assertStringContainsString('health: FAILED', $humanFailed);
        $this->assertStringContainsString('[fail] indexes', $humanFailed);
        $this->assertStringContainsString('Missing index ['.$index.']', $humanFailed);

        $exit = Artisan::call('pack:health', ['--tenant' => 'no_such_tenant_code', '--json' => true]);
        $this->assertSame(1, $exit);
        $missing = $this->decodedArtisanOutput();
        $this->assertSame(false, $missing['ok'] ?? null);
        $this->assertSame('TENANT_NOT_FOUND', $missing['error_code'] ?? null);

        $exit = Artisan::call('pack:health', ['--tenant' => 'no_such_tenant_code']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Tenant not found', Artisan::output());

        $exit = Artisan::call('pack:health', ['--json' => true]);
        $this->assertSame(1, $exit);
        $this->assertSame('TENANT_NOT_FOUND', $this->decodedArtisanOutput()['error_code'] ?? null);

        $unbound = $this->wizardTenant();
        $exit = Artisan::call('pack:health', ['--tenant' => (string) $unbound->id, '--json' => true]);
        $this->assertSame(1, $exit);
        $unboundReport = $this->decodedArtisanOutput();
        $this->assertSame(false, $unboundReport['ok'] ?? null);
        $unboundErrors = $unboundReport['errors'] ?? null;
        $this->assertIsArray($unboundErrors);
        $this->assertContains("Tenant [{$unbound->id}] has no pack binding.", $unboundErrors);
    }
}
