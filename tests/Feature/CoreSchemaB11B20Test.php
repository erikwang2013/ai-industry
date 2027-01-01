<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreSchemaB11B20Test extends TestCase
{
    use RefreshDatabase;

    /**
     * Expected columns per table; "?" marks a nullable column.
     *
     * @var array<string, array<string, string>>
     */
    private const COLUMNS = [
        'approval_record' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'business_type' => 'varchar(64)',
            'business_id' => 'bigint',
            'step_no' => 'integer',
            'approver_id' => 'bigint',
            'original_approver_id' => 'bigint?',
            'action' => 'varchar(16)',
            'comment' => 'text?',
            'request_id' => 'varchar(64)',
            'related_ids' => 'jsonb?',
            'acted_at' => 'timestamp with time zone',
            'created_at' => 'timestamp with time zone',
        ],
        'operation_log' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'actor_type' => 'varchar(16)',
            'actor_id' => 'bigint?',
            'terminal' => 'varchar(16)',
            'action' => 'varchar(64)',
            'object_type' => 'varchar(64)',
            'object_id' => 'varchar(64)?',
            'before_json' => 'jsonb?',
            'after_json' => 'jsonb?',
            'request_id' => 'varchar(64)',
            'pack_id' => 'varchar(32)?',
            'pack_version' => 'varchar(20)?',
            'related_approval_id' => 'bigint?',
            'business_no' => 'varchar(64)?',
            'result' => 'varchar(16)',
            'reason' => 'varchar(255)?',
            'ip' => 'varchar(64)?',
            'created_at' => 'timestamp with time zone',
        ],
        'agent_run' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'agent_code' => 'varchar(32)',
            'trigger_type' => 'varchar(16)',
            'trigger_source' => 'varchar(64)',
            'model' => 'varchar(64)?',
            'prompt_version' => 'varchar(32)?',
            'input_summary' => 'jsonb',
            'output_json' => 'jsonb?',
            'report_type' => 'varchar(32)?',
            'status' => 'varchar(24)',
            'error' => 'text?',
            'token_input' => 'integer',
            'token_output' => 'integer',
            'cost' => 'numeric(12,4)',
            'feedback_type' => 'varchar(16)?',
            'feedback_note' => 'varchar(500)?',
            'started_at' => 'timestamp with time zone',
            'finished_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
        ],
        'sys_config' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'scope' => 'varchar(16)',
            'pack_id' => 'varchar(32)?',
            'config_key' => 'varchar(128)',
            'value_json' => 'jsonb',
            'description' => 'varchar(255)?',
            'version' => 'integer',
            'effective_at' => 'timestamp with time zone?',
            'updated_by' => 'bigint',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'work_calendar' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'date' => 'date',
            'is_workday' => 'boolean',
            'shift_code' => 'varchar(16)',
            'start_time' => 'time without time zone?',
            'end_time' => 'time without time zone?',
            'available_hours' => 'numeric(4,2)',
            'dept_id' => 'bigint?',
            'equipment_id' => 'bigint?',
            'note' => 'varchar(255)?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
            'deleted_at' => 'timestamp with time zone?',
        ],
        'data_request' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'request_type' => 'varchar(24)',
            'subject_ref' => 'varchar(128)',
            'applicant' => 'varchar(128)',
            'steps' => 'jsonb',
            'approver_id' => 'bigint?',
            'status' => 'varchar(16)',
            'completed_at' => 'timestamp with time zone?',
            'deletion_proof_attachment_id' => 'bigint?',
            'result' => 'text?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'partner_master' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'code' => 'varchar(32)',
            'type' => 'varchar(16)',
            'name' => 'varchar(128)',
            'category' => 'varchar(32)?',
            'contact_name' => 'varchar(64)?',
            'contact_phone' => 'varchar(255)?',
            'contact_email' => 'varchar(512)?',
            'status' => 'varchar(16)',
            'stats' => 'jsonb?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'job_run_state' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint?',
            'job_key' => 'varchar(128)',
            'run_id' => 'varchar(64)',
            'idempotency_key' => 'varchar(160)?',
            'request_hash' => 'varchar(64)?',
            'response_json' => 'jsonb?',
            'expires_at' => 'timestamp with time zone?',
            'lock_owner' => 'varchar(64)?',
            'lock_expires_at' => 'timestamp with time zone?',
            'status' => 'varchar(16)',
            'retries' => 'integer',
            'last_run_at' => 'timestamp with time zone?',
            'cursor' => 'jsonb?',
            'payload_summary' => 'jsonb?',
            'error' => 'text?',
            'alert_flag' => 'boolean',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'dictionary_item' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'dict_code' => 'varchar(64)',
            'item_code' => 'varchar(64)',
            'item_label' => 'varchar(128)',
            'sort' => 'integer',
            'status' => 'varchar(16)',
            'source' => 'varchar(16)',
            'pack_id' => 'varchar(32)?',
            'referenced_count' => 'integer',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'tenant_pack_override' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'pack_id' => 'varchar(32)',
            'override_type' => 'varchar(16)',
            'target_ref' => 'varchar(128)',
            'override_json' => 'jsonb',
            'version' => 'integer',
            'status' => 'varchar(20)',
            'approved_by' => 'bigint?',
            'effective_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'pack_installed_asset' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'pack_id' => 'varchar(32)',
            'pack_version' => 'varchar(20)',
            'asset_type' => 'varchar(16)',
            'asset_key' => 'varchar(128)',
            'schema_name' => 'varchar(64)?',
            'checksum' => 'varchar(64)',
            'meta' => 'jsonb?',
            'created_at' => 'timestamp with time zone',
        ],
        'pack_installed_definition' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'pack_id' => 'varchar(32)',
            'pack_version' => 'varchar(20)',
            'def_type' => 'varchar(16)',
            'code' => 'varchar(64)',
            'body_json' => 'jsonb',
            'checksum' => 'varchar(64)',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'pack_snapshot' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'operation_id' => 'bigint',
            'snapshot_type' => 'varchar(16)',
            'storage_path' => 'varchar(512)',
            'checksum' => 'varchar(64)',
            'size_bytes' => 'bigint',
            'expires_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
        ],
    ];

    public function test_all_b11_b20_and_engine_tables_live_in_the_core_schema(): void
    {
        $rows = DB::select("select tablename from pg_catalog.pg_tables where schemaname = 'core'");
        $tables = array_map(static fn (object $row): string => (string) $row->tablename, $rows);

        foreach (array_keys(self::COLUMNS) as $table) {
            $physical = SqlNaming::physicalTable($table);
            $this->assertContains($physical, $tables, "Table [{$physical}] should live in the core schema.");
        }
    }

    public function test_columns_match_the_design_doc(): void
    {
        foreach (self::COLUMNS as $table => $expected) {
            $rows = DB::select(
                'select * from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position',
                ['core', SqlNaming::physicalTable($table)]
            );

            $actual = [];

            foreach ($rows as $row) {
                $type = match ($row->data_type) {
                    'character varying' => "varchar({$row->character_maximum_length})",
                    'numeric' => "numeric({$row->numeric_precision},{$row->numeric_scale})",
                    default => $row->data_type,
                };
                $actual[$row->column_name] = $type.($row->is_nullable === 'YES' ? '?' : '');
            }

            $this->assertSame($expected, $actual, "Columns for [{$table}] do not match the design doc.");
        }
    }

    public function test_column_defaults_match_the_design_doc(): void
    {
        $physicalTables = array_map(
            static fn (string $table): string => SqlNaming::physicalTable($table),
            array_keys(self::COLUMNS)
        );
        $placeholders = implode(', ', array_fill(0, count($physicalTables), '?'));
        $rows = DB::select(
            "select table_name, column_name, column_default
             from information_schema.columns
             where table_schema = 'core' and table_name in ({$placeholders}) and column_default is not null",
            $physicalTables
        );
        $defaults = [];

        foreach ($rows as $row) {
            $defaults[$this->logicalName((string) $row->table_name).'.'.$row->column_name] = $row->column_default;
        }

        $expected = [
            'approval_record.step_no' => '1',
            'approval_record.created_at' => 'now()',
            'operation_log.created_at' => 'now()',
            'agent_run.token_input' => '0',
            'agent_run.token_output' => '0',
            'agent_run.cost' => '0',
            'agent_run.created_at' => 'now()',
            'sys_config.version' => '1',
            'sys_config.created_at' => 'now()',
            'sys_config.updated_at' => 'now()',
            'work_calendar.available_hours' => '8.00',
            'work_calendar.created_at' => 'now()',
            'work_calendar.updated_at' => 'now()',
            'data_request.created_at' => 'now()',
            'data_request.updated_at' => 'now()',
            'partner_master.created_at' => 'now()',
            'partner_master.updated_at' => 'now()',
            'job_run_state.retries' => '0',
            'job_run_state.alert_flag' => 'false',
            'job_run_state.created_at' => 'now()',
            'job_run_state.updated_at' => 'now()',
            'dictionary_item.sort' => '0',
            'dictionary_item.referenced_count' => '0',
            'dictionary_item.created_at' => 'now()',
            'dictionary_item.updated_at' => 'now()',
            'tenant_pack_override.version' => '1',
            'tenant_pack_override.created_at' => 'now()',
            'tenant_pack_override.updated_at' => 'now()',
            'pack_installed_asset.created_at' => 'now()',
            'pack_installed_definition.created_at' => 'now()',
            'pack_installed_definition.updated_at' => 'now()',
            'pack_snapshot.created_at' => 'now()',
        ];

        ksort($defaults);
        ksort($expected);

        $this->assertSame($expected, $defaults);
    }

    public function test_primary_keys_use_generated_always_identity(): void
    {
        $primaryKeys = [];

        $rows = DB::select(<<<'SQL'
            select t.relname as table_name, a.attname as column_name
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            cross join lateral unnest(c.conkey) with ordinality as k(attnum, ord)
            join pg_attribute a on a.attrelid = t.oid and a.attnum = k.attnum
            where n.nspname = 'core' and c.contype = 'p'
            order by t.relname, k.ord
        SQL);

        foreach ($rows as $row) {
            $logical = $this->logicalName((string) $row->table_name);

            if (array_key_exists($logical, self::COLUMNS)) {
                $primaryKeys[$logical][] = $row->column_name;
            }
        }

        foreach (array_keys(self::COLUMNS) as $table) {
            $expected = $table === 'operation_log' ? ['id', 'created_at'] : ['id'];
            $this->assertSame($expected, $primaryKeys[$table] ?? [], "Primary key mismatch for [{$table}].");
        }

        $identityTables = array_map(
            static fn (string $table): string => SqlNaming::physicalTable($table),
            array_keys(self::COLUMNS)
        );
        $placeholders = implode(', ', array_fill(0, count($identityTables), '?'));
        $identity = DB::select(
            "select table_name, data_type, is_identity, identity_generation
             from information_schema.columns
             where table_schema = 'core' and column_name = 'id' and table_name in ({$placeholders})",
            $identityTables
        );

        $this->assertCount(count(self::COLUMNS), $identity);

        foreach ($identity as $column) {
            $this->assertSame('bigint', $column->data_type, "id type mismatch for [{$column->table_name}].");
            $this->assertSame('YES', $column->is_identity, "id identity missing for [{$column->table_name}].");
            $this->assertSame('ALWAYS', $column->identity_generation, "id identity must be ALWAYS for [{$column->table_name}].");
        }
    }

    public function test_named_indexes_exist(): void
    {
        $rows = DB::select("select indexname, indexdef from pg_catalog.pg_indexes where schemaname = 'core'");
        $indexes = [];

        foreach ($rows as $row) {
            $indexes[(string) $row->indexname] = (string) $row->indexdef;
        }

        $expected = [
            'idx_approval_biz' => ['approval_record', 'tenant_id, business_type, business_id'],
            'idx_approval_approver' => ['approval_record', 'tenant_id, approver_id, acted_at'],
            'idx_log_tenant_obj' => ['operation_log', 'tenant_id, object_type, object_id, created_at'],
            'idx_log_req' => ['operation_log', 'request_id'],
            'idx_log_tenant_time' => ['operation_log', 'tenant_id, created_at'],
            'idx_agent_run' => ['agent_run', 'tenant_id, agent_code, created_at'],
            'idx_agent_status' => ['agent_run', 'tenant_id, status'],
            'idx_partner' => ['partner_master', 'tenant_id, type, status'],
            'idx_partner_name' => ['partner_master', 'tenant_id, name'],
            'idx_job' => ['job_run_state', 'job_key, status, last_run_at'],
            'idx_job_expires' => ['job_run_state', 'expires_at'],
            'idx_pack_installed_asset' => ['pack_installed_asset', 'tenant_id, pack_id, pack_version, asset_type'],
        ];

        foreach ($expected as $name => [$table, $columns]) {
            $physical = SqlNaming::physicalTable($table);
            $this->assertArrayHasKey($name, $indexes, "Index [{$name}] is missing.");
            $this->assertStringContainsString(
                "ON core.{$physical} USING btree ({$columns})",
                str_replace(' ON ONLY ', ' ON ', $indexes[$name]),
                "Index [{$name}] does not target the expected table/columns."
            );
        }
    }

    public function test_unique_constraints_exist(): void
    {
        $rows = DB::select("select indexdef from pg_catalog.pg_indexes where schemaname = 'core'");
        $indexes = array_map(static fn (object $row): string => (string) $row->indexdef, $rows);

        $expected = [
            ['partner_master', 'tenant_id, code'],
            ['job_run_state', 'run_id'],
            ['job_run_state', 'tenant_id, idempotency_key'],
            ['dictionary_item', 'tenant_id, dict_code, item_code'],
            ['pack_installed_definition', 'tenant_id, def_type, code'],
        ];

        foreach ($expected as [$table, $columns]) {
            $physical = SqlNaming::physicalTable($table);
            $found = false;

            foreach ($indexes as $definition) {
                if (str_starts_with($definition, 'CREATE UNIQUE INDEX')
                    && str_contains($definition, "ON core.{$physical} USING btree ({$columns})")) {
                    $found = true;
                    break;
                }
            }

            $this->assertTrue($found, "Missing unique constraint on [{$table}] ({$columns}).");
        }
    }

    public function test_expression_unique_indexes_exist(): void
    {
        $rows = DB::select("select indexname, indexdef from pg_catalog.pg_indexes where schemaname = 'core'");
        $definitions = [];

        foreach ($rows as $row) {
            $definitions[(string) $row->indexname] = (string) $row->indexdef;
        }

        $this->assertArrayHasKey('uq_sys_config_key', $definitions);
        $this->assertStringStartsWith(
            'CREATE UNIQUE INDEX uq_sys_config_key ON core.'.SqlNaming::physicalTable('sys_config')." USING btree (tenant_id, scope, COALESCE(pack_id, ''::character varying), config_key)",
            $definitions['uq_sys_config_key']
        );

        $this->assertArrayHasKey('uq_work_calendar_slot', $definitions);
        $this->assertStringStartsWith(
            'CREATE UNIQUE INDEX uq_work_calendar_slot ON core.'.SqlNaming::physicalTable('work_calendar').' USING btree (tenant_id, date, shift_code, COALESCE(dept_id, (0)::bigint), COALESCE(equipment_id, (0)::bigint))',
            $definitions['uq_work_calendar_slot']
        );
    }

    public function test_operation_log_append_only_triggers_exist(): void
    {
        $rows = DB::select(
            'select tgname from pg_catalog.pg_trigger where tgrelid = ?::regclass and not tgisinternal',
            ['core.'.SqlNaming::physicalTable('operation_log')]
        );
        $triggers = array_map(static fn (object $row): string => (string) $row->tgname, $rows);

        sort($triggers);

        $this->assertSame(['trg_operation_log_append_only', 'trg_operation_log_no_truncate'], $triggers);
    }

    private function logicalName(string $physical): string
    {
        $prefix = SqlNaming::tablePrefix();

        return str_starts_with($physical, $prefix) ? substr($physical, strlen($prefix)) : $physical;
    }
}
