<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditContext;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Models\OperationLog;
use App\Models\SysConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ConfigServiceTest extends TestCase
{
    use RefreshDatabase;

    private ConfigService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = $this->app->make(ConfigService::class);
    }

    public function test_get_prefers_tenant_scope_over_pack_scope_and_honours_effective_at(): void
    {
        $this->service->set(2, 'pack', 'MOLD', 'threshold.purchase_remind_days', 4, 7);
        $this->assertSame(4, $this->service->get(2, 'threshold.purchase_remind_days', 'MOLD'));
        $this->assertSame('missing', $this->service->get(2, 'threshold.purchase_remind_days', 'TEXT', 'missing'));
        $this->assertSame('missing', $this->service->get(2, 'threshold.purchase_remind_days', null, 'missing'));

        $this->service->set(2, 'tenant', null, 'threshold.purchase_remind_days', 5, 7);
        $this->assertSame(5, $this->service->get(2, 'threshold.purchase_remind_days', 'MOLD'));
        $this->assertSame(5, $this->service->get(2, 'threshold.purchase_remind_days', 'TEXT'));

        $this->service->set(2, 'pack', 'MOLD', 'threshold.task_start_remind_hours', 6);
        $this->service->set(2, 'tenant', null, 'threshold.task_start_remind_hours', 9, effectiveAt: '2099-01-01T00:00:00Z');
        $this->assertSame(6, $this->service->get(2, 'threshold.task_start_remind_hours', 'MOLD'));
        $this->assertSame('none', $this->service->get(2, 'threshold.task_start_remind_hours', 'TEXT', 'none'));

        $this->service->set(2, 'tenant', null, 'threshold.clock_in_grace_hours', 2, effectiveAt: '2020-01-01T00:00:00+00:00');
        $this->assertSame(2, $this->service->get(2, 'threshold.clock_in_grace_hours'));
        $record = $this->service->find(2, 'threshold.clock_in_grace_hours');
        $this->assertNotNull($record);
        $this->assertSame(1, $record->version);

        $this->service->set(2, 'tenant', null, 'threshold.future_value', 3, effectiveAt: CarbonImmutable::now()->addDay());
        $this->assertSame('none', $this->service->get(2, 'threshold.future_value', 'MOLD', 'none'));
        $this->service->set(2, 'tenant', null, 'threshold.future_value', 8, effectiveAt: null);
        $this->assertSame(8, $this->service->get(2, 'threshold.future_value'));
        $this->assertSame(2, $this->service->find(2, 'threshold.future_value')?->version);
    }

    public function test_set_inserts_and_updates_with_version_increment_and_before_after_audit(): void
    {
        $coding = $this->validCodingRule();
        $context = $this->app->make(AuditContext::class);
        $context->setActor('human', 9)->setTenantId(999);

        $first = $this->service->set(10, 'pack', 'MOLD', 'coding.mold_no', $coding, description: '模号规则');
        $first->refresh();

        $this->assertSame(1, $first->version);
        $this->assertSame(9, $first->updated_by);
        $this->assertSame('MOLD', $first->pack_id);
        $this->assertSame('模号规则', $first->description);
        $this->assertEquals($coding, $first->value_json);

        $firstLog = OperationLog::query()->firstOrFail();
        $this->assertSame(10, $firstLog->tenant_id);
        $this->assertSame('human', $firstLog->actor_type);
        $this->assertSame(9, $firstLog->actor_id);
        $this->assertSame('config.set', $firstLog->action);
        $this->assertSame('sys_config', $firstLog->object_type);
        $this->assertSame((string) $first->id, $firstLog->object_id);
        $this->assertSame('MOLD', $firstLog->pack_id);
        $this->assertNull($firstLog->before_json);
        $this->assertEquals($coding, $firstLog->after_json['value_json']);
        $this->assertSame(1, $firstLog->after_json['version']);

        $updated = $coding;
        $updated['prefix'] = 'M2';
        $second = $this->service->set(10, 'pack', 'MOLD', 'coding.mold_no', $updated, updatedBy: 42);
        $second->refresh();

        $this->assertSame(2, $second->version);
        $this->assertSame(42, $second->updated_by);
        $this->assertEquals($updated, $second->value_json);

        $secondLog = OperationLog::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame((string) $second->id, $secondLog->object_id);
        $this->assertSame(42, $secondLog->actor_id);
        $this->assertEquals($coding, $secondLog->before_json['value_json']);
        $this->assertEquals($updated, $secondLog->after_json['value_json']);
        $this->assertSame(1, $secondLog->before_json['version']);
        $this->assertSame(2, $secondLog->after_json['version']);
        $this->assertSame(2, OperationLog::count());

        $tenantRow = $this->service->set(10, 'tenant', null, 'coding.mold_no', $updated, 5);
        $this->assertSame(1, $tenantRow->version);
        $this->assertSame(5, $tenantRow->updated_by);
        $this->assertSame(2, SysConfig::count());
    }

    public function test_set_validates_scope_pack_id_description_and_effective_at(): void
    {
        $this->assertInvalidSet(1, 'global', null, 'threshold.x', 1, 'scope');
        $this->assertInvalidSet(1, 'tenant', 'MOLD', 'threshold.x', 1, 'pack_id');
        $this->assertInvalidSet(1, 'pack', null, 'threshold.x', 1, 'pack_id');
        $this->assertInvalidSet(1, 'pack', 'bad pack', 'threshold.x', 1, 'pack_id');

        try {
            $this->service->set(1, 'tenant', null, 'threshold.x', 1, 5, str_repeat('a', 256));
            $this->fail('Expected overlong description to be rejected.');
        } catch (ConfigValidationException $exception) {
            $this->assertSame('CONFIG_INVALID', $exception->errorCode);
        }

        try {
            $this->service->set(1, 'tenant', null, 'threshold.x', 1, effectiveAt: 'not-a-date');
            $this->fail('Expected invalid effective_at to be rejected.');
        } catch (ConfigValidationException $exception) {
            $this->assertSame('CONFIG_INVALID', $exception->errorCode);
        }

        $this->assertSame(0, SysConfig::count());
        $this->assertSame(0, OperationLog::count());
    }

    public function test_validate_accepts_valid_values_for_every_category(): void
    {
        $valid = [
            ['coding.mold_no', $this->validCodingRule()],
            ['coding.purchase_order_no', [
                'prefix' => 'PO',
                'date_format' => 'ymd',
                'sequence_length' => 4,
                'reset_period' => 'day',
                'checksum' => 'none',
                'dedupe' => 'reuse',
            ]],
            ['coding.outsourcing_no', [
                'prefix' => 'OS',
                'date_format' => 'ymd',
                'sequence_length' => 4,
                'reset_period' => 'day',
                'dedupe' => 'reject',
            ]],
            ['coding.minimal_rule', [
                'prefix' => 'X1',
                'sequence_length' => 2,
            ]],
            ['coding.manifest_aliases', [
                'prefix' => 'M1',
                'date_format' => 'Y-m-d',
                'sequence_length' => 5,
                'reset_period' => 'never',
                'checksum' => 'mod10',
                'dedupe' => 'warn',
            ]],
            ['coding.monthly_rule', [
                'prefix' => 'MR',
                'date_format' => 'Ym',
                'sequence_length' => 8,
                'reset_period' => 'monthly',
                'checksum' => 'luhn',
                'dedupe' => 'reject',
            ]],
            ['coding.yearly_rule', [
                'prefix' => 'YR',
                'date_format' => 'Y',
                'sequence_length' => 3,
                'reset_period' => 'yearly',
                'checksum' => 'mod11',
                'dedupe' => 'reuse',
            ]],
            ['approval.route.unplanned_change', $this->validApprovalRoute()],
            ['approval.route.simple', [
                'routes' => [['default' => true, 'approvers' => ['role:R1']]],
            ]],
            ['approval.route.with_fallback', [
                'routes' => [['when' => ['amount' => 100], 'approvers' => ['user:1']]],
                'fallback_approver_id' => 5,
            ]],
            ['threshold.purchase_remind_days', 3],
            ['threshold.worktime_over_ratio', 1.2],
            ['threshold.zero_value', 0],
            ['attachment.max_mb', 20],
            ['attachment.max_mb', 20.5],
            ['attachment.max_count', 5],
            ['attachment.allowed_extensions', ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'docx']],
            ['retention.log_days', 90],
            ['retention.archive_days', 0],
            ['retention.custom_days', 365],
            ['notification.channels', [
                'sms' => ['enabled' => true, 'provider' => 'aliyun'],
                'email' => ['host' => 'smtp.example.com'],
            ]],
        ];

        foreach ($valid as [$key, $value]) {
            $this->service->validate($key, $value);
            $this->addToAssertionCount(1);
        }
    }

    public function test_mold_pack_coding_rules_validate_cleanly(): void
    {
        $doc = Yaml::parseFile(base_path('packs/mold/coding_rules.yaml'));
        $rules = $doc['coding_rules'] ?? [];

        $this->assertNotEmpty($rules);

        foreach ($rules as $rule) {
            $this->service->validate('coding.'.$rule['key'], $rule);
            $this->addToAssertionCount(1);
        }
    }

    public function test_validate_rejects_invalid_values_for_every_category(): void
    {
        $coding = $this->validCodingRule();
        $route = $this->validApprovalRoute();

        $invalid = [
            ['coding.mold_no', 'not-an-object'],
            ['coding.mold_no', []],
            ['coding.mold_no', array_diff_key($coding, ['prefix' => true])],
            ['coding.mold_no', [...$coding, 'unknown' => 1]],
            ['coding.mold_no', [...$coding, 'prefix' => '']],
            ['coding.mold_no', [...$coding, 'prefix' => 'M J']],
            ['coding.mold_no', [...$coding, 'prefix' => 'MJ;DROP']],
            ['coding.mold_no', [...$coding, 'prefix' => str_repeat('A', 17)]],
            ['coding.mold_no', [...$coding, 'prefix' => 123]],
            ['coding.mold_no', [...$coding, 'sequence_length' => 0]],
            ['coding.mold_no', [...$coding, 'sequence_length' => 13]],
            ['coding.mold_no', [...$coding, 'sequence_length' => '6']],
            ['coding.mold_no', [...$coding, 'sequence_length' => 1.5]],
            ['coding.mold_no', [...$coding, 'reset_period' => 'week']],
            ['coding.mold_no', [...$coding, 'checksum' => 'md5']],
            ['coding.mold_no', [...$coding, 'dedupe' => 'ignore']],
            ['coding.mold_no', [...$coding, 'date_format' => '%s']],
            ['coding.mold_no', [...$coding, 'date_format' => 'Y{{x}}']],
            ['coding.mold_no', [...$coding, 'date_format' => 123]],
            ['approval.route.x', 'not-an-object'],
            ['approval.route.x', []],
            ['approval.route.x', ['routes' => []]],
            ['approval.route.x', ['routes' => 'role:R1']],
            ['approval.route.x', ['routes' => ['role:R1']]],
            ['approval.route.x', ['routes' => [['approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'approver' => 'role:R1']],
            ['approval.route.x', [...$route, 'routes' => [['when' => [], 'approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'routes' => [['when' => 'x', 'approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'routes' => [['when' => ['a' => []], 'approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'routes' => [['when' => ['a' => [['nested']]], 'approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'routes' => [['default' => true, 'approvers' => []]]]],
            ['approval.route.x', [...$route, 'routes' => [['default' => true, 'approvers' => 'role:R1']]]],
            ['approval.route.x', [...$route, 'routes' => [['default' => true, 'approvers' => ['admin']]]]],
            ['approval.route.x', [...$route, 'routes' => [['default' => 'yes', 'approvers' => ['role:R1']]]]],
            ['approval.route.x', ['routes' => [['when' => ['a' => 1], 'approvers' => ['role:R1']]]]],
            ['approval.route.x', [...$route, 'timeout' => []]],
            ['approval.route.x', [...$route, 'timeout' => ['remind_after_minutes' => -1]]],
            ['approval.route.x', [...$route, 'timeout' => ['remind_after_minutes' => 'soon']]],
            ['approval.route.x', [...$route, 'timeout' => ['escalate_to' => 'admin']]],
            ['approval.route.x', [...$route, 'allow_transfer' => 'yes']],
            ['approval.route.x', [...$route, 'allow_withdraw' => 1]],
            ['approval.route.x', [...$route, 'fallback' => 'admin']],
            ['threshold.remind_days', -1],
            ['threshold.remind_days', '3'],
            ['threshold.remind_days', true],
            ['threshold.remind_days', INF],
            ['threshold.remind_days', NAN],
            ['attachment.max_mb', 0],
            ['attachment.max_mb', 101],
            ['attachment.max_mb', '20'],
            ['attachment.max_mb', INF],
            ['attachment.max_count', 0],
            ['attachment.max_count', 2.5],
            ['attachment.max_count', '5'],
            ['attachment.allowed_extensions', []],
            ['attachment.allowed_extensions', 'pdf'],
            ['attachment.allowed_extensions', ['pdf', 123]],
            ['attachment.allowed_extensions', ['../x']],
            ['attachment.allowed_extensions', ['php']],
            ['attachment.allowed_extensions', ['a_b']],
            ['attachment.unknown_key', 1],
            ['retention.log_days', -1],
            ['retention.log_days', 1.5],
            ['retention.log_days', '90'],
            ['retention.log_days', true],
            ['retention.custom', 5],
            ['retention.foo_days', '30'],
            ['notification.channels', []],
            ['notification.channels', 'sms'],
            ['notification.channels', ['ratio' => NAN]],
            ['notification.channels', ['nested' => new \stdClass]],
            ['notification.channels', ['fn' => static fn (): int => 1]],
            ['notification.channels', ['bad_utf8' => "\xB1\x31"]],
            ['threshhold.remind_days', 3],
            ['approval.timeout.minutes', 3],
            ['custom.key', 1],
            ['Coding.mold_no', 1],
            ['coding', 1],
            ['', 1],
            ['threshold.'.str_repeat('a', 130), 1],
            [str_repeat('a.', 70).'b', 1],
        ];

        foreach ($invalid as [$key, $value]) {
            $this->assertInvalidValue($key, $value);
        }
    }

    public function test_set_rejects_invalid_config_without_writing_rows_or_audit(): void
    {
        try {
            $this->service->set(5, 'tenant', null, 'threshold.remind_days', -3);
            $this->fail('Expected invalid config to be rejected.');
        } catch (ConfigValidationException $exception) {
            $this->assertSame('CONFIG_INVALID', $exception->errorCode);
            $this->assertStringContainsString('threshold.remind_days', $exception->getMessage());
        }

        $this->assertSame(0, SysConfig::count());
        $this->assertSame(0, OperationLog::count());
    }

    public function test_set_rolls_back_config_row_when_audit_write_fails(): void
    {
        $this->app->make(AuditContext::class)->setTerminal('bogus');

        try {
            $this->service->set(11, 'tenant', null, 'threshold.remind_days', 3);
            $this->fail('Expected audit failure to propagate.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }

        $this->assertSame(0, SysConfig::count());
        $this->assertSame(0, OperationLog::count());
    }

    /**
     * @return array<string, mixed>
     */
    private function validCodingRule(): array
    {
        return [
            'prefix' => 'MJ',
            'date_format' => 'Y',
            'sequence_length' => 6,
            'checksum' => 'mod11',
            'reset_period' => 'year',
            'dedupe' => 'reject',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validApprovalRoute(): array
    {
        return [
            'routes' => [
                ['when' => ['change_type' => ['pause', 'terminate'], 'affects_delivery' => true], 'approvers' => ['role:R1'], 'fallback' => 'user:1'],
                ['when' => ['change_type' => ['pause', 'terminate']], 'approvers' => ['role:R2'], 'fallback' => 'user:1'],
                ['default' => true, 'approvers' => ['role:R8'], 'fallback' => 'user:1'],
            ],
            'timeout' => ['remind_after_minutes' => 1440, 'escalate_after_minutes' => 2880, 'escalate_to' => 'role:R1'],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ];
    }

    private function assertInvalidValue(string $key, mixed $value): void
    {
        try {
            $this->service->validate($key, $value);
            $this->fail("Expected [{$key}] to be rejected.");
        } catch (ConfigValidationException $exception) {
            $this->assertSame('CONFIG_INVALID', $exception->errorCode);
            $this->assertNotSame('', $exception->getMessage());
            $this->addToAssertionCount(1);
        }
    }

    private function assertInvalidSet(int $tenantId, string $scope, ?string $packId, string $key, mixed $value, string $reason): void
    {
        try {
            $this->service->set($tenantId, $scope, $packId, $key, $value);
            $this->fail("Expected invalid {$reason} to be rejected.");
        } catch (ConfigValidationException $exception) {
            $this->assertSame('CONFIG_INVALID', $exception->errorCode);
            $this->addToAssertionCount(1);
        }
    }
}
