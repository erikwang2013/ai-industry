<?php

namespace Tests\Feature;

use App\Domain\Pack\DdlGenerator;
use App\Domain\Pack\MigrationException;
use App\Domain\Pack\MigrationRunner;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\SqlNaming;
use App\Domain\Pack\UnsupportedMigrationStepException;
use App\Domain\Tenancy\SchemaManager;
use Composer\Semver\Comparator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\TestCase;
use Throwable;

class MigrationRunnerTest extends TestCase
{
    use AssertThrows, RefreshDatabase;

    private MigrationRunner $runner;

    private DdlGenerator $generator;

    private SchemaManager $manager;

    /**
     * @var list<string>
     */
    private array $schemas = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->runner = new MigrationRunner;
        $this->generator = new DdlGenerator;
        $this->manager = $this->app->make(SchemaManager::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->schemas as $schema) {
            try {
                DB::statement('drop schema if exists '.SqlNaming::quote($schema).' cascade');
            } catch (Throwable) {
                // Transaction rollback may have removed it already.
            }
        }

        $this->schemas = [];

        parent::tearDown();
    }

    public function test_executes_all_supported_declarative_steps_in_semver_order(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9911);
        $manifest = $this->manifestWithMigrations($this->fixtureManifest(), [
            '1.1.0.yaml' => [
                [
                    'version' => '1.2.0',
                    'steps' => [
                        [
                            'type' => 'add_column',
                            'entity' => 'mold_project',
                            'field' => ['key' => 'deferred_date', 'type' => 'date'],
                        ],
                        [
                            'type' => 'alter_column_nullable',
                            'entity' => 'mold_project',
                            'field' => 'deferred_date',
                            'nullable' => false,
                        ],
                    ],
                ],
                [
                    'version' => '1.1.0',
                    'steps' => [
                        [
                            'type' => 'add_column',
                            'entity' => 'mold_project',
                            'field' => ['key' => 'planned_finish', 'type' => 'date'],
                        ],
                        [
                            'type' => 'add_column',
                            'entity' => 'mold_project',
                            'field' => ['key' => 'tier', 'type' => 'enum', 'values' => ['low', 'high']],
                        ],
                        [
                            'type' => 'add_column',
                            'entity' => 'mold_project',
                            'field' => ['key' => 'urgent', 'type' => 'boolean', 'required' => true],
                        ],
                        [
                            'type' => 'add_index',
                            'entity' => 'mold_project',
                            'columns' => ['planned_finish'],
                        ],
                        [
                            'type' => 'alter_column_nullable',
                            'entity' => 'mold_project',
                            'field' => 'planned_finish',
                            'nullable' => true,
                        ],
                        [
                            'type' => 'add_dictionary_item',
                            'dict_code' => 'MOLD.project_status',
                            'item_code' => 'on_hold',
                            'item_label' => '暂缓',
                        ],
                        [
                            'type' => 'create_index',
                            'entity' => 'mold_project',
                            'columns' => ['planned_finish', 'status'],
                            'name' => 'idx_mold_planned_status',
                        ],
                    ],
                ],
            ],
        ]);

        $log = $this->runner->run($manifest, $schema, 9911);

        $this->assertSame(
            ['1.1.0', '1.1.0', '1.1.0', '1.1.0', '1.1.0', '1.1.0', '1.1.0', '1.2.0', '1.2.0'],
            array_column($log, 'version'),
        );
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 0, 1], array_column($log, 'index'));
        $this->assertSame(
            ['add_column', 'add_column', 'add_column', 'add_index', 'alter_column_nullable', 'add_dictionary_item', 'create_index', 'add_column', 'alter_column_nullable'],
            array_column($log, 'type'),
        );
        $this->assertSame(array_fill(0, 9, 'ok'), array_column($log, 'status'));

        foreach ($log as $entry) {
            $this->assertNotSame('', $entry['message']);
            $this->assertGreaterThanOrEqual(0, $entry['duration_ms']);
        }

        $columnRows = DB::select(
            'select * from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $columns = [];

        foreach ($columnRows as $row) {
            $columns[$row->column_name] = $row;
        }

        $this->assertSame('date', $columns['planned_finish']->data_type);
        $this->assertSame('YES', $columns['planned_finish']->is_nullable);
        $this->assertSame('date', $columns['deferred_date']->data_type);
        $this->assertSame('NO', $columns['deferred_date']->is_nullable);
        $this->assertSame('character varying', $columns['tier']->data_type);
        $this->assertSame(32, (int) $columns['tier']->character_maximum_length);
        $this->assertSame('YES', $columns['tier']->is_nullable);
        $this->assertSame('boolean', $columns['urgent']->data_type);
        $this->assertSame('NO', $columns['urgent']->is_nullable);
        $this->assertStringContainsString('false', (string) $columns['urgent']->column_default);

        $checks = DB::select(<<<'SQL'
            select pg_get_constraintdef(c.oid) as definition
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            where n.nspname = ? and t.relname = ? and c.contype = 'c'
        SQL, [$schema, SqlNaming::physicalTable('mold_project')]);
        $tierCheck = implode(' ', array_map(static fn (object $row): string => (string) $row->definition, $checks));
        $this->assertStringContainsString('tier', $tierCheck);
        $this->assertStringContainsString('low', $tierCheck);
        $this->assertStringContainsString('high', $tierCheck);

        $indexRows = DB::select(
            'select indexname, indexdef from pg_catalog.pg_indexes where schemaname = ? and tablename = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $indexes = [];

        foreach ($indexRows as $row) {
            $indexes[(string) $row->indexname] = (string) $row->indexdef;
        }
        $this->assertArrayHasKey('idx_mold_project_planned_finish', $indexes);
        $this->assertStringContainsString('(planned_finish)', $indexes['idx_mold_project_planned_finish']);
        $this->assertArrayHasKey('idx_mold_planned_status', $indexes);
        $this->assertStringContainsString('(planned_finish, status)', $indexes['idx_mold_planned_status']);

        $item = DB::table('core.dictionary_item')
            ->where('tenant_id', 9911)
            ->where('dict_code', 'MOLD.project_status')
            ->where('item_code', 'on_hold')
            ->first();
        $this->assertNotNull($item);
        $this->assertSame('暂缓', $item->item_label);
        $this->assertSame('enabled', $item->status);
        $this->assertSame('pack', $item->source);
        $this->assertSame('MOLD', $item->pack_id);
        $this->assertSame(0, (int) $item->referenced_count);
    }

    public function test_from_version_skips_earlier_blocks_and_their_columns_are_known(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9912);
        $manifest = $this->manifestWithMigrations($this->fixtureManifest(), [
            '1.1.0.yaml' => [
                [
                    'version' => '1.0.0',
                    'steps' => [[
                        'type' => 'add_column',
                        'entity' => 'mold_project',
                        'field' => ['key' => 'legacy_note', 'type' => 'text'],
                    ]],
                ],
                [
                    'version' => '1.1.0',
                    'steps' => [[
                        'type' => 'add_column',
                        'entity' => 'mold_project',
                        'field' => ['key' => 'planned_finish', 'type' => 'date'],
                    ]],
                ],
            ],
        ]);

        $log = $this->runner->run($manifest, $schema, 9912, null, '1.0.0');

        $this->assertSame(['1.1.0'], array_column($log, 'version'));
        $columnRows = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $columns = array_map(static fn (object $row): string => (string) $row->column_name, $columnRows);
        $this->assertNotContains('legacy_note', $columns);
        $this->assertContains('planned_finish', $columns);

        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->runner->run($manifest, $schema, 9912, null, 'v1.1'),
        );
    }

    public function test_data_map_step_is_rejected_and_rolls_back_the_whole_migration(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9913);
        $fixture = $this->fixtureManifest();
        $manifest = $this->manifestWithMigrations($fixture, $fixture->migrations);
        $this->assertArrayHasKey('1.1.0.yaml', $manifest->migrations);

        $exception = $this->assertThrowsAndReturn(
            UnsupportedMigrationStepException::class,
            fn () => $this->runner->run($manifest, $schema, 9913),
        );

        $this->assertInstanceOf(UnsupportedMigrationStepException::class, $exception);
        $this->assertSame('data_map', $exception->unsupportedType);
        $this->assertSame('1.1.0', $exception->version);
        $this->assertSame(4, $exception->stepIndex);
        $this->assertSame('data_map', $exception->stepType);
        $this->assertStringContainsString('data_map', $exception->getMessage());
        $this->assertStringContainsString('manual', $exception->getMessage());
        $this->assertSame(
            ['add_column', 'add_index', 'alter_column_nullable', 'add_dictionary_item', 'data_map'],
            array_column($exception->migrationLog, 'type'),
        );
        $this->assertSame(['ok', 'ok', 'ok', 'ok', 'failed'], array_column($exception->migrationLog, 'status'));

        $columnRows = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $columns = array_map(static fn (object $row): string => (string) $row->column_name, $columnRows);
        $this->assertNotContains('planned_finish', $columns);
        $this->assertCount(22, $columns);

        $indexExists = DB::selectOne(
            'select 1 from pg_catalog.pg_indexes where schemaname = ? and tablename = ? and indexname = ?',
            [$schema, SqlNaming::physicalTable('mold_project'), 'idx_mold_project_planned_finish']
        );
        $this->assertNull($indexExists);

        $itemExists = DB::table('core.dictionary_item')
            ->where('tenant_id', 9913)
            ->where('dict_code', 'MOLD.project_status')
            ->where('item_code', 'on_hold')
            ->exists();
        $this->assertFalse($itemExists);
    }

    public function test_failing_step_rolls_back_prior_steps_and_reports_migration_log(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9914);
        $manifest = $this->manifestWithMigrations($this->fixtureManifest(), [
            '1.1.0.yaml' => [[
                'version' => '1.1.0',
                'steps' => [
                    [
                        'type' => 'add_column',
                        'entity' => 'mold_project',
                        'field' => ['key' => 'temp_flag', 'type' => 'bigint'],
                    ],
                    [
                        'type' => 'add_dictionary_item',
                        'dict_code' => 'MOLD.project_status',
                        'item_code' => 'temp_item',
                        'item_label' => '临时',
                    ],
                    [
                        'type' => 'add_column',
                        'entity' => 'mold_project',
                        'field' => ['key' => 'temp_two', 'type' => 'text'],
                    ],
                    [
                        'type' => 'create_index',
                        'entity' => 'mold_project',
                        'columns' => ['temp_flag'],
                        'name' => 'idx_mold_project_status_due',
                    ],
                ],
            ]],
        ]);

        $exception = $this->assertThrowsAndReturn(
            MigrationException::class,
            fn () => $this->runner->run($manifest, $schema, 9914),
        );

        $this->assertNotInstanceOf(UnsupportedMigrationStepException::class, $exception);
        $this->assertInstanceOf(MigrationException::class, $exception);
        $this->assertSame('1.1.0', $exception->version);
        $this->assertSame(3, $exception->stepIndex);
        $this->assertSame('create_index', $exception->stepType);
        $this->assertStringContainsString('idx_mold_project_status_due', $exception->getMessage());
        $this->assertStringContainsString('already exists', $exception->getMessage());
        $this->assertSame(
            ['add_column', 'add_dictionary_item', 'add_column', 'create_index'],
            array_column($exception->migrationLog, 'type'),
        );
        $this->assertSame(['ok', 'ok', 'ok', 'failed'], array_column($exception->migrationLog, 'status'));

        $columnRows = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $columns = array_map(static fn (object $row): string => (string) $row->column_name, $columnRows);
        $this->assertNotContains('temp_flag', $columns);
        $this->assertNotContains('temp_two', $columns);
        $this->assertCount(22, $columns);

        $itemExists = DB::table('core.dictionary_item')
            ->where('tenant_id', 9914)
            ->where('item_code', 'temp_item')
            ->exists();
        $this->assertFalse($itemExists);
    }

    private function createSchemaWithFixtureTables(int $tenantId): string
    {
        $schema = $this->manager->createTenantSchema($tenantId);
        $this->schemas[] = $schema;

        $manifest = $this->fixtureManifest();
        $plan = $this->generator->plan($manifest, $schema);
        DB::transaction(fn () => $this->generator->execute($plan));

        return $schema;
    }

    private function fixtureManifest(): PackManifest
    {
        return $this->app->make(PackManifestValidator::class)
            ->validate(base_path('tests/Fixtures/packs/mold'))
            ->requireManifest();
    }

    /**
     * @param  array<string, mixed>  $migrations
     */
    private function manifestWithMigrations(PackManifest $base, array $migrations): PackManifest
    {
        // The manifest version represents the target pack version, so blocks up
        // to the highest supplied migration version belong to the target.
        $version = $base->version;

        foreach ($migrations as $blocks) {
            if (! is_array($blocks)) {
                continue;
            }

            foreach ($blocks as $block) {
                $candidate = is_array($block) ? ($block['version'] ?? null) : null;

                if (is_string($candidate) && preg_match('/^\d+\.\d+\.\d+$/', $candidate) === 1 && Comparator::greaterThan($candidate, $version)) {
                    $version = $candidate;
                }
            }
        }

        return new PackManifest(
            $base->packId,
            $base->name,
            $version,
            $base->coreVersionRange,
            $base->description,
            $base->mainObject,
            $base->counts,
            $base->declaredCounts,
            $base->entrypoints,
            $base->capabilitiesRequired,
            $base->schemaCompat,
            $base->signature,
            $base->files,
            $migrations,
            $base->manifestChecksum,
            $base->directory,
        );
    }

    public function test_blocks_newer_than_the_manifest_version_are_skipped(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9916);
        $base = $this->fixtureManifest();

        $manifest = new PackManifest(
            $base->packId,
            $base->name,
            '1.0.0',
            $base->coreVersionRange,
            $base->description,
            $base->mainObject,
            $base->counts,
            $base->declaredCounts,
            $base->entrypoints,
            $base->capabilitiesRequired,
            $base->schemaCompat,
            $base->signature,
            $base->files,
            ['1.1.0.yaml' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'future_col', 'type' => 'text'],
                ]],
            ]]],
            $base->manifestChecksum,
            $base->directory,
        );

        $log = $this->runner->run($manifest, $schema, 9916);

        $this->assertSame([], $log);
        $columns = array_map(
            static fn (object $row): string => (string) $row->column_name,
            DB::select(
                'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
                [$schema, SqlNaming::physicalTable('mold_project')]
            )
        );
        $this->assertNotContains('future_col', $columns);
    }
}
