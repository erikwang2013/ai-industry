<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationException;
use App\Domain\Automation\ScanRegistry;
use App\Domain\Config\ConfigService;
use App\Domain\Pack\SqlNaming;
use App\Models\JobRunState;
use App\Models\PackRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AutomationTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AutomationTestCase.php';

class AutomationScanTest extends AutomationTestCase
{
    public function test_generic_scan_runs_matching_records_once_per_day_and_skips_conditions(): void
    {
        $today = CarbonImmutable::today();
        $this->app->make(ConfigService::class)->set($this->tenant->id, 'tenant', null, 'threshold.remind_days', 3);

        $dueId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-DUE1',
            'title' => '临期',
            'status' => 'draft',
            'start_date' => $today->addDays(1)->toDateString(),
        ]);
        $conditionSkipId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-DUE2',
            'title' => '条件不满足',
            'status' => 'draft',
            'start_date' => $today->addDays(2)->toDateString(),
        ]);
        RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-DUE3',
            'status' => 'done',
            'start_date' => $today->addDays(1)->toDateString(),
        ]);
        RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-DUE4',
            'status' => 'draft',
            'start_date' => $today->addDays(10)->toDateString(),
        ]);

        $this->installAutomation('A1', $this->baseRule(
            'A1',
            [
                'type' => 'schedule',
                'cron' => '*/10 * * * *',
                'scan' => [
                    'entity' => 'demo_item',
                    'filters' => ['status' => 'draft'],
                    'time_field' => 'start_date',
                    'advance_days_expr' => 'threshold.remind_days',
                ],
            ],
            [[
                'type' => 'notify',
                'rule_node' => 'demo.due',
                'recipients' => ['R1', 'user:5'],
                'vars' => ['title' => '${record.title}', 'code' => '${record.code}'],
            ]],
            ['conditions' => ['due_in_days <= threshold.remind_days and due_in_days <= 1']],
        ));

        $first = $this->runScan(['--tenant' => (string) $this->tenant->id]);
        $this->assertSame(0, $first['code'], $first['raw']);
        $json = $first['json'];
        $this->assertNotNull($json);
        $this->assertSame(1, $json['rules']);
        $this->assertSame(2, $json['scanned']);
        $this->assertSame(1, $json['executed']);
        $this->assertSame(1, $json['skipped']);
        $this->assertSame(0, $json['failed']);
        $this->assertCount(1, $json['tenants']);
        $this->assertSame($this->tenant->id, $json['tenants'][0]['tenant_id']);
        $rule = $json['tenants'][0]['rules'][0];
        $this->assertSame('A1', $rule['rule_code']);
        $this->assertSame('executed', $rule['status']);

        $this->assertCount(1, $this->notifications->calls);
        $call = $this->notifications->calls[0];
        $this->assertSame($this->tenant->id, $call['tenantId']);
        $this->assertSame('demo.due', $call['ruleNode']);
        $this->assertSame([['type' => 'role', 'role_code' => 'R1'], ['type' => 'user', 'user_id' => 5]], $call['recipients']);
        $this->assertSame('临期', $call['vars']['title']);
        $this->assertSame('C-DUE1', $call['vars']['code']);
        $this->assertSame(1, $call['vars']['due_in_days']);
        $this->assertSame('generic', $call['vars']['scan']);
        $this->assertSame('schedule:generic', $call['context']['trigger']);
        $this->assertSame('demo_item', $call['context']['entity']);
        $this->assertSame($dueId, $call['context']['record_id']);

        $dedupe = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('idempotency_key', 'A1:demo_item:'.$dueId.':'.$today->toDateString())
            ->sole();
        $this->assertSame('succeeded', $dedupe->status);
        $this->assertSame('automation:A1', $dedupe->job_key);
        $this->assertSame(0, JobRunState::query()->where('tenant_id', $this->tenant->id)->where('idempotency_key', 'like', '%:'.$conditionSkipId.':%')->count());

        $lock = JobRunState::query()->where('tenant_id', $this->tenant->id)->where('idempotency_key', 'automation.lock:A1')->sole();
        $this->assertSame('succeeded', $lock->status);
        $this->assertNull($lock->lock_owner);
        $this->assertSame(2, $lock->cursor['scanned']);
        $this->assertSame(1, $lock->cursor['executed']);
        $this->assertSame(1, $lock->cursor['skipped']);
        $this->assertSame(0, $lock->cursor['failed']);

        $second = $this->runScan(['--rule' => 'A1', '--tenant' => $this->tenant->tenant_code]);
        $this->assertSame(0, $second['code'], $second['raw']);
        $secondJson = $second['json'];
        $this->assertNotNull($secondJson);
        $this->assertSame('RT', substr((string) $secondJson['tenants'][0]['tenant_code'], 0, 2));
        $this->assertSame(0, $secondJson['executed']);
        $this->assertSame(2, $secondJson['skipped']);
        $this->assertCount(1, $this->notifications->calls);
        $this->assertSame('succeeded', JobRunState::query()->where('id', $dedupe->id)->sole()->status);
    }

    public function test_purchase_due_builtin_uses_threshold_config(): void
    {
        $today = CarbonImmutable::today();
        $this->app->make(ConfigService::class)->set($this->tenant->id, 'tenant', null, 'threshold.purchase_remind_days', 2);

        $registry = PackRegistry::query()->where('pack_id', 'DEMO')->where('version', '1.0.0')->firstOrFail();
        $manifest = $registry->manifest;
        $manifest['files']['entities']['entities'][] = [
            'key' => 'purchase_order',
            'table_name' => 'purchase_order',
            'fields' => [
                ['key' => 'order_no', 'type' => 'string', 'length' => 32, 'required' => true],
                ['key' => 'status', 'type' => 'string', 'length' => 16],
                ['key' => 'plan_delivery_date', 'type' => 'date'],
            ],
        ];
        $registry->forceFill(['manifest' => $manifest])->save();

        $schema = 'tenant_'.$this->tenant->id;
        $poTable = SqlNaming::physicalTable('purchase_order');
        DB::statement(<<<SQL
            create table "{$schema}"."{$poTable}" (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                order_no varchar(32) not null,
                status varchar(16),
                plan_delivery_date date,
                record_status varchar(16) not null default 'active',
                version integer not null default 1,
                created_at timestamptz not null default now(),
                created_by bigint,
                updated_at timestamptz,
                updated_by bigint
            )
        SQL);
        $orderId = (int) DB::table($schema.'.purchase_order')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'order_no' => 'PO-1001',
            'status' => 'pending',
            'plan_delivery_date' => $today->addDays(1)->toDateString(),
        ]);
        DB::table($schema.'.purchase_order')->insert([
            'tenant_id' => $this->tenant->id,
            'order_no' => 'PO-1002',
            'status' => 'pending',
            'plan_delivery_date' => $today->addDays(10)->toDateString(),
        ]);

        $this->installAutomation('A2', $this->baseRule(
            'A2',
            ['type' => 'schedule', 'cron' => '*/10 * * * *', 'scan' => 'purchase_due'],
            [[
                'type' => 'notify',
                'rule_node' => 'purchase.due',
                'recipients' => ['R1'],
                'vars' => ['order_no' => '${record.order_no}'],
            ]],
            ['conditions' => ['due_in_days <= threshold.remind_days']],
        ));

        $result = $this->runScan(['--rule' => 'A2', '--tenant' => (string) $this->tenant->id]);
        $this->assertSame(0, $result['code'], $result['raw']);
        $this->assertNotNull($result['json']);
        $this->assertSame(1, $result['json']['executed']);
        $this->assertSame(1, $result['json']['scanned']);
        $this->assertCount(1, $this->notifications->calls);
        $call = $this->notifications->calls[0];
        $this->assertSame('purchase.due', $call['ruleNode']);
        $this->assertSame('PO-1001', $call['vars']['order_no']);
        $this->assertSame(1, $call['vars']['due_in_days']);
        $this->assertSame($orderId, $call['context']['record_id']);
    }

    public function test_scan_registry_exposes_builtins_and_rejects_invalid_config(): void
    {
        $registry = $this->app->make(ScanRegistry::class);
        foreach (['purchase_due', 'task_overdue', 'no_clock_in', 'delivery_due'] as $name) {
            $this->assertContains($name, $registry->names());
        }

        $purchase = $registry->resolve('purchase_due');
        $this->assertSame(['purchase_order', 'plan_delivery_date'], [$purchase['entity'], $purchase['time_field']]);
        $overdue = $registry->resolve('task_overdue');
        $this->assertSame(['design_task', 'plan_finish', true], [$overdue['entity'], $overdue['time_field'], $overdue['overdue_only']]);
        $clockIn = $registry->resolve('no_clock_in');
        $this->assertSame(['work_time_record', 'start_time', ['end_time' => null]], [$clockIn['entity'], $clockIn['time_field'], $clockIn['filters']]);
        $delivery = $registry->resolve('delivery_due');
        $this->assertSame(['delivery_acceptance', 'delivery_date'], [$delivery['entity'], $delivery['time_field']]);

        $generic = $registry->resolve(['entity' => 'demo_item', 'time_field' => 'start_date', 'filters' => ['status' => 'draft']]);
        $this->assertSame(['generic', 'demo_item', 'start_date'], [$generic['name'], $generic['entity'], $generic['time_field']]);

        $this->expectAutomationError(AutomationException::INVALID_DEFINITION, fn () => $registry->resolve('missing_scan'));
        $this->expectAutomationError(AutomationException::INVALID_DEFINITION, fn () => $registry->resolve(['entity' => 'demo_item']));
    }

    public function test_schedule_rule_without_scan_is_skipped_and_command_filters_tenant(): void
    {
        $this->installAutomation('A3', $this->baseRule(
            'A3',
            ['type' => 'schedule', 'cron' => '0 8 * * *'],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ));

        $result = $this->runScan(['--tenant' => $this->tenant->tenant_code]);
        $this->assertSame(0, $result['code'], $result['raw']);
        $this->assertNotNull($result['json']);
        $this->assertSame(0, $result['json']['executed']);
        $this->assertSame(0, $result['json']['failed']);
        $rule = $result['json']['tenants'][0]['rules'][0];
        $this->assertSame('skipped', $rule['status']);
        $this->assertSame('no_scan', $rule['reason']);
        $this->assertSame([], $this->notifications->calls);

        $missing = $this->runScan(['--tenant' => 'NO-SUCH-TENANT']);
        $this->assertSame(1, $missing['code']);
        $this->assertNotNull($missing['json']);
        $this->assertSame('TENANT_NOT_FOUND', $missing['json']['error_code']);
    }

    public function test_scan_rule_lock_prevents_concurrent_run(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-LOCK1',
            'status' => 'draft',
            'start_date' => CarbonImmutable::today()->addDays(1)->toDateString(),
        ]);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            [
                'type' => 'schedule',
                'cron' => '*/10 * * * *',
                'scan' => ['entity' => 'demo_item', 'filters' => ['status' => 'draft'], 'time_field' => 'start_date', 'advance_days_expr' => 3],
            ],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ));

        JobRunState::create([
            'tenant_id' => $this->tenant->id,
            'job_key' => 'automation.scan:A1',
            'run_id' => (string) Str::uuid(),
            'idempotency_key' => 'automation.lock:A1',
            'status' => 'running',
            'retries' => 0,
            'alert_flag' => false,
            'lock_owner' => 'other-worker',
            'lock_expires_at' => CarbonImmutable::now()->addMinutes(5),
        ]);

        $result = $this->runScan(['--tenant' => (string) $this->tenant->id]);
        $this->assertSame(0, $result['code'], $result['raw']);
        $rule = $result['json']['tenants'][0]['rules'][0];
        $this->assertSame('skipped', $rule['status']);
        $this->assertSame('tenant_rule_locked', $rule['reason']);
        $this->assertSame([], $this->notifications->calls);
        $this->assertSame(0, JobRunState::query()->where('idempotency_key', 'A1:demo_item:'.$itemId.':'.CarbonImmutable::today()->toDateString())->count());
        $lock = JobRunState::query()->where('idempotency_key', 'automation.lock:A1')->sole();
        $this->assertSame('other-worker', $lock->lock_owner);
        $this->assertSame('running', $lock->status);
    }

    public function test_scan_failure_retries_and_alerts_admins_after_three_consecutive_failures(): void
    {
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            [
                'type' => 'schedule',
                'cron' => '*/10 * * * *',
                'scan' => ['entity' => 'demo_item', 'time_field' => 'does_not_exist', 'advance_days_expr' => 0],
            ],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $result = $this->runScan(['--tenant' => (string) $this->tenant->id]);
            $this->assertSame(1, $result['code'], $result['raw']);
            $this->assertNotNull($result['json']);
            $this->assertSame(1, $result['json']['failed']);
            $rule = $result['json']['tenants'][0]['rules'][0];
            $this->assertSame('failed', $rule['status']);
            $this->assertSame('AUTOMATION_INVALID_DEFINITION', $rule['error_code']);
        }

        $run = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('idempotency_key', 'A1:demo_item:0:'.CarbonImmutable::today()->toDateString())
            ->sole();
        $this->assertSame('failed', $run->status);
        $this->assertSame(3, $run->retries);
        $this->assertTrue($run->alert_flag);
        $this->assertSame(3, $this->automationLogs()->where('action', 'automation.failed')->count());

        $this->assertCount(1, $this->notifications->calls);
        $alert = $this->notifications->calls[0];
        $this->assertSame('automation.failure', $alert['ruleNode']);
        $this->assertSame([['type' => 'role', 'role_code' => 'R12']], $alert['recipients']);
        $this->assertSame(3, $alert['vars']['retries']);
        $this->assertSame('schedule', $alert['context']['trigger']);
    }

    /**
     * @param  array<string, string|bool>  $options
     * @return array{code: int, raw: string, json: array<string, mixed>|null}
     */
    private function runScan(array $options = []): array
    {
        $code = Artisan::call('automation:scan', array_merge(['--json' => true], $options));
        $raw = Artisan::output();
        $decoded = json_decode($raw, true);

        return [
            'code' => $code,
            'raw' => $raw,
            'json' => is_array($decoded) ? $decoded : null,
        ];
    }
}
