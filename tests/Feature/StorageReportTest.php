<?php

namespace Tests\Feature;

use App\Domain\Maintenance\StorageReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StorageReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_aggregates_core_tenant_and_archive_schemas(): void
    {
        DB::statement('create schema tenant_999');
        DB::statement('create table tenant_999.storage_probe (id bigint primary key, payload text)');
        DB::statement("insert into tenant_999.storage_probe (id, payload) values (1, 'probe')");
        DB::statement('create schema "archive_999_20260101T000000Z"');
        DB::statement('create table "archive_999_20260101T000000Z".storage_probe (id bigint)');
        DB::statement('insert into "archive_999_20260101T000000Z".storage_probe (id) values (1)');

        $report = (new StorageReportService)->report(1024, 10);

        $schemas = [];
        foreach ($report['schemas'] as $schema) {
            $schemas[$schema['schema']] = $schema;
        }

        $this->assertArrayHasKey('core', $schemas);
        $this->assertArrayHasKey('tenant_999', $schemas);
        $this->assertArrayHasKey('archive_999_20260101T000000Z', $schemas);

        $tenant = $schemas['tenant_999'];
        $this->assertSame(1, $tenant['table_count']);
        $this->assertGreaterThan(0, $tenant['total_bytes']);
        $this->assertGreaterThan(0, $tenant['index_bytes']);
        $this->assertSame($tenant['total_mb'], round($tenant['total_bytes'] / 1048576, 3));

        $archive = $schemas['archive_999_20260101T000000Z'];
        $this->assertSame(1, $archive['table_count']);
        $this->assertGreaterThan(0, $archive['total_bytes']);

        $this->assertGreaterThanOrEqual($tenant['total_bytes'] + $archive['total_bytes'], $report['totals']['total_bytes']);
        $this->assertSame(1024.0, $report['warn_mb']);
        $this->assertSame(1024 * 1024 * 1024, $report['threshold_bytes']);
        $this->assertSame([], $report['warnings']);
        $this->assertSame(0, $report['warning_count']);
        $this->assertCount(10, $report['top_tables']);

        $previous = PHP_INT_MAX;
        foreach ($report['top_tables'] as $table) {
            $this->assertLessThanOrEqual($previous, $table['total_bytes']);
            $previous = $table['total_bytes'];
            $this->assertArrayHasKey('estimated_rows', $table);
            $this->assertArrayHasKey('dead_tuples', $table);
            $this->assertArrayHasKey('index_bytes', $table);
        }
    }

    public function test_report_returns_warnings_above_threshold(): void
    {
        $report = (new StorageReportService)->report(0.000001, 3);

        $this->assertSame(1, $report['threshold_bytes']);
        $this->assertNotEmpty($report['warnings']);
        $this->assertSame(count($report['warnings']), $report['warning_count']);
        $this->assertCount(3, $report['top_tables']);

        foreach ($report['warnings'] as $warning) {
            $this->assertGreaterThan($report['threshold_bytes'], $warning['total_bytes']);
        }
    }

    public function test_report_rejects_invalid_arguments(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new StorageReportService)->report(-1, 10);
    }

    public function test_storage_report_command_json_and_fail_on_warn(): void
    {
        $exit = Artisan::call('maintenance:storage-report', ['--json' => true, '--top' => '3']);
        $this->assertSame(0, $exit);
        $report = $this->decodeJson(Artisan::output());
        $this->assertCount(3, $report['top_tables']);
        $this->assertArrayHasKey('schemas', $report);
        $this->assertArrayHasKey('warnings', $report);

        $exit = Artisan::call('maintenance:storage-report', ['--json' => true, '--warn-mb' => '0.000001']);
        $this->assertSame(0, $exit);
        $report = $this->decodeJson(Artisan::output());
        $this->assertGreaterThan(0, $report['warning_count']);

        $exit = Artisan::call('maintenance:storage-report', [
            '--json' => true,
            '--warn-mb' => '0.000001',
            '--fail-on-warn' => true,
        ]);
        $this->assertSame(1, $exit);
        $report = $this->decodeJson(Artisan::output());
        $this->assertGreaterThan(0, $report['warning_count']);
    }

    public function test_storage_report_command_human_output_and_invalid_options(): void
    {
        $exit = Artisan::call('maintenance:storage-report', ['--top' => '2']);
        $this->assertSame(0, $exit);
        $output = Artisan::output();
        $this->assertStringContainsString('Storage report', $output);
        $this->assertStringContainsString('Top 2 tables', $output);

        $exit = Artisan::call('maintenance:storage-report', ['--json' => true, '--top' => '0']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--top must be a positive integer', $this->decodeJson(Artisan::output())['error']);

        $exit = Artisan::call('maintenance:storage-report', ['--json' => true, '--warn-mb' => 'abc']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('--warn-mb must be a non-negative number', $this->decodeJson(Artisan::output())['error']);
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
}
