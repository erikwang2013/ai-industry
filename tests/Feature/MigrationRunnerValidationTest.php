<?php

namespace Tests\Feature;

use App\Domain\Pack\DdlGenerator;
use App\Domain\Pack\MigrationRunner;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use Composer\Semver\Comparator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\TestCase;
use Throwable;

class MigrationRunnerValidationTest extends TestCase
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

    public function test_illegal_steps_identifiers_and_arguments_are_rejected_before_changes(): void
    {
        $schema = $this->createSchemaWithFixtureTables(9915);
        $base = $this->fixtureManifest();

        $badMigrations = [
            'unknown step type' => [[
                'version' => '1.1.0',
                'steps' => [['type' => 'drop_table', 'entity' => 'mold_project']],
            ]],
            'raw sql key' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_index',
                    'entity' => 'mold_project',
                    'columns' => ['name'],
                    'sql' => 'drop table core.sys_user',
                ]],
            ]],
            'add_column injection identifier' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'bad"col', 'type' => 'string'],
                ]],
            ]],
            'add_column unknown type' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'probe_col', 'type' => 'uuid'],
                ]],
            ]],
            'add_column system column' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'tenant_id', 'type' => 'bigint'],
                ]],
            ]],
            'add_column computed' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'probe_col', 'type' => 'computed'],
                ]],
            ]],
            'add_column unknown reference' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'probe_col', 'type' => 'reference', 'ref' => 'missing_entity'],
                ]],
            ]],
            'add_column decimal missing precision' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_column',
                    'entity' => 'mold_project',
                    'field' => ['key' => 'probe_col', 'type' => 'decimal'],
                ]],
            ]],
            'add_index unknown column' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_index',
                    'entity' => 'mold_project',
                    'columns' => ['missing_col'],
                ]],
            ]],
            'add_index column injection' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_index',
                    'entity' => 'mold_project',
                    'columns' => ['name" desc'],
                ]],
            ]],
            'add_index bad name' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_index',
                    'entity' => 'mold_project',
                    'columns' => ['name'],
                    'name' => 'bad index name',
                ]],
            ]],
            'unknown entity' => [[
                'version' => '1.1.0',
                'steps' => [['type' => 'add_index', 'entity' => 'missing_entity', 'columns' => ['name']]],
            ]],
            'alter unknown field' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'alter_column_nullable',
                    'entity' => 'mold_project',
                    'field' => 'missing_col',
                    'nullable' => true,
                ]],
            ]],
            'alter non boolean nullable' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'alter_column_nullable',
                    'entity' => 'mold_project',
                    'field' => 'name',
                    'nullable' => 'yes',
                ]],
            ]],
            'dictionary wrong namespace' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_dictionary_item',
                    'dict_code' => 'OTHER.project_status',
                    'item_code' => 'x_item',
                    'item_label' => 'X',
                ]],
            ]],
            'dictionary bad item code' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_dictionary_item',
                    'dict_code' => 'MOLD.project_status',
                    'item_code' => 'bad code!',
                    'item_label' => 'X',
                ]],
            ]],
            'dictionary empty label' => [[
                'version' => '1.1.0',
                'steps' => [[
                    'type' => 'add_dictionary_item',
                    'dict_code' => 'MOLD.project_status',
                    'item_code' => 'x_item',
                    'item_label' => '   ',
                ]],
            ]],
            'duplicate versions' => [
                [
                    'version' => '1.1.0',
                    'steps' => [['type' => 'add_index', 'entity' => 'mold_project', 'columns' => ['name']]],
                ],
                [
                    'version' => '1.1.0',
                    'steps' => [['type' => 'add_index', 'entity' => 'mold_project', 'columns' => ['status']]],
                ],
            ],
            'bad version' => [[
                'version' => 'v1',
                'steps' => [['type' => 'add_index', 'entity' => 'mold_project', 'columns' => ['name']]],
            ]],
            'empty steps' => [['version' => '1.1.0', 'steps' => []]],
            'non mapping step' => [['version' => '1.1.0', 'steps' => ['add_index']]],
        ];

        foreach ($badMigrations as $label => $migrations) {
            $manifest = $this->manifestWithMigrations($base, ['1.1.0.yaml' => $migrations]);
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->runner->run($manifest, $schema, 9915),
            );
        }

        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->runner->run($base, 'core', 9915),
        );
        $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->runner->run($base, $schema, 0),
        );

        $columnRows = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $columns = array_map(static fn (object $row): string => (string) $row->column_name, $columnRows);
        $this->assertCount(22, $columns);

        $indexCount = DB::selectOne(
            'select count(*) as count from pg_catalog.pg_indexes where schemaname = ? and tablename = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $this->assertSame(6, (int) $indexCount->count);

        $this->assertFalse(DB::table('core.dictionary_item')->where('tenant_id', 9915)->exists());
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
}
