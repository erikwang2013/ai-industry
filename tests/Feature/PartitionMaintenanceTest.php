<?php

namespace Tests\Feature;

use App\Domain\Maintenance\PartitionManager;
use App\Models\OperationLog;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PartitionMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_operation_log_is_range_partitioned_by_created_at(): void
    {
        $relation = DB::selectOne(<<<'SQL'
            select c.relkind, pt.partstrat, pg_get_partkeydef(c.oid) as partkeydef
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            join pg_partitioned_table pt on pt.partrelid = c.oid
            where n.nspname = 'core' and c.relname = 'erik_operation_log'
        SQL);

        $this->assertNotNull($relation);
        $this->assertSame('p', $relation->relkind);
        $this->assertSame('r', $relation->partstrat);
        $this->assertSame('RANGE (created_at)', $relation->partkeydef);

        $current = CarbonImmutable::now('UTC')->startOfMonth();
        $next = $current->addMonthsNoOverflow(1);
        $status = (new PartitionManager)->status('core.operation_log');
        $names = array_column($status['partitions'], 'name');

        $this->assertContains('erik_operation_log_'.$current->format('Y_m'), $names);
        $this->assertContains('erik_operation_log_'.$next->format('Y_m'), $names);
        $this->assertContains('erik_operation_log_default', $names);
        $this->assertTrue($status['partitioned']);

        $default = collect($status['partitions'])->firstWhere('name', 'erik_operation_log_default');
        $this->assertIsArray($default);
        $this->assertTrue($default['is_default']);
        $this->assertSame('DEFAULT', strtoupper(trim($default['bound'])));
    }

    public function test_rows_route_to_monthly_partition_and_fallback_to_default(): void
    {
        $log = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => 'create',
            'object_type' => 'probe',
            'request_id' => 'req-route-current',
            'result' => 'success',
        ]);

        $this->assertGreaterThan(0, $log->id);
        $current = CarbonImmutable::now('UTC')->startOfMonth();
        $this->assertSame(
            'erik_operation_log_'.$current->format('Y_m'),
            $this->partitionOf($log->id),
        );

        $nextStart = $current->addMonthsNoOverflow(1);
        $nextId = $this->insertLogAt($nextStart, 'next-boundary');
        $this->assertSame('erik_operation_log_'.$nextStart->format('Y_m'), $this->partitionOf($nextId));

        $oldId = $this->insertLogAt(CarbonImmutable::parse('2020-01-15T00:00:00Z'), 'old-row');
        $this->assertSame('erik_operation_log_default', $this->partitionOf($oldId));

        $second = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => 'update',
            'object_type' => 'probe',
            'request_id' => 'req-route-current-2',
            'result' => 'success',
        ]);

        $this->assertGreaterThan($log->id, $second->id);
        $this->assertSame(4, OperationLog::count());
        $this->assertSame('create', OperationLog::query()->findOrFail($log->id)->action);
    }

    public function test_database_triggers_reject_update_delete_and_truncate(): void
    {
        $log = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'human',
            'terminal' => 'pc',
            'action' => 'create',
            'object_type' => 'probe',
            'request_id' => 'req-append-only',
            'result' => 'success',
        ]);

        $this->assertSqlState('42501', fn () => DB::table('core.operation_log')
            ->where('id', $log->id)
            ->update(['action' => 'tampered']));
        $this->assertSqlState('42501', fn () => DB::table('core.operation_log')
            ->where('id', $log->id)
            ->delete());
        $this->assertSqlState('42501', fn () => DB::statement('truncate table core.erik_operation_log'));

        $this->assertSame('create', DB::table('core.operation_log')->where('id', $log->id)->value('action'));
    }

    public function test_ensure_partitions_creates_future_months_idempotently(): void
    {
        $manager = new PartitionManager;
        $from = CarbonImmutable::parse('2030-01-15T12:34:56Z');

        $first = $manager->ensurePartitions($from, 2);

        $this->assertSame('core.erik_operation_log', $first['table']);
        $this->assertSame([
            'erik_operation_log_2030_01',
            'erik_operation_log_2030_02',
            'erik_operation_log_2030_03',
        ], $first['created']);
        $this->assertContains('erik_operation_log_default', $first['existing']);

        $second = $manager->ensurePartitions($from, 2);

        $this->assertSame([], $second['created']);
        foreach (['erik_operation_log_2030_01', 'erik_operation_log_2030_02', 'erik_operation_log_2030_03', 'erik_operation_log_default'] as $name) {
            $this->assertContains($name, $second['existing']);
        }

        $names = array_column($manager->status('core.operation_log')['partitions'], 'name');
        $this->assertContains('erik_operation_log_2030_03', $names);
    }

    public function test_ensure_partitions_rejects_negative_months_ahead(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PartitionManager)->ensurePartitions(null, -1);
    }

    public function test_archive_before_dry_run_lists_candidates_without_detaching(): void
    {
        $manager = new PartitionManager;
        $manager->ensurePartitions(CarbonImmutable::parse('2025-01-01T00:00:00Z'), 1);
        $januaryId = $this->insertLogAt(CarbonImmutable::parse('2025-01-10T08:00:00Z'), 'january');
        $februaryId = $this->insertLogAt(CarbonImmutable::parse('2025-02-10T08:00:00Z'), 'february');

        $result = $manager->archiveBefore(CarbonImmutable::parse('2025-02-01T00:00:00Z'), true);

        $this->assertTrue($result['dry_run']);
        $this->assertSame([], $result['archived']);
        $this->assertCount(1, $result['candidates']);
        $candidate = $result['candidates'][0];
        $this->assertSame('erik_operation_log_2025_01', $candidate['partition']);
        $this->assertSame('erik_operation_log_archive_2025_01', $candidate['archive_name']);
        $this->assertSame('2025-02-01T00:00:00+00:00', $candidate['upper_bound']);

        $this->assertTrue($this->relationExists('erik_operation_log_2025_01'));
        $this->assertFalse($this->relationExists('erik_operation_log_archive_2025_01'));
        $this->assertSame('erik_operation_log_2025_01', $this->partitionOf($januaryId));
        $this->assertSame('erik_operation_log_2025_02', $this->partitionOf($februaryId));
        $this->assertSame(2, OperationLog::count());
    }

    public function test_archive_before_detaches_and_renames_old_partition_preserving_data(): void
    {
        $manager = new PartitionManager;
        $manager->ensurePartitions(CarbonImmutable::parse('2025-01-01T00:00:00Z'), 1);
        $januaryId = $this->insertLogAt(CarbonImmutable::parse('2025-01-10T08:00:00Z'), 'january');
        $februaryId = $this->insertLogAt(CarbonImmutable::parse('2025-02-10T08:00:00Z'), 'february');

        $result = $manager->archiveBefore(CarbonImmutable::parse('2025-02-01T00:00:00Z'));

        $this->assertFalse($result['dry_run']);
        $this->assertCount(1, $result['archived']);
        $this->assertSame('erik_operation_log_archive_2025_01', $result['archived'][0]['archive_name']);

        $this->assertFalse($this->relationExists('erik_operation_log_2025_01'));
        $this->assertTrue($this->relationExists('erik_operation_log_archive_2025_01'));

        $archiveRows = DB::table('core.operation_log_archive_2025_01')->get();
        $this->assertCount(1, $archiveRows);
        $this->assertSame($januaryId, (int) $archiveRows[0]->id);

        $this->assertSame(1, OperationLog::count());
        $this->assertSame('february', OperationLog::query()->findOrFail($februaryId)->action);
        $this->assertNull(OperationLog::query()->find($januaryId));

        $names = array_column($manager->status('core.operation_log')['partitions'], 'name');
        $this->assertNotContains('erik_operation_log_2025_01', $names);
        $this->assertContains('erik_operation_log_2025_02', $names);

        $fresh = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => 'create',
            'object_type' => 'probe',
            'request_id' => 'req-after-archive',
            'result' => 'success',
        ]);
        $this->assertTrue($fresh->exists);

        $repeat = $manager->archiveBefore(CarbonImmutable::parse('2025-02-01T08:00:00Z'));
        $this->assertSame([], $repeat['candidates']);
        $this->assertSame([], $repeat['archived']);
    }

    public function test_archive_before_refuses_to_overwrite_existing_archive_table(): void
    {
        $manager = new PartitionManager;
        $manager->ensurePartitions(CarbonImmutable::parse('2025-01-01T00:00:00Z'), 0);
        $this->insertLogAt(CarbonImmutable::parse('2025-01-10T08:00:00Z'), 'january');
        DB::statement('create table core.erik_operation_log_archive_2025_01 (id bigint)');

        try {
            $manager->archiveBefore(CarbonImmutable::parse('2025-02-01T00:00:00Z'));
            $this->fail('Expected archive target collision to throw.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('already exists', $exception->getMessage());
        }

        $this->assertTrue($this->relationExists('erik_operation_log_2025_01'));
        $this->assertSame(1, OperationLog::count());
    }

    public function test_unknown_table_fails_with_clear_error(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not registered');

        (new PartitionManager)->status('core.not_registered');
    }

    public function test_partitions_command_report_ensure_and_archive_json(): void
    {
        $exit = Artisan::call('maintenance:partitions', ['--report' => true, '--json' => true]);
        $this->assertSame(0, $exit);
        $report = $this->decodeJson(Artisan::output());
        $this->assertSame('report', $report['action']);
        $this->assertSame('core.erik_operation_log', $report['tables'][0]['table']);
        $this->assertNotEmpty($report['tables'][0]['partitions']);

        $exit = Artisan::call('maintenance:partitions', ['--ensure' => true, '--months' => '3', '--json' => true]);
        $this->assertSame(0, $exit);
        $ensure = $this->decodeJson(Artisan::output());
        $this->assertSame('ensure', $ensure['action']);
        $this->assertSame(3, $ensure['months_ahead']);
        $this->assertNotEmpty($ensure['tables'][0]['created']);
        $this->assertNotEmpty($ensure['tables'][0]['existing']);

        $exit = Artisan::call('maintenance:partitions', ['--ensure' => true, '--months' => '3', '--json' => true]);
        $this->assertSame(0, $exit);
        $second = $this->decodeJson(Artisan::output());
        $this->assertSame([], $second['tables'][0]['created']);

        $audit = OperationLog::query()
            ->where('action', 'maintenance.partitions.ensure')
            ->where('object_type', 'partition_maintenance')
            ->get();
        $this->assertCount(2, $audit);
        $this->assertSame('system', $audit[0]->actor_type);

        $manager = new PartitionManager;
        $manager->ensurePartitions(CarbonImmutable::parse('2025-01-01T00:00:00Z'), 1);
        $this->insertLogAt(CarbonImmutable::parse('2025-01-10T08:00:00Z'), 'january');

        $exit = Artisan::call('maintenance:partitions', [
            '--archive-before' => '2025-02-01',
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $dryRun = $this->decodeJson(Artisan::output());
        $this->assertTrue($dryRun['dry_run']);
        $this->assertCount(1, $dryRun['tables'][0]['candidates']);
        $this->assertSame([], $dryRun['tables'][0]['archived']);
        $this->assertTrue($this->relationExists('erik_operation_log_2025_01'));

        $exit = Artisan::call('maintenance:partitions', [
            '--archive-before' => '2025-02-01',
            '--confirm' => true,
            '--json' => true,
        ]);
        $this->assertSame(0, $exit);
        $archived = $this->decodeJson(Artisan::output());
        $this->assertFalse($archived['dry_run']);
        $this->assertCount(1, $archived['tables'][0]['archived']);
        $this->assertTrue($this->relationExists('erik_operation_log_archive_2025_01'));
        $this->assertFalse($this->relationExists('erik_operation_log_2025_01'));

        $this->assertSame(1, OperationLog::query()->where('action', 'maintenance.partitions.archive')->count());
    }

    public function test_partitions_command_rejects_invalid_options(): void
    {
        $exit = Artisan::call('maintenance:partitions', [
            '--table' => 'core.unknown',
            '--report' => true,
            '--json' => true,
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Unknown table', $this->decodeJson(Artisan::output())['error']);

        $exit = Artisan::call('maintenance:partitions', [
            '--archive-before' => 'not-a-date',
            '--json' => true,
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Invalid --archive-before', $this->decodeJson(Artisan::output())['error']);

        $exit = Artisan::call('maintenance:partitions', ['--confirm' => true, '--json' => true]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--confirm requires', $this->decodeJson(Artisan::output())['error']);
    }

    public function test_migration_down_restores_plain_table_and_up_repartitions(): void
    {
        $migration = require database_path('migrations/2026_12_27_000000_partition_operation_log.php');
        $firstId = $this->insertLogAt(CarbonImmutable::now('UTC'), 'first');
        $secondId = $this->insertLogAt(CarbonImmutable::now('UTC'), 'second');
        $before = DB::table('core.operation_log')->orderBy('id')->get(['id', 'action', 'created_at'])->all();

        $migration->down();

        $this->assertSame('r', $this->relkind('erik_operation_log'));
        $this->assertSame('id', DB::selectOne(<<<'SQL'
            select a.attname
            from pg_constraint c
            cross join lateral unnest(c.conkey) as k(attnum)
            join pg_attribute a on a.attrelid = c.conrelid and a.attnum = k.attnum
            where c.conrelid = 'core.erik_operation_log'::regclass and c.contype = 'p'
        SQL)->attname);

        $after = DB::table('core.operation_log')->orderBy('id')->get(['id', 'action', 'created_at'])->all();
        $this->assertEquals($before, $after);

        $indexes = array_map(
            static fn (object $row): string => (string) $row->indexname,
            DB::select("select indexname from pg_catalog.pg_indexes where schemaname = 'core' and tablename = ?", ['erik_operation_log']),
        );
        sort($indexes);
        $this->assertSame(['erik_operation_log_pkey', 'idx_log_req', 'idx_log_tenant_obj', 'idx_log_tenant_time'], $indexes);

        $triggers = array_map(
            static fn (object $row): string => (string) $row->tgname,
            DB::select("select tgname from pg_catalog.pg_trigger where tgrelid = 'core.erik_operation_log'::regclass and not tgisinternal"),
        );
        sort($triggers);
        $this->assertSame(['trg_operation_log_append_only', 'trg_operation_log_no_truncate'], $triggers);

        $third = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => 'third',
            'object_type' => 'probe',
            'request_id' => 'req-plain-third',
            'result' => 'success',
        ]);
        $this->assertGreaterThan($secondId, $third->id);
        $this->assertSame(3, OperationLog::count());

        $migration->up();

        $this->assertSame('p', $this->relkind('erik_operation_log'));
        $this->assertSame(3, OperationLog::count());
        $this->assertSame('first', OperationLog::query()->findOrFail($firstId)->action);
        $this->assertContains(
            'erik_operation_log_default',
            array_column((new PartitionManager)->status('core.operation_log')['partitions'], 'name'),
        );

        $fourth = OperationLog::create([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => 'fourth',
            'object_type' => 'probe',
            'request_id' => 'req-partition-fourth',
            'result' => 'success',
        ]);
        $this->assertGreaterThan($third->id, $fourth->id);
    }

    public function test_console_schedule_registers_maintenance_tasks_once(): void
    {
        $exit = Artisan::call('schedule:list', ['--json' => true]);
        $this->assertSame(0, $exit);

        $events = $this->decodeJson(Artisan::output());
        $commands = array_column($events, 'command');

        $partitionEvents = array_values(array_filter(
            $commands,
            static fn (string $command): bool => str_contains($command, 'maintenance:partitions --ensure --months=2'),
        ));
        $storageEvents = array_values(array_filter(
            $commands,
            static fn (string $command): bool => str_contains($command, 'maintenance:storage-report --json'),
        ));

        $this->assertCount(1, $partitionEvents);
        $this->assertCount(1, $storageEvents);

        foreach ($events as $event) {
            if (str_contains((string) $event['command'], 'maintenance:')) {
                $this->assertSame('0 0 * * *', $event['expression']);
            }
        }
    }

    private function insertLogAt(CarbonImmutable $createdAt, string $action): int
    {
        return (int) DB::table('core.operation_log')->insertGetId([
            'tenant_id' => 1,
            'actor_type' => 'system',
            'terminal' => 'service',
            'action' => $action,
            'object_type' => 'probe',
            'request_id' => 'req-'.uniqid(),
            'result' => 'success',
            'created_at' => $createdAt->utc(),
        ]);
    }

    private function partitionOf(int $id): string
    {
        $partition = DB::selectOne('select tableoid::regclass::text as partition from core.erik_operation_log where id = ?', [$id]);

        $this->assertNotNull($partition);

        return (string) $partition->partition;
    }

    private function relationExists(string $name): bool
    {
        return DB::selectOne(
            "select 1 as found from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = 'core' and c.relname = ?",
            [$name],
        ) !== null;
    }

    private function relkind(string $table): string
    {
        $row = DB::selectOne(
            "select c.relkind from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = 'core' and c.relname = ?",
            [$table],
        );

        return is_object($row) ? (string) $row->relkind : '';
    }

    /**
     * @return array<mixed>
     */
    private function decodeJson(string $output): array
    {
        $decoded = json_decode(trim($output), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * Run a write inside a savepoint and assert its PostgreSQL SQLSTATE, keeping the test transaction usable.
     */
    private function assertSqlState(string $expected, Closure $write): void
    {
        try {
            DB::transaction(static function () use ($write): void {
                $write();
            });
        } catch (QueryException $exception) {
            $this->assertSame($expected, $exception->getCode(), $exception->getMessage());

            return;
        }

        $this->fail("Expected SQLSTATE {$expected}, but the statement succeeded.");
    }
}
