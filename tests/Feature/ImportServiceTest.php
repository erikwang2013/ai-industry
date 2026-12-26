<?php

namespace Tests\Feature;

use App\Domain\Flow\DomainEvent;
use App\Domain\Import\ImportException;
use App\Domain\Import\ImportService;
use App\Models\OperationLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

class ImportServiceTest extends RecordServiceTestCase
{
    private ImportService $imports;

    protected function setUp(): void
    {
        parent::setUp();
        $this->imports = $this->app->make(ImportService::class);
    }

    public function test_template_contains_required_markers_and_excludes_computed_fields(): void
    {
        $result = $this->imports->template($this->tenant->id, 'demo_item');

        $this->assertSame('demo_item', $result['entity']);
        $this->assertSame('demo_item_import_template.csv', $result['filename']);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $result['content']);
        $this->assertSame(['code', 'title', 'qty', 'status'], $result['required_fields']);
        $this->assertContains('code*', $result['headers']);
        $this->assertContains('qty*', $result['headers']);
        $this->assertContains('status*', $result['headers']);
        $this->assertContains('meta', $result['headers']);
        $this->assertNotContains('total', $result['fields']);
        $this->assertNotContains('total*', $result['headers']);
        $this->assertNotContains('total', $result['headers']);

        $firstLine = strtok(substr($result['content'], 3), "\n");
        $this->assertSame($result['headers'], explode(',', (string) $firstLine));
    }

    public function test_valid_preview_returns_summary_token_and_audit_without_writes(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status', 'price', 'active', 'meta'], [
            ['IMP-A1', '名称一', '2', 'draft', '12.50', 'true', '{"k":"v"}'],
            ['IMP-A2', '名称二', '3', 'done', '8.00', 'false', '[1,2]'],
        ]);
        $before = $this->demoCount();

        $result = $this->imports->preview($this->user, 'demo_item', $csv);

        $this->assertSame($this->demoCount(), $before);
        $this->assertSame('demo_item', $result['entity']);
        $this->assertSame(hash('sha256', $csv), $result['checksum']);
        $this->assertSame(2, $result['total_rows']);
        $this->assertSame(2, $result['valid_rows']);
        $this->assertSame(0, $result['invalid_rows']);
        $this->assertTrue($result['can_commit']);
        $this->assertSame([], $result['errors']);
        $this->assertIsString($result['batch_token']);
        $this->assertNotEmpty($result['batch_token']);
        $this->assertIsString($result['expires_at']);
        $this->assertCount(2, $result['preview']);
        $this->assertSame(2, $result['preview'][0]['row']);
        $this->assertSame(3, $result['preview'][1]['row']);
        $this->assertSame(2, $result['preview'][0]['data']['qty']);
        $this->assertTrue($result['preview'][0]['data']['active']);
        $this->assertSame(['k' => 'v'], $result['preview'][0]['data']['meta']);
        $this->assertSame([1, 2], $result['preview'][1]['data']['meta']);
        $this->assertContains('meta', $result['fields']);

        $log = OperationLog::query()->where('action', 'import.preview')->firstOrFail();
        $this->assertSame('import', $log->object_type);
        $this->assertSame('demo_item', $log->object_id);
        $this->assertSame('success', $log->result);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame($this->user->id, $log->actor_id);
        $this->assertSame($this->tenant->id, $log->tenant_id);
        $this->assertSame('DEMO', $log->pack_id);
        $this->assertIsArray($log->after_json);
        $this->assertTrue($log->after_json['can_commit'] ?? null);
    }

    public function test_preview_errors_cover_required_types_dictionary_dates_json_and_expressions(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status', 'price', 'start_date', 'meta'], [
            ['IMP-E1', '', 'abc', 'legacy', '-5', 'not-a-date', '{"ok":1}'],
            ['IMP-E2', '正常', '1', 'draft', '1.00', '2026-01-01', '{bad'],
            ['IMP-E3', '正常', '1', 'draft', '1.00', '2026-01-01', '123'],
        ]);

        $result = $this->imports->preview($this->user, 'demo_item', $csv);

        $this->assertFalse($result['can_commit']);
        $this->assertNull($result['batch_token']);
        $this->assertNull($result['expires_at']);
        $this->assertSame(3, $result['total_rows']);
        $this->assertSame(0, $result['valid_rows']);
        $this->assertSame(3, $result['invalid_rows']);

        $row2 = $this->rowErrors($result['errors'], 2);
        $row2Fields = array_column($row2, 'field');
        $this->assertContains('title', $row2Fields);
        $this->assertContains('qty', $row2Fields);
        $this->assertContains('status', $row2Fields);
        $this->assertContains('start_date', $row2Fields);
        $this->assertContains('price', $row2Fields);

        $row3 = $this->rowErrors($result['errors'], 3);
        $this->assertContains('meta', array_column($row3, 'field'));
        $this->assertStringContainsString('valid JSON', (string) ($row3[0]['message'] ?? ''));

        $row4 = $this->rowErrors($result['errors'], 4);
        $this->assertContains('meta', array_column($row4, 'field'));
        $this->assertStringContainsString('JSON object or array', (string) ($row4[0]['message'] ?? ''));
    }

    public function test_preview_errors_cover_row_shape_db_unique_and_in_batch_unique_keys(): void
    {
        RecordTestKit::seedDemo($this->tenant, ['code' => 'DUP-0001']);

        $csv = $this->csv(['code', 'title', 'qty', 'status', 'mode', 'reason'], [
            ['DUP-0001', '重复', '1', 'draft', '', ''],
            ['DUP-0002', '组合', '1', 'draft', 'fast', 'same'],
            ['DUP-0003', '组合', '1', 'draft', 'fast', 'same'],
            ['DUP-0004', '少列', '1'],
        ]);

        $result = $this->imports->preview($this->user, 'demo_item', $csv);
        $this->assertSame(3, $result['invalid_rows']);
        $this->assertSame(1, $result['valid_rows']);
        $this->assertContains('code', array_column($this->rowErrors($result['errors'], 2), 'field'));

        $row4 = $this->rowErrors($result['errors'], 4);
        $this->assertContains('mode', array_column($row4, 'field'));
        $this->assertStringContainsString('duplicates row 3', (string) ($row4[0]['message'] ?? ''));

        $row5 = $this->rowErrors($result['errors'], 5);
        $this->assertContains('__row', array_column($row5, 'field'));
    }

    public function test_preview_rejects_bad_headers_format_encoding_and_limits(): void
    {
        $missing = $this->expectImportError('IMPORT_HEADER_INVALID', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            $this->csv(['code', 'title', 'status'], [['IMP-H1', '名称', 'draft']]),
        ));
        $this->assertStringContainsString('qty', implode(' ', $this->flattenErrors($missing->errors)));

        $unknown = $this->expectImportError('IMPORT_HEADER_INVALID', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            $this->csv(['code', 'title', 'qty', 'status', 'bogus'], [['IMP-H2', '名称', '1', 'draft', 'x']]),
        ));
        $this->assertStringContainsString('bogus', implode(' ', $this->flattenErrors($unknown->errors)));

        $this->expectImportError('IMPORT_HEADER_INVALID', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            $this->csv(['code', 'code', 'title', 'qty', 'status'], [['IMP-H3', 'IMP-H3', '名称', '1', 'draft']]),
        ));

        $xlsx = $this->expectImportError('IMPORT_FORMAT_UNSUPPORTED', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "code,title,qty,status\nIMP-H4,名称,1,draft\n",
            'items.xlsx',
        ));
        $this->assertStringContainsString('XLSX/XLS files are not supported', $xlsx->getMessage());

        $this->expectImportError('IMPORT_FORMAT_UNSUPPORTED', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "PK\x03\x04binary",
        ));

        $this->expectImportError('IMPORT_INVALID_FILE', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "\xFF\xFEcode",
        ));

        $this->expectImportError('IMPORT_INVALID_FILE', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "code,title,qty,status\nIMP-H5,\xC3\x28,1,draft\n",
        ));

        $this->expectImportError('IMPORT_INVALID_FILE', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "code,title,qty,status\n",
        ));

        config(['import.max_rows' => 1]);
        $this->expectImportError('IMPORT_LIMIT_EXCEEDED', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            $this->csv(['code', 'title', 'qty', 'status'], [
                ['IMP-H6', '名称', '1', 'draft'],
                ['IMP-H7', '名称', '1', 'draft'],
            ]),
        ));

        config(['import.max_rows' => 100]);
        config(['import.max_bytes' => 10]);
        $this->expectImportError('IMPORT_LIMIT_EXCEEDED', 422, fn () => $this->imports->preview(
            $this->user,
            'demo_item',
            "code,title,qty,status\nIMP-H8,名称,1,draft\n",
        ));
    }

    public function test_preview_accepts_bom_star_headers_case_insensitive_and_preview_rows_limit(): void
    {
        config(['import.preview_rows' => 1]);
        $csv = "\xEF\xBB\xBF".$this->csv(['CODE*', 'title', 'qty*', 'status*'], [
            ['IMP-B1', '名称', '1', 'draft'],
            ['IMP-B2', '名称', '1', 'done'],
        ]);

        $result = $this->imports->preview($this->user, 'demo_item', $csv);

        $this->assertTrue($result['can_commit']);
        $this->assertSame(2, $result['valid_rows']);
        $this->assertCount(1, $result['preview']);
        $this->assertSame('IMP-B1', $result['preview'][0]['data']['code']);
    }

    public function test_commit_with_preview_token_writes_rows_with_human_audit_and_is_idempotent(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status', 'active', 'meta'], [
            ['IMP-T1', '令牌一', '2', 'draft', 'true', '{"a":1}'],
            ['IMP-T2', '令牌二', '3', 'done', 'false', '{"b":2}'],
        ]);
        $preview = $this->imports->preview($this->user, 'demo_item', $csv);
        $token = (string) $preview['batch_token'];

        $result = $this->imports->commit($this->user, null, $token, null, null);

        $this->assertSame('completed', $result['status']);
        $this->assertSame('demo_item', $result['entity']);
        $this->assertSame(2, $result['total']);
        $this->assertSame(2, $result['imported']);
        $this->assertSame(0, $result['failed']);
        $this->assertEquals(['total' => 2, 'imported' => 2, 'failed' => 0], $result['counts']);
        $this->assertSame([], $result['errors']);
        $this->assertSame(hash('sha256', $csv), $result['checksum']);
        $this->assertCount(2, $result['record_ids']);
        $this->assertSame(2, $this->demoCount());

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'IMP-T1')->first();
        $this->assertNotNull($row);
        $this->assertSame('令牌一', $row->title);
        $this->assertSame(2, (int) $row->qty);
        $this->assertSame('draft', $row->status);
        $this->assertSame($this->tenant->id, (int) $row->tenant_id);
        $this->assertSame($this->user->id, (int) $row->created_by);
        $this->assertSame($this->user->id, (int) $row->updated_by);
        $this->assertSame(1, (int) $row->version);

        $commitLog = OperationLog::query()->where('action', 'import.commit')->where('result', 'success')->firstOrFail();
        $this->assertSame('import', $commitLog->object_type);
        $this->assertSame($result['batch_id'], $commitLog->object_id);
        $this->assertSame('human', $commitLog->actor_type);
        $this->assertSame($this->user->id, $commitLog->actor_id);
        $this->assertSame($this->tenant->id, $commitLog->tenant_id);
        $this->assertSame('DEMO', $commitLog->pack_id);

        $recordLogs = OperationLog::query()->where('action', 'record.create')->where('object_type', 'demo_item')->get();
        $this->assertCount(2, $recordLogs);
        foreach ($recordLogs as $recordLog) {
            $this->assertSame('human', $recordLog->actor_type);
            $this->assertSame($this->user->id, $recordLog->actor_id);
            $this->assertSame($this->tenant->id, $recordLog->tenant_id);
            $this->assertSame('DEMO', $recordLog->pack_id);
        }

        $replay = $this->imports->commit($this->user, null, $token, null, null);
        $this->assertSame($result['batch_id'], $replay['batch_id']);
        $this->assertSame($result['record_ids'], $replay['record_ids']);
        $this->assertSame(2, $this->demoCount());
    }

    public function test_token_validation_covers_tamper_expiry_content_entity_cache_and_actor_mismatch(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [['IMP-K1', '校验', '1', 'draft']]);
        $preview = $this->imports->preview($this->user, 'demo_item', $csv);
        $token = (string) $preview['batch_token'];

        $this->expectImportError('IMPORT_TOKEN_INVALID', 422, fn () => $this->imports->commit($this->user, null, $token.'x', null, null));

        $other = $this->csv(['code', 'title', 'qty', 'status'], [['IMP-K2', '篡改', '1', 'draft']]);
        $this->expectImportError('IMPORT_CONTENT_MISMATCH', 422, fn () => $this->imports->commit($this->user, null, $token, $other, null));
        $this->expectImportError('IMPORT_ENTITY_MISMATCH', 422, fn () => $this->imports->commit($this->user, 'mold_project', $token, null, null));

        Cache::flush();
        $this->expectImportError('IMPORT_TOKEN_INVALID', 422, fn () => $this->imports->commit($this->user, null, $token, null, null));

        $fresh = $this->imports->preview($this->user, 'demo_item', $csv);
        try {
            $this->travel(16)->minutes();
            $this->expectImportError('IMPORT_TOKEN_EXPIRED', 422, fn () => $this->imports->commit($this->user, null, (string) $fresh['batch_token'], null, null));
        } finally {
            $this->travelBack();
        }

        $sameTenantOther = RecordTestKit::createEntityAdmin($this->tenant);
        $pending = $this->imports->preview($this->user, 'demo_item', $csv);
        $this->expectImportError('IMPORT_TOKEN_FORBIDDEN', 403, fn () => $this->imports->commit($sameTenantOther, null, (string) $pending['batch_token'], null, null));
        $denied = OperationLog::query()->where('action', 'import.commit')->where('result', 'denied')->firstOrFail();
        $this->assertSame('token_actor_mismatch', $denied->reason);
        $this->assertSame($sameTenantOther->id, $denied->actor_id);

        $tenantB = $this->createSecondTenant();
        $userB = RecordTestKit::createEntityAdmin($tenantB);
        $this->expectImportError('IMPORT_TOKEN_FORBIDDEN', 403, fn () => $this->imports->commit($userB, null, (string) $pending['batch_token'], null, null));
        $this->assertSame(0, $this->demoCount());
    }

    public function test_direct_commit_revalidates_rolls_back_and_reports_validation_failure(): void
    {
        $this->expectImportError('IMPORT_ENTITY_REQUIRED', 422, fn () => $this->imports->commit($this->user, null, null, 'code,title', null));
        $this->expectImportError('IMPORT_CONTENT_REQUIRED', 422, fn () => $this->imports->commit($this->user, 'demo_item', null, null, null));

        $bad = $this->csv(['code', 'title', 'qty', 'status'], [
            ['IMP-D1', '直接一', '1', 'draft'],
            ['IMP-D2', '直接二', '1', 'legacy'],
        ]);
        $error = $this->expectImportError('IMPORT_VALIDATION_FAILED', 422, fn () => $this->imports->commit($this->user, 'demo_item', null, $bad, null));
        $this->assertIsString($error->errors['batch_id'] ?? null);
        $this->assertSame('demo_item', $error->errors['entity'] ?? null);
        $this->assertSame(['total' => 2, 'imported' => 0, 'failed' => 2], $error->errors['counts'] ?? null);
        $rows = $error->errors['rows'] ?? null;
        $this->assertIsArray($rows);
        $this->assertSame(3, $rows[0]['row'] ?? null);
        $this->assertSame('status', $rows[0]['field'] ?? null);
        $this->assertSame(0, $this->demoCount());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->where('object_type', 'demo_item')->count());

        $errorLog = OperationLog::query()->where('action', 'import.commit')->where('result', 'error')->firstOrFail();
        $this->assertSame('validation_failed', $errorLog->reason);
        $this->assertSame($this->user->id, $errorLog->actor_id);
        $this->assertIsArray($errorLog->after_json);
        $this->assertSame(1, $errorLog->after_json['error_count'] ?? null);

        $good = $this->csv(['code', 'title', 'qty', 'status'], [['IMP-D3', '直接三', '1', 'draft']]);
        $result = $this->imports->commit($this->user, 'demo_item', null, $good, null);
        $this->assertSame(1, $result['imported']);
        $this->assertSame(1, $this->demoCount());
    }

    public function test_commit_idempotency_key_replays_and_rejects_mismatch(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [['IMP-I1', '幂等一', '1', 'draft']]);
        $first = $this->imports->commit($this->user, 'demo_item', null, $csv, 'import-key-1');
        $second = $this->imports->commit($this->user, 'demo_item', null, $csv, 'import-key-1');

        $this->assertSame($first['batch_id'], $second['batch_id']);
        $this->assertSame($first['record_ids'], $second['record_ids']);
        $this->assertSame(1, $this->demoCount());
        $this->assertSame(1, DB::table('core.job_run_state')->where('idempotency_key', 'operation:import.commit:import-key-1')->count());

        $other = $this->csv(['code', 'title', 'qty', 'status'], [['IMP-I2', '幂等二', '1', 'draft']]);
        $exception = $this->expectRecordError('IDEMPOTENCY_MISMATCH', 422, fn () => $this->imports->commit($this->user, 'demo_item', null, $other, 'import-key-1'));
        $this->assertStringContainsString('different request', $exception->getMessage());
        $this->assertSame(1, $this->demoCount());
    }

    public function test_mid_batch_write_failure_rolls_back_every_row(): void
    {
        $csv = $this->csv(['code', 'title', 'qty', 'status'], [
            ['IMP-R1', '回滚一', '1', 'draft'],
            ['IMP-R2', '回滚二', '1', 'draft'],
        ]);
        $preview = $this->imports->preview($this->user, 'demo_item', $csv);
        $table = 'tenant_'.$this->tenant->id.'.demo_item';
        $fired = false;

        Event::listen(DomainEvent::class, function (DomainEvent $event) use (&$fired, $table): void {
            if (! $fired && $event->entity === 'demo_item' && $event->action === 'created') {
                $fired = true;
                DB::table($table)->insert([
                    'tenant_id' => $this->tenant->id,
                    'code' => 'IMP-R2',
                    'title' => '竞争',
                    'qty' => 1,
                    'status' => 'draft',
                    'record_status' => 'active',
                    'version' => 1,
                ]);
            }
        });

        $error = $this->expectImportError('IMPORT_VALIDATION_FAILED', 422, fn () => $this->imports->commit(
            $this->user,
            null,
            (string) $preview['batch_token'],
            null,
            null,
        ));

        $this->assertTrue($fired);
        $this->assertSame(['total' => 2, 'imported' => 0, 'failed' => 2], $error->errors['counts'] ?? null);
        $rows = $error->errors['rows'] ?? null;
        $this->assertIsArray($rows);
        $this->assertSame(3, $rows[0]['row'] ?? null);
        $this->assertSame('code', $rows[0]['field'] ?? null);
        $this->assertStringContainsString('whole batch was rolled back', $error->getMessage());
        $this->assertSame(0, $this->demoCount());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.create')->where('object_type', 'demo_item')->count());
    }

    private function demoCount(): int
    {
        return (int) DB::table('tenant_'.$this->tenant->id.'.demo_item')->count();
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<string>>  $rows
     */
    private function csv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        $this->assertNotFalse($handle);
        fputcsv($handle, $headers, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '');
        }

        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);

        return is_string($content) ? $content : '';
    }

    private function expectImportError(string $errorCode, int $httpStatus, callable $callback): ImportException
    {
        try {
            $callback();
        } catch (ImportException $exception) {
            $this->assertSame([$errorCode, $httpStatus], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected ImportException [{$errorCode}] was not thrown.");
    }

    /**
     * @param  list<array{row: int, field: string, message: string}>  $errors
     * @return list<array{row: int, field: string, message: string}>
     */
    private function rowErrors(array $errors, int $row): array
    {
        return array_values(array_filter($errors, static fn (array $error): bool => $error['row'] === $row));
    }

    /**
     * @param  array<string, mixed>  $errors
     * @return list<string>
     */
    private function flattenErrors(array $errors): array
    {
        $messages = [];

        foreach ($errors as $value) {
            if (is_array($value)) {
                foreach ($value as $message) {
                    if (is_string($message)) {
                        $messages[] = $message;
                    }
                }
            } elseif (is_string($value)) {
                $messages[] = $value;
            }
        }

        return $messages;
    }
}
