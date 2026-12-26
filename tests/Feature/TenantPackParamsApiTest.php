<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class TenantPackParamsApiTest extends TestCase
{
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_init4_pack_params_writes_tenant_config_and_returns_effective_summary(): void
    {
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $logsBefore = OperationLog::query()->count();

        $approvalRoute = ['routes' => [['default' => true, 'approvers' => ['role:R1', 'user:7']]]];
        $expectedApplied = [
            'timezone',
            'threshold.scan_interval_min',
            'coding.mold_no',
            'attachment.max_mb',
            'attachment.max_count',
            'attachment.allowed_extensions',
            'notification.channels',
            'retention.audit_log_days',
            'llm.redaction',
            'approval.route.default',
        ];
        $response = $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'timezone' => 'Asia/Tokyo',
            'pack_id' => 'MOLD',
            'coding_prefixes' => ['mold_no' => 'ZZ'],
            'attachment' => ['max_mb' => 30, 'max_count' => 5, 'allowed_extensions' => ['pdf', 'jpg']],
            'notification_channels' => ['email', 'in_app'],
            'retention' => ['audit_log' => 90],
            'llm_redaction' => ['enabled' => true, 'fields' => ['id_card', 'bank_card']],
            'approvers' => ['role:R1', 'user:7'],
            'config' => ['threshold.scan_interval_min' => 15],
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant.timezone', 'Asia/Tokyo')
            ->assertJsonPath('data.tenant.status', 'provisioning')
            ->assertJsonPath('data.applied', $expectedApplied)
            ->assertJsonPath('data.effective.pack_id', null)
            ->assertJsonPath('data.effective.timezone', 'Asia/Tokyo')
            ->assertJsonPath('data.effective.locale', 'zh-CN')
            ->assertJsonPath('data.effective.coding_prefixes', ['mold_no' => 'ZZ'])
            ->assertJsonPath('data.effective.coding_rules.mold_no.prefix', 'ZZ')
            ->assertJsonPath('data.effective.coding_rules.mold_no.key', 'mold_no')
            ->assertJsonPath('data.effective.coding_rules.mold_no.sequence_length', 4)
            ->assertJsonPath('data.effective.attachment', ['max_mb' => 30, 'max_count' => 5, 'allowed_extensions' => ['pdf', 'jpg']])
            ->assertJsonPath('data.effective.retention', ['audit_log_days' => 90])
            ->assertJsonPath('data.effective.approval_routes.default', $approvalRoute)
            ->assertJsonPath('data.effective.notification_channels', ['email', 'in_app'])
            ->assertJsonPath('data.effective.defaults', ['attachment_max_mb' => 30, 'scan_interval_min' => 15])
            ->assertJsonPath('data.effective.llm.default_provider', null)
            ->assertJsonPath('data.effective.llm.providers', [])
            ->assertJsonPath('data.effective.llm.defaults', ['timeout_seconds' => 30, 'max_tokens' => 1024]);

        $data = $response->json('data');
        $this->assertIsArray($data);
        $effective = $data['effective'] ?? null;
        $this->assertIsArray($effective);
        $config = $effective['config'] ?? null;
        $this->assertIsArray($config);
        $this->assertSame(30, $config['attachment.max_mb'] ?? null);
        $this->assertSame(5, $config['attachment.max_count'] ?? null);
        $this->assertSame(['pdf', 'jpg'], $config['attachment.allowed_extensions'] ?? null);
        $this->assertSame(['email', 'in_app'], $config['notification.channels'] ?? null);
        $this->assertSame(90, $config['retention.audit_log_days'] ?? null);
        $this->assertSame(['fields' => ['id_card', 'bank_card'], 'enabled' => true], $config['llm.redaction'] ?? null);
        $this->assertSame($approvalRoute, $config['approval.route.default'] ?? null);
        $this->assertSame(15, $config['threshold.scan_interval_min'] ?? null);
        $this->assertSame('ZZ', $config['coding.mold_no']['prefix'] ?? null);

        $tenant->refresh();
        $this->assertSame('Asia/Tokyo', $tenant->timezone);
        $rows = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('scope', 'tenant')
            ->whereNull('pack_id')
            ->orderBy('config_key')
            ->get();
        $this->assertCount(9, $rows);
        $this->assertTrue($rows->every(fn (SysConfig $row): bool => $row->updated_by === $admin->id));

        $this->assertSame($logsBefore + 10, OperationLog::query()->count());
        $paramsLog = $this->lastLog('tenant.pack_params');
        $this->assertSame(['sys_tenant', (string) $tenant->id, $tenant->id, 'human', $admin->id, 'success'], [
            $paramsLog->object_type, $paramsLog->object_id, $paramsLog->tenant_id, $paramsLog->actor_type, $paramsLog->actor_id, $paramsLog->result,
        ]);
        $this->assertSame([
            'applied' => $expectedApplied,
            'timezone' => 'Asia/Tokyo',
            'tenant_id' => $tenant->id,
        ], $paramsLog->after_json);

        $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'coding_prefixes' => ['coding.mold_no' => 'AA'],
        ])->assertOk()
            ->assertJsonPath('data.applied', ['coding.mold_no'])
            ->assertJsonPath('data.effective.coding_prefixes', ['mold_no' => 'AA'])
            ->assertJsonPath('data.effective.coding_rules.mold_no.prefix', 'AA');
        $this->assertSame(
            2,
            SysConfig::query()->where('tenant_id', $tenant->id)->where('config_key', 'coding.mold_no')->firstOrFail()->version,
        );
    }

    public function test_init4_pack_params_rejects_invalid_payloads(): void
    {
        $admin = $this->platformAdmin();
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $configsBefore = SysConfig::query()->count();
        $logsBefore = OperationLog::query()->count();

        /** @var list<array{0: array<string, mixed>, 1: string}> $cases */
        $cases = [
            [['unknown' => 1], 'payload'],
            [[], 'payload'],
            [['pack_id' => 'MOLD'], 'payload'],
            [['timezone' => 'Mars/Olympus'], 'timezone'],
            [['attachment' => ['max_mb' => 101]], 'attachment.max_mb'],
            [['attachment' => ['foo' => 1]], 'attachment.foo'],
            [['notification_channels' => []], 'notification_channels'],
            [['retention' => ['Bad-Key' => 10]], 'retention.Bad-Key'],
            [['retention' => ['audit' => -1]], 'retention.audit'],
            [['coding_prefixes' => ['missing_rule' => 'X']], 'coding_prefixes.missing_rule'],
            [['pack_id' => 'MOLD', 'coding_prefixes' => ['mold_no' => 'bad prefix!']], 'coding_prefixes.mold_no'],
            [['approvers' => ['not-a-ref']], 'approvers'],
            [['approvers' => []], 'approvers'],
            [['llm_redaction' => []], 'llm_redaction'],
            [['config' => ['foo.bar' => 1]], 'config.foo.bar'],
            [['config' => ['a', 'b']], 'config'],
            [['coding_prefixes' => ['mold_no' => 123]], 'coding_prefixes.mold_no'],
            [['pack_id' => 'bad id!', 'timezone' => 'UTC'], 'pack_id'],
        ];

        foreach ($cases as [$payload, $errorKey]) {
            $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", $payload)
                ->assertStatus(422)
                ->assertJsonPath('code', 'VALIDATION_FAILED')
                ->assertJsonValidationErrors([$errorKey]);
        }

        $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'pack_id' => 'NOPE',
            'coding_prefixes' => ['mold_no' => 'ZZ'],
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'config' => ['llm.providers' => ['openai' => ['model' => 'gpt-4o-mini']]],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_API_KEY_REQUIRED');

        $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'config' => ['llm.default_provider' => 'unknown_provider_1'],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_CONFIG_INVALID');

        $this->assertSame($configsBefore, SysConfig::query()->count());
        $this->assertSame($logsBefore, OperationLog::query()->count());
        $this->assertSame('Asia/Shanghai', $tenant->refresh()->timezone);
    }

    public function test_init4_llm_provider_config_is_encrypted_masked_and_audited(): void
    {
        $admin = $this->platformAdmin();
        $tenant = $this->wizardTenant();
        $secretA = 'sk-wizard-secret-1234';
        $secretB = 'sk-deepseek-secret-5678';

        $response = $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'config' => [
                'llm.default_provider' => 'openai',
                'llm.providers' => [
                    'openai' => ['api_key' => $secretA, 'model' => 'gpt-4o-mini', 'base_url' => 'https://api.openai.com/v1'],
                    'deepseek' => ['api_key' => $secretB],
                ],
            ],
        ]);
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.applied', ['llm.providers', 'llm.default_provider'])
            ->assertJsonPath('data.effective.llm.default_provider', 'openai')
            ->assertJsonPath('data.effective.llm.providers.openai.has_api_key', true)
            ->assertJsonPath('data.effective.llm.providers.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.effective.llm.providers.openai.model', 'gpt-4o-mini')
            ->assertJsonPath('data.effective.llm.providers.openai.base_url', 'https://api.openai.com/v1')
            ->assertJsonPath('data.effective.llm.providers.openai.enabled', true)
            ->assertJsonPath('data.effective.llm.providers.openai.is_custom', false)
            ->assertJsonPath('data.effective.llm.providers.deepseek.has_api_key', true)
            ->assertJsonPath('data.effective.llm.providers.deepseek.api_key_masked', '****5678')
            ->assertJsonPath('data.effective.llm.providers.deepseek.is_custom', false)
            ->assertJsonPath('data.effective.llm.providers.deepseek.model', 'deepseek-chat');

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString($secretA, $content);
        $this->assertStringNotContainsString($secretB, $content);
        $this->assertStringNotContainsString('enc:v1:', $content);
        $data = $response->json('data');
        $this->assertIsArray($data);
        $effective = $data['effective'] ?? null;
        $this->assertIsArray($effective);
        $config = $effective['config'] ?? null;
        $this->assertIsArray($config);
        $this->assertSame('openai', $config['llm.default_provider'] ?? null);
        $maskedProviders = $config['llm.providers'] ?? null;
        $this->assertIsArray($maskedProviders);
        $this->assertSame('****1234', $maskedProviders['openai']['api_key_masked'] ?? null);
        $this->assertStringNotContainsString($secretA, (string) json_encode($maskedProviders));
        $this->assertStringNotContainsString($secretB, (string) json_encode($maskedProviders));

        $rawRow = DB::table('core.sys_config')
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->first();
        $this->assertNotNull($rawRow);
        $rawJson = (string) ($rawRow->value_json ?? '');
        $this->assertStringNotContainsString($secretA, $rawJson);
        $this->assertStringNotContainsString($secretB, $rawJson);
        $stored = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($stored);
        $storedKey = $stored['openai']['api_key'] ?? null;
        $this->assertIsString($storedKey);
        $this->assertStringStartsWith('enc:v1:', $storedKey);

        $configLogs = OperationLog::query()->where('action', 'config.set')->orderBy('id')->get();
        $this->assertCount(2, $configLogs);
        $defaultLog = $configLogs->first(fn (OperationLog $log): bool => ($log->after_json['config_key'] ?? null) === 'llm.default_provider');
        $providersLog = $configLogs->first(fn (OperationLog $log): bool => ($log->after_json['config_key'] ?? null) === 'llm.providers');
        $this->assertInstanceOf(OperationLog::class, $defaultLog);
        $this->assertInstanceOf(OperationLog::class, $providersLog);
        $this->assertSame('openai', $defaultLog->after_json['value_json'] ?? null);
        $this->assertSame('[REDACTED]', $providersLog->after_json['value_json']['openai']['api_key'] ?? null);
        $auditJson = (string) json_encode([$providersLog->after_json, $providersLog->before_json]);
        $this->assertStringNotContainsString($secretA, $auditJson);
        $this->assertStringNotContainsString($secretB, $auditJson);
        $this->assertStringNotContainsString('enc:v1:', $auditJson);

        $paramsLog = $this->lastLog('tenant.pack_params');
        $this->assertSame(['llm.providers', 'llm.default_provider'], $paramsLog->after_json['applied'] ?? null);

        $response2 = $this->asUser($admin)->putJson("/api/v1/admin/tenants/{$tenant->id}/pack-params", [
            'config' => ['llm.providers' => ['openai' => ['model' => 'gpt-4o']]],
        ]);
        $response2->assertOk()
            ->assertJsonPath('data.applied', ['llm.providers'])
            ->assertJsonPath('data.effective.llm.default_provider', 'openai')
            ->assertJsonPath('data.effective.llm.providers.openai.model', 'gpt-4o')
            ->assertJsonPath('data.effective.llm.providers.openai.has_api_key', true)
            ->assertJsonPath('data.effective.llm.providers.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.effective.llm.providers.deepseek.has_api_key', true)
            ->assertJsonPath('data.effective.llm.providers.deepseek.api_key_masked', '****5678');
        $this->assertStringNotContainsString($secretA, (string) $response2->getContent());

        $rawRow2 = DB::table('core.sys_config')
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->first();
        $this->assertNotNull($rawRow2);
        $stored2 = json_decode((string) $rawRow2->value_json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($stored2);
        $this->assertSame($storedKey, $stored2['openai']['api_key'] ?? null);
        $this->assertSame('gpt-4o', $stored2['openai']['model'] ?? null);
    }
}
