<?php

namespace Tests\Feature;

use App\Domain\Pack\DdlGenerator;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AssertThrows;
use Tests\TestCase;
use Throwable;

class DdlGeneratorValidationTest extends TestCase
{
    use AssertThrows, RefreshDatabase;

    private DdlGenerator $generator;

    private SchemaManager $manager;

    /**
     * @var list<string>
     */
    private array $schemas = [];

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_long_identifiers_and_duplicate_explicit_names_fit_pg_limit_and_execute(): void
    {
        $schema = $this->createTenantSchema(9904);
        $table = str_repeat('t', SqlNaming::MAX_BYTES - strlen(SqlNaming::tablePrefix()));
        $a = str_repeat('a', 40);
        $b = str_repeat('b', 40);
        $c = str_repeat('c', 40);
        $d = str_repeat('d', 40);
        $manifest = $this->singleEntityManifest([
            'key' => $table,
            'table_name' => $table,
            'fields' => [
                ['key' => $a, 'type' => 'string'],
                ['key' => $b, 'type' => 'string'],
                ['key' => $c, 'type' => 'string'],
                ['key' => $d, 'type' => 'string'],
            ],
            'indexes' => [
                ['name' => 'dup_idx_name', 'columns' => [$a]],
                ['name' => 'dup_idx_name', 'columns' => [$b]],
                ['columns' => [$a, $b]],
                ['columns' => [$c, $d]],
            ],
            'unique_keys' => [['columns' => [$a, $c]]],
        ]);

        $plan = $this->generator->plan($manifest, $schema);

        DB::transaction(fn () => $this->generator->execute($plan));

        $names = $this->generatedNames($plan->statements);
        $this->assertSame(count($names), count(array_unique($names)));
        $this->assertContains('dup_idx_name', $names);

        foreach ($names as $name) {
            $this->assertLessThanOrEqual(SqlNaming::MAX_BYTES, strlen($name), $name);
        }

        $this->assertSame(2, count(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'dup_idx_name'))));
        $physicalTable = SqlNaming::physicalTable($table);
        $indexCount = DB::selectOne(
            'select count(*) as count from pg_catalog.pg_indexes where schemaname = ? and tablename = ?',
            [$schema, $physicalTable]
        );
        $this->assertSame(7, (int) $indexCount->count);
        $this->assertSame([[
            'name' => $physicalTable,
            'columns' => 12,
            'indexes' => 5,
            'unique' => 1,
        ]], $plan->summary()['tables']);
    }

    public function test_table_name_overflowing_pg_limit_after_prefix_is_rejected(): void
    {
        $schema = $this->createTenantSchema(9906);
        $table = str_repeat('t', SqlNaming::MAX_BYTES - strlen(SqlNaming::tablePrefix()) + 1);
        $manifest = $this->singleEntityManifest([
            'key' => 'probe',
            'table_name' => $table,
            'fields' => [['key' => 'ok_field', 'type' => 'string']],
        ]);

        $exception = $this->assertThrowsAndReturn(
            InvalidArgumentException::class,
            fn () => $this->generator->plan($manifest, $schema),
        );
        $this->assertStringContainsString('63-byte', $exception->getMessage());
    }

    public function test_preview_schema_name_is_generated_validated_and_executable(): void
    {
        $schema = DdlGenerator::previewSchemaName(9903, 'preview01');
        $this->assertSame('preview_9903_preview01', $schema);

        $random = DdlGenerator::previewSchemaName(9903);
        $this->assertMatchesRegularExpression('/^preview_9903_[a-z0-9]{8}$/', $random);

        foreach (['abc', 'UPPER1', 'bad-token', str_repeat('a', 33), ''] as $token) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => DdlGenerator::previewSchemaName(9903, $token),
            );
        }

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => DdlGenerator::previewSchemaName(0, 'abcd'));

        SqlNaming::assertSchemaName($schema);
        $this->schemas[] = $schema;
        DB::statement('create schema '.SqlNaming::quote($schema));

        $manifest = $this->manifest('tests/Fixtures/packs/mold');
        $plan = $this->generator->plan($manifest, $schema);
        DB::transaction(fn () => $this->generator->execute($plan));

        $physicalTable = SqlNaming::physicalTable('mold_project');
        $exists = DB::selectOne(
            'select 1 from information_schema.tables where table_schema = ? and table_name = ?',
            [$schema, $physicalTable]
        );
        $this->assertNotNull($exists);

        DB::statement('drop schema '.SqlNaming::quote($schema).' cascade');
        $this->schemas = [];
        $exists = DB::selectOne(
            'select 1 from information_schema.tables where table_schema = ? and table_name = ?',
            [$schema, $physicalTable]
        );
        $this->assertNull($exists);
        $this->assertFalse($this->manager->schemaExists($schema));
    }

    public function test_invalid_schemas_and_injected_identifiers_are_rejected(): void
    {
        $manifest = $this->manifest('tests/Fixtures/packs/mold');
        $schema = $this->createTenantSchema(9905);

        foreach ([
            'core',
            'public',
            'tenant_9905; drop schema core',
            'tenant_0',
            'tenant_abc',
            'preview_9905_abc',
            'preview_0_abcd',
            'archive_9905_20261225T000000Z',
            'Tenant_9905',
            '',
        ] as $badSchema) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->generator->generate($manifest, $badSchema),
            );
        }

        $badEntities = [
            'entity key injection' => ['key' => 'bad"key', 'fields' => [['key' => 'ok_field', 'type' => 'string']]],
            'entity key sql' => ['key' => 'x; drop table core.sys_user', 'fields' => [['key' => 'ok_field', 'type' => 'string']]],
            'field key injection' => ['key' => 'probe', 'fields' => [['key' => 'bad"col', 'type' => 'string']]],
            'field type unknown' => ['key' => 'probe', 'fields' => [['key' => 'ok_field', 'type' => 'uuid']]],
            'index unknown column' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'string']],
                'indexes' => [['columns' => ['missing_col']]],
            ],
            'index bad name' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'string']],
                'indexes' => [['name' => 'bad name', 'columns' => ['ok_field']]],
            ],
            'index overlong name' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'string']],
                'indexes' => [['name' => str_repeat('i', 64), 'columns' => ['ok_field']]],
            ],
            'unique key computed column' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'string'], ['key' => 'calc_field', 'type' => 'computed']],
                'unique_keys' => [['columns' => ['calc_field']]],
            ],
            'unique key unknown column' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'string']],
                'unique_keys' => [['columns' => ['missing_col']]],
            ],
            'unknown reference' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'reference', 'ref' => 'missing_entity']],
            ],
            'bad core reference' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'reference', 'ref' => 'core.users']],
            ],
            'custom primary key' => [
                'key' => 'probe',
                'primary_key' => 'ok_field',
                'fields' => [['key' => 'ok_field', 'type' => 'string']],
            ],
            'computed unique' => [
                'key' => 'probe',
                'fields' => [['key' => 'calc_field', 'type' => 'computed', 'unique' => true]],
            ],
            'enum injection value' => [
                'key' => 'probe',
                'fields' => [['key' => 'ok_field', 'type' => 'enum', 'values' => ["x'); drop table core.sys_user; --"]]],
            ],
        ];

        foreach ($badEntities as $label => $entity) {
            $this->assertThrowsAndReturn(
                InvalidArgumentException::class,
                fn () => $this->generator->generate($this->singleEntityManifest($entity), $schema),
            );
        }
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function singleEntityManifest(array $entity): PackManifest
    {
        return new PackManifest(
            'TEST',
            'Test Pack',
            '1.0.0',
            '>=1.0.0 <2.0.0',
            '',
            ['key' => 'ok_field', 'label' => 'Ok', 'entity' => is_string($entity['key'] ?? null) ? $entity['key'] : 'probe'],
            ['tables' => 1, 'roles' => 0, 'forms' => 0, 'automations' => 0, 'agents' => 0, 'dashboards' => 0],
            [],
            [],
            [],
            'postgres16',
            null,
            ['entities' => ['entities' => [$entity]], 'dictionaries' => ['dictionaries' => []]],
            [],
            '',
            '',
        );
    }

    private function manifest(string $relativePath): PackManifest
    {
        return $this->app->make(PackManifestValidator::class)
            ->validate(base_path($relativePath))
            ->requireManifest();
    }

    private function createTenantSchema(int $tenantId): string
    {
        $schema = $this->manager->createTenantSchema($tenantId);
        $this->schemas[] = $schema;

        return $schema;
    }

    /**
     * @param  list<string>  $statements
     * @return list<string>
     */
    private function generatedNames(array $statements): array
    {
        $names = [];

        foreach ($statements as $statement) {
            if (preg_match('/^create (?:unique )?index "([^"]+)"/', $statement, $matches) === 1) {
                $names[] = $matches[1];
            }

            if (preg_match('/^alter table .* add constraint "([^"]+)"/', $statement, $matches) === 1) {
                $names[] = $matches[1];
            }

            if (preg_match_all('/^\s+constraint "([^"]+)"/m', $statement, $matches) > 0) {
                array_push($names, ...$matches[1]);
            }
        }

        return $names;
    }
}
