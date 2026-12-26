<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SwitchFixtures;
use Tests\TestCase;

class ArchiveQueryTest extends TestCase
{
    use RefreshDatabase;
    use SwitchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->cleanupSwitchFixtures();
        parent::tearDown();
    }

    public function test_archive_listing_tables_and_tenant_isolation(): void
    {
        [$tenant, $archive, $table, $ids, $platformAdmin] = $this->archiveFixture();
        $operator = $this->operatorUser($tenant);
        $base = "/api/v1/admin/tenants/{$tenant->id}/archives";

        $this->getJson($base)->assertStatus(401);
        $this->asUser($operator)->getJson($base)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->firstOrFail();
        $this->assertSame($operator->id, $denied->actor_id);

        $list = $this->asUser($platformAdmin)->getJson($base);
        $list->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.archives.0.archive_id', $archive)
            ->assertJsonPath('data.archives.0.schema', $archive)
            ->assertJsonPath('data.archives.0.tenant_id', $tenant->id)
            ->assertJsonPath('data.archives.0.pack_id', 'MOLD')
            ->assertJsonPath('data.archives.0.pack_version', '1.0.0')
            ->assertJsonPath('data.archives.0.retention_days', 180)
            ->assertJsonPath('data.archives.0.due', false)
            ->assertJsonPath('data.archives.0.schema_exists', true)
            ->assertJsonPath('data.archives.0.status', 'retained')
            ->assertJsonPath('data.archives.0.orphan', false);
        $this->assertGreaterThanOrEqual(1, (int) $list->json('data.count'));
        $this->assertGreaterThanOrEqual(1, (int) $list->json('data.archives.0.tables_count'));
        $this->assertGreaterThan(0, (int) $list->json('data.archives.0.size_bytes'));
        $this->assertIsString($list->json('data.archives.0.expires_at'));
        $this->assertNoInternalPaths((string) $list->getContent());

        $readerRole = $this->makeRole($tenant, 'domain_admin', [
            'permissions' => ['admin' => ['archive' => ['read']]],
        ]);
        $reader = $this->makeUser($tenant, ['status' => 'active']);
        $this->assignRole($reader, $readerRole);
        $this->asUser($reader)->getJson($base)->assertOk()->assertJsonPath('data.tenant_id', $tenant->id);

        $tables = $this->asUser($reader)->getJson("/api/v1/admin/archives/{$archive}/tables");
        $tables->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.archive_id', $archive)
            ->assertJsonPath('data.schema', $archive);
        $this->assertGreaterThanOrEqual(1, (int) $tables->json('data.table_count'));
        $entry = collect((array) $tables->json('data.tables'))->firstWhere('name', $table);
        $this->assertIsArray($entry);
        $this->assertSame(3, (int) $entry['row_count']);
        $columnNames = array_column($entry['columns'], 'name');
        foreach (['id', 'mold_no', 'name', 'status'] as $column) {
            $this->assertContains($column, $columnNames);
        }
        $this->assertArrayHasKey('type', $entry['columns'][0]);
        $this->assertArrayHasKey('nullable', $entry['columns'][0]);
        $this->assertArrayHasKey('default', $entry['columns'][0]);
        $this->assertNoInternalPaths((string) $tables->getContent());

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherRole = $this->makeRole($otherTenant, 'domain_admin', [
            'permissions' => ['admin' => ['archive' => ['read', 'export']]],
        ]);
        $otherReader = $this->makeUser($otherTenant, ['status' => 'active']);
        $this->assignRole($otherReader, $otherRole);
        $this->asUser($otherReader)->getJson($base)->assertStatus(404);
        $this->asUser($otherReader)->getJson("/api/v1/admin/archives/{$archive}/tables")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');

        $this->asUser($platformAdmin)->getJson('/api/v1/admin/archives/not_an_archive/tables')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->asUser($platformAdmin)->getJson('/api/v1/admin/archives/archive_999999_20260101T000000Z/tables')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->assertCount(3, $ids);
    }

    public function test_read_only_query_filters_pagination_injection_and_validation(): void
    {
        [$tenant, $archive, $table, $ids, $platformAdmin] = $this->archiveFixture();
        $endpoint = "/api/v1/admin/archives/{$archive}/query";

        $filtered = $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'columns' => ['id', 'mold_no', 'name'],
            'filters' => ['mold_no' => 'MOLD-Q-2'],
            'order_by' => 'id',
            'order' => 'desc',
            'page' => 1,
            'per_page' => 10,
        ]);
        $filtered->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.archive_id', $archive)
            ->assertJsonPath('data.table', $table)
            ->assertJsonPath('data.columns', ['id', 'mold_no', 'name'])
            ->assertJsonPath('data.filter_columns', ['mold_no'])
            ->assertJsonPath('data.row_count', 1)
            ->assertJsonPath('data.rows.0.mold_no', 'MOLD-Q-2')
            ->assertJsonPath('data.rows.0.name', 'Beta')
            ->assertJsonPath('data.pagination.page', 1)
            ->assertJsonPath('data.pagination.per_page', 10)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.pagination.pages', 1);
        $this->assertNoInternalPaths((string) $filtered->getContent());
        $this->assertArrayNotHasKey('status', $filtered->json('data.rows.0'));
        $audit = $this->lastLog('archive.query');
        $this->assertSame('success', $audit->result);
        $this->assertSame($archive, $audit->object_id);
        $this->assertSame($tenant->id, $audit->after_json['tenant_id'] ?? null);
        $this->assertSame($table, $audit->after_json['table'] ?? null);
        $this->assertSame(1, $audit->after_json['row_count'] ?? null);
        $this->assertSame(1, $audit->after_json['total'] ?? null);
        $this->assertSame(['mold_no'], $audit->after_json['filter_columns'] ?? null);
        $this->assertSame('MOLD', $audit->pack_id);

        $inList = $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'columns' => ['id', 'mold_no'],
            'filters' => ['mold_no' => ['MOLD-Q-1', 'MOLD-Q-3']],
            'order_by' => 'mold_no',
            'order' => 'asc',
        ]);
        $inList->assertOk()
            ->assertJsonPath('data.row_count', 2)
            ->assertJsonPath('data.rows.0.mold_no', 'MOLD-Q-1')
            ->assertJsonPath('data.rows.1.mold_no', 'MOLD-Q-3')
            ->assertJsonPath('data.pagination.total', 2);

        $pageTwo = $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'order_by' => 'id',
            'order' => 'asc',
            'page' => 2,
            'per_page' => 2,
        ]);
        $pageTwo->assertOk()
            ->assertJsonPath('data.row_count', 1)
            ->assertJsonPath('data.rows.0.id', $ids[2])
            ->assertJsonPath('data.pagination.page', 2)
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.pagination.pages', 2);

        $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'filters' => ['remark' => null],
        ])->assertOk()->assertJsonPath('data.row_count', 3);

        // Obvious SQLi payloads are blocked at the security middleware boundary.
        $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'filters' => ['mold_no' => "' OR 1=1 --"],
        ])->assertStatus(403);
        // A benign quote is bound as a value (no SQL error, no row match).
        $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'filters' => ['mold_no' => "O'Brien"],
        ])->assertOk()->assertJsonPath('data.row_count', 0)->assertJsonPath('data.rows', []);

        $invalidPayloads = [
            ['table' => 'nope'],
            ['table' => $table, 'columns' => ['id', 'evil_column']],
            ['table' => $table, 'columns' => ['id"; drop table x']],
            ['table' => $table, 'filters' => ['id; --' => 1]],
            ['table' => $table, 'sql' => 'select 1'],
            ['table' => $table, 'order' => 'sideways'],
            ['table' => $table, 'per_page' => 101],
            ['table' => $table, 'filters' => [1, 2]],
        ];
        foreach ($invalidPayloads as $payload) {
            $this->asUser($platformAdmin)->postJson($endpoint, $payload)
                ->assertStatus(422)->assertJsonPath('code', 'PACK_ARCHIVE_QUERY_INVALID');
        }

        $this->assertArchiveReadOnly($archive, (int) $tenant->id, $table, 3);
        $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'filters' => ['mold_no' => 'MOLD-Q-2'],
        ])->assertOk()->assertJsonPath('data.row_count', 1);
    }

    public function test_export_is_checksum_verified_audited_and_permission_checked(): void
    {
        [$tenant, $archive, $table, $ids, $platformAdmin] = $this->archiveFixture();
        $operator = $this->operatorUser($tenant);
        $endpoint = "/api/v1/admin/archives/{$archive}/export";

        $readerRole = $this->makeRole($tenant, 'domain_admin', [
            'permissions' => ['admin' => ['archive' => ['read']]],
        ]);
        $reader = $this->makeUser($tenant, ['status' => 'active']);
        $this->assignRole($reader, $readerRole);
        $this->asUser($operator)->postJson($endpoint, ['table' => $table])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($reader)->postJson($endpoint, ['table' => $table])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertCount(0, Storage::disk('local')->allFiles('archives'));

        $export = $this->asUser($platformAdmin)->postJson($endpoint, [
            'table' => $table,
            'columns' => ['id', 'mold_no', 'name'],
            'filters' => ['mold_no' => 'MOLD-Q-1'],
            'limit' => 10,
        ]);
        $export->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.format', 'json')
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.archive_id', $archive)
            ->assertJsonPath('data.table', $table)
            ->assertJsonPath('data.columns', ['id', 'mold_no', 'name'])
            ->assertJsonPath('data.filter_columns', ['mold_no'])
            ->assertJsonPath('data.row_count', 1);
        $this->assertNoInternalPaths((string) $export->getContent());

        $path = (string) $export->json('data.storage_path');
        $checksum = (string) $export->json('data.checksum');
        $size = (int) $export->json('data.size_bytes');
        $exportId = (string) $export->json('data.export_id');
        $this->assertStringStartsWith('archives/tenant_'.$tenant->id.'/', $path);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $checksum);
        $this->assertSame(basename($path), $export->json('data.filename'));
        $this->assertTrue(Storage::disk('local')->exists($path));
        $content = (string) Storage::disk('local')->get($path);
        $this->assertSame($checksum, hash('sha256', $content));
        $this->assertSame($size, strlen($content));
        $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('ai-industry.archive_export.v1', $payload['format']);
        $this->assertSame($exportId, $payload['export_id']);
        $this->assertSame($tenant->id, $payload['tenant_id']);
        $this->assertSame($archive, $payload['archive_id']);
        $this->assertSame($table, $payload['table']);
        $this->assertSame(1, $payload['row_count']);
        $this->assertSame('MOLD-Q-1', $payload['rows'][0]['mold_no']);
        $this->assertSame(1, $payload['rows'][0]['id']);

        $audit = $this->lastLog('archive.export');
        $this->assertSame('success', $audit->result);
        $this->assertSame($archive, $audit->object_id);
        $this->assertSame($tenant->id, $audit->after_json['tenant_id'] ?? null);
        $this->assertSame($exportId, $audit->after_json['export_id'] ?? null);
        $this->assertSame($checksum, $audit->after_json['checksum'] ?? null);
        $this->assertSame(1, $audit->after_json['row_count'] ?? null);
        $this->assertSame($table, $audit->after_json['table'] ?? null);

        $limited = $this->asUser($platformAdmin)->postJson($endpoint, ['table' => $table, 'limit' => 1]);
        $limited->assertOk()->assertJsonPath('data.row_count', 1);

        foreach ([
            ['table' => $table, 'limit' => 0],
            ['table' => $table, 'columns' => ['nope']],
            ['table' => $table, 'unexpected' => true],
        ] as $payload) {
            $this->asUser($platformAdmin)->postJson($endpoint, $payload)
                ->assertStatus(422)->assertJsonPath('code', 'PACK_ARCHIVE_QUERY_INVALID');
        }

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $exporterRole = $this->makeRole($otherTenant, 'domain_admin', [
            'permissions' => ['admin' => ['archive' => ['read', 'export']]],
        ]);
        $exporter = $this->makeUser($otherTenant, ['status' => 'active']);
        $this->assignRole($exporter, $exporterRole);
        $this->asUser($exporter)->postJson($endpoint, ['table' => $table])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->asUser($platformAdmin)->postJson('/api/v1/admin/archives/archive_999999_20260101T000000Z/export', ['table' => $table])
            ->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');
        $this->assertCount(2, Storage::disk('local')->allFiles('archives'));
        $this->assertCount(3, $ids);
    }

    /**
     * @return array{0: SysTenant, 1: string, 2: string, 3: list<int>, 4: SysUser}
     */
    private function archiveFixture(): array
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $ids = [
            $this->insertMoldRow((int) $tenant->id, 'MOLD-Q-1', 'Alpha'),
            $this->insertMoldRow((int) $tenant->id, 'MOLD-Q-2', 'Beta'),
            $this->insertMoldRow((int) $tenant->id, 'MOLD-Q-3', 'Gamma'),
        ];
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $this->fullSwitchToText($tenant, $requester, $owner, $approver, 'archive-query-'.bin2hex(random_bytes(4)));
        $archive = (string) $this->archivedBinding($tenant)->schema_name;

        return [$tenant->refresh(), $archive, SqlNaming::physicalTable('mold_project'), $ids, $requester];
    }

    private function assertArchiveReadOnly(string $archiveSchema, int $tenantId, string $table, int $expectedRows): void
    {
        $qualified = '"'.$archiveSchema.'"."'.$table.'"';
        $select = DB::selectOne("select has_table_privilege('archive_reader', ?, 'SELECT') as allowed", [$qualified]);
        $this->assertTrue((bool) ($select->allowed ?? false));
        foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            $row = DB::selectOne("select has_table_privilege('archive_reader', ?, ?) as allowed", [$qualified, $privilege]);
            $this->assertFalse((bool) ($row->allowed ?? false), "archive_reader must not have {$privilege}");
        }

        DB::statement('set role archive_reader');
        try {
            $rows = DB::select('select count(*) as c from "'.$archiveSchema.'"."'.$table.'"');
            $this->assertSame($expectedRows, (int) ($rows[0]->c ?? 0));
            $denied = false;
            try {
                DB::transaction(function () use ($archiveSchema, $table, $tenantId): void {
                    DB::statement(
                        'insert into "'.$archiveSchema.'"."'.$table.'" (tenant_id, mold_no, name, status) values (?, ?, ?, ?)',
                        [$tenantId, 'RO-Q-1', 'read only probe', 'designing'],
                    );
                });
            } catch (QueryException $exception) {
                $denied = str_contains($exception->getMessage(), '42501') || str_contains($exception->getMessage(), 'permission denied');
            }
            $this->assertTrue($denied, 'archive_reader write into archive schema must be denied');
        } finally {
            DB::statement('reset role');
        }
    }
}
