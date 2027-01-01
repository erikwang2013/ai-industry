<?php

namespace Tests\Feature;

use App\Domain\Pack\DdlGenerator;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AssertThrows;
use Tests\TestCase;
use Throwable;

class DdlGeneratorTest extends TestCase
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

    public function test_fixture_pack_ddl_executes_with_design_column_types_constraints_and_indexes(): void
    {
        $schema = $this->createTenantSchema(9901);
        $manifest = $this->manifest('tests/Fixtures/packs/mold');
        $plan = $this->generator->plan($manifest, $schema);

        DB::transaction(fn () => $this->generator->execute($plan));

        $this->assertSame($this->generator->generate($manifest, $schema), $this->generator->generate($manifest, $schema));
        $this->assertSame([
            'schema' => $schema,
            'tables' => [['name' => SqlNaming::physicalTable('mold_project'), 'columns' => 22, 'indexes' => 4, 'unique' => 1]],
        ], $plan->summary());

        $columns = $this->columns($schema, 'mold_project');
        $this->assertSame([
            'mold_no', 'name', 'status', 'priority', 'customer_ref', 'parent_id', 'amount', 'due_date',
            'closed_at', 'is_archived', 'remark', 'attachments', 'extra', 'ai_summary',
            'id', 'tenant_id', 'record_status', 'version', 'created_at', 'created_by', 'updated_at', 'updated_by',
        ], array_keys($columns));
        $this->assertArrayNotHasKey('summary', $columns);

        $types = [];

        foreach ($columns as $name => $column) {
            $type = $column->data_type === 'character varying'
                ? "varchar({$column->character_maximum_length})"
                : $column->data_type;

            if ($column->data_type === 'numeric') {
                $type = "numeric({$column->numeric_precision},{$column->numeric_scale})";
            }

            $types[$name] = $type.($column->is_nullable === 'YES' ? '?' : '');
        }

        $this->assertSame([
            'mold_no' => 'varchar(32)',
            'name' => 'varchar(64)',
            'status' => 'varchar(32)',
            'priority' => 'varchar(32)?',
            'customer_ref' => 'bigint?',
            'parent_id' => 'bigint?',
            'amount' => 'numeric(12,2)?',
            'due_date' => 'date?',
            'closed_at' => 'timestamp with time zone?',
            'is_archived' => 'boolean?',
            'remark' => 'text?',
            'attachments' => 'bigint?',
            'extra' => 'jsonb?',
            'ai_summary' => 'text?',
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'record_status' => 'varchar(16)',
            'version' => 'integer',
            'created_at' => 'timestamp with time zone',
            'created_by' => 'bigint?',
            'updated_at' => 'timestamp with time zone',
            'updated_by' => 'bigint?',
        ], $types);

        $this->assertSame('YES', $columns['id']->is_identity);
        $this->assertSame('ALWAYS', $columns['id']->identity_generation);
        $this->assertStringContainsString('false', (string) $columns['is_archived']->column_default);
        $this->assertStringContainsString('active', (string) $columns['record_status']->column_default);
        $this->assertStringContainsString('1', (string) $columns['version']->column_default);
        $this->assertStringContainsString('now()', (string) $columns['created_at']->column_default);
        $this->assertStringContainsString('now()', (string) $columns['updated_at']->column_default);
        $this->assertNull($columns['created_by']->column_default);
        $this->assertNull($columns['updated_by']->column_default);

        $checks = $this->checkDefinitions($schema, 'mold_project');
        $priorityCheck = implode(' ', array_filter($checks, static fn (string $def): bool => str_contains($def, 'priority')));
        $this->assertStringContainsString('low', $priorityCheck);
        $this->assertStringContainsString('normal', $priorityCheck);
        $this->assertStringContainsString('high', $priorityCheck);
        $this->assertSame([], array_filter($checks, static fn (string $def): bool => str_contains($def, 'record_status')));

        $uniques = DB::select(<<<'SQL'
            select c.conname, pg_get_constraintdef(c.oid) as definition
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            where n.nspname = ? and t.relname = ? and c.contype = 'u'
        SQL, [$schema, SqlNaming::physicalTable('mold_project')]);

        $this->assertCount(1, $uniques);
        $this->assertSame('uq_mold_project_mold_no', $uniques[0]->conname);
        $this->assertStringContainsString('UNIQUE (mold_no)', $uniques[0]->definition);

        $indexRows = DB::select(
            'select indexname, indexdef from pg_catalog.pg_indexes where schemaname = ? and tablename = ?',
            [$schema, SqlNaming::physicalTable('mold_project')]
        );
        $indexes = [];

        foreach ($indexRows as $row) {
            $indexes[(string) $row->indexname] = (string) $row->indexdef;
        }

        $plainIndexes = [];

        foreach ($indexes as $name => $definition) {
            if (str_starts_with($definition, 'CREATE INDEX')) {
                $plainIndexes[$name] = $definition;
            }
        }

        ksort($plainIndexes);
        $this->assertSame([
            'idx_mold_project_customer_ref',
            'idx_mold_project_parent_id',
            'idx_mold_project_record_status',
            'idx_mold_project_status_due',
        ], array_keys($plainIndexes));
        $this->assertStringContainsString('(status, due_date)', $plainIndexes['idx_mold_project_status_due']);
        $this->assertStringContainsString('(customer_ref)', $plainIndexes['idx_mold_project_customer_ref']);
        $this->assertStringContainsString('(parent_id)', $plainIndexes['idx_mold_project_parent_id']);
        $this->assertStringContainsString('(record_status)', $plainIndexes['idx_mold_project_record_status']);

        $foreignKeys = $this->foreignKeys($schema);
        $this->assertCount(1, $foreignKeys);
        $this->assertSame('fk_mold_project_parent_id', $foreignKeys[0]->conname);
        $this->assertSame('parent_id', $foreignKeys[0]->column_name);
        $this->assertSame($schema, $foreignKeys[0]->foreign_schema);
        $this->assertSame(SqlNaming::physicalTable('mold_project'), $foreignKeys[0]->foreign_table);
        $this->assertSame('id', $foreignKeys[0]->foreign_column);
        $this->assertSame('a', $foreignKeys[0]->confdeltype);

        foreach ($plan->statements as $statement) {
            $this->assertStringNotContainsStringIgnoringCase('on delete cascade', $statement);
            $this->assertStringNotContainsStringIgnoringCase('sys_user', $statement);
        }

        DB::transaction(function () use ($schema): void {
            DB::table($schema.'.mold_project')->insert([
                'tenant_id' => 9901,
                'mold_no' => 'M-0001',
                'name' => 'Probe',
                'status' => 'designing',
                'priority' => 'low',
            ]);
        });

        $row = DB::table($schema.'.mold_project')->first();
        $this->assertSame('active', $row->record_status);
        $this->assertSame(1, (int) $row->version);
        $this->assertFalse((bool) $row->is_archived);

        $failed = $this->assertThrowsAndReturn(QueryException::class, function () use ($schema): void {
            DB::transaction(function () use ($schema): void {
                DB::table($schema.'.mold_project')->insert([
                    'tenant_id' => 9901,
                    'mold_no' => 'M-0002',
                    'name' => 'Bad priority',
                    'status' => 'designing',
                    'priority' => 'urgent',
                ]);
            });
        });

        $this->assertStringContainsString('mold_project_priority_check', $failed->getMessage());
        $this->assertSame(1, DB::table($schema.'.mold_project')->count());
    }

    public function test_real_mold_pack_draft_ddl_executes_all_tables_indexes_and_foreign_keys(): void
    {
        $schema = $this->createTenantSchema(9902);
        $manifest = $this->manifest('packs/mold');
        $plan = $this->generator->plan($manifest, $schema);

        DB::transaction(fn () => $this->generator->execute($plan));

        $this->assertSame($plan->statements, $this->generator->plan($manifest, $schema)->statements);

        $tableRows = DB::select(
            "select table_name from information_schema.tables where table_schema = ? and table_type = 'BASE TABLE'",
            [$schema]
        );
        $tables = array_map(static fn (object $row): string => (string) $row->table_name, $tableRows);
        sort($tables);

        $summaryNames = array_column($plan->tables, 'name');
        sort($summaryNames);
        $this->assertSame($summaryNames, $tables);
        $this->assertCount(16, $tables);
        $this->assertSame(102, count($plan->statements));

        $summaryByName = [];

        foreach ($plan->tables as $table) {
            $summaryByName[$table['name']] = $table;
        }

        $physicalMoldProject = SqlNaming::physicalTable('mold_project');
        $this->assertSame(['name' => $physicalMoldProject, 'columns' => 30, 'indexes' => 8, 'unique' => 1], $summaryByName[$physicalMoldProject]);
        $this->assertSame(67, array_sum(array_column($plan->tables, 'indexes')));
        $this->assertSame(12, array_sum(array_column($plan->tables, 'unique')));

        $foreignKeys = $this->foreignKeys($schema);
        $this->assertCount(19, $foreignKeys);
        $foreignKeyNames = [];

        foreach ($foreignKeys as $fk) {
            $this->assertSame($schema, $fk->foreign_schema);
            $this->assertSame('a', $fk->confdeltype);
            $foreignKeyNames[] = $fk->conname;
        }

        $this->assertContains('fk_design_task_project_id', $foreignKeyNames);
        $this->assertNotContains('fk_mold_project_customer_id', $foreignKeyNames);

        $recordStatusChecks = array_filter(
            $this->checkDefinitions($schema, 'mold_project'),
            static fn (string $def): bool => str_contains($def, 'record_status'),
        );
        $this->assertCount(1, $recordStatusChecks);
        $recordStatusCheck = (string) array_values($recordStatusChecks)[0];
        $this->assertStringContainsString('active', $recordStatusCheck);
        $this->assertStringContainsString('cancelled', $recordStatusCheck);
        $this->assertStringContainsString('voided', $recordStatusCheck);

        $customerIndex = DB::selectOne(
            'select indexdef from pg_catalog.pg_indexes where schemaname = ? and tablename = ? and indexname = ?',
            [$schema, $physicalMoldProject, 'idx_mold_project_customer']
        );
        $this->assertNotNull($customerIndex);
        $this->assertStringContainsString('(customer_id)', $customerIndex->indexdef);

        $names = $this->generatedNames($plan->statements);
        $this->assertSame(count($names), count(array_unique($names)));
        $this->assertNotSame([], $names);

        foreach ($names as $name) {
            $this->assertLessThanOrEqual(SqlNaming::MAX_BYTES, strlen($name), $name);
        }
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
     * @return array<string, object>
     */
    private function columns(string $schema, string $table): array
    {
        $rows = DB::select(
            'select * from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position',
            [$schema, SqlNaming::physicalTable($table)]
        );

        $columns = [];

        foreach ($rows as $row) {
            $columns[$row->column_name] = $row;
        }

        return $columns;
    }

    /**
     * @return list<string>
     */
    private function checkDefinitions(string $schema, string $table): array
    {
        $rows = DB::select(<<<'SQL'
            select pg_get_constraintdef(c.oid) as definition
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            where n.nspname = ? and t.relname = ? and c.contype = 'c'
            order by c.conname
        SQL, [$schema, SqlNaming::physicalTable($table)]);

        return array_map(static fn (object $row): string => (string) $row->definition, $rows);
    }

    /**
     * @return list<object>
     */
    private function foreignKeys(string $schema): array
    {
        return DB::select(<<<'SQL'
            select c.conname, a.attname as column_name, ft.relname as foreign_table,
                   fn.nspname as foreign_schema, fa.attname as foreign_column, c.confdeltype
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            join pg_class ft on ft.oid = c.confrelid
            join pg_namespace fn on fn.oid = ft.relnamespace
            join pg_attribute a on a.attrelid = t.oid and a.attnum = c.conkey[1]
            join pg_attribute fa on fa.attrelid = ft.oid and fa.attnum = c.confkey[1]
            where n.nspname = ? and c.contype = 'f'
            order by c.conname
        SQL, [$schema]);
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
