<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreSchemaTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Expected columns per table; "?" marks a nullable column.
     *
     * @var array<string, array<string, string>>
     */
    private const COLUMNS = [
        'sys_tenant' => [
            'id' => 'bigint',
            'tenant_code' => 'varchar(32)',
            'name' => 'varchar(128)',
            'status' => 'varchar(16)',
            'timezone' => 'varchar(64)',
            'locale' => 'varchar(16)',
            'data_region' => 'varchar(32)?',
            'current_pack_id' => 'varchar(32)?',
            'current_pack_version' => 'varchar(20)?',
            'contact_name' => 'varchar(128)?',
            'contact_phone' => 'varchar(255)?',
            'contact_email' => 'varchar(512)?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'sys_org' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'parent_id' => 'bigint?',
            'code' => 'varchar(32)',
            'name' => 'varchar(128)',
            'path' => 'varchar(512)',
            'sort' => 'integer',
            'status' => 'varchar(16)',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'sys_user' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'org_id' => 'bigint?',
            'username' => 'varchar(64)',
            'name' => 'varchar(64)',
            'mobile' => 'varchar(255)?',
            'email' => 'varchar(512)?',
            'platform_accounts' => 'jsonb?',
            'password_hash' => 'varchar(255)',
            'must_change_password' => 'boolean',
            'failed_attempts' => 'integer',
            'locked_until' => 'timestamp with time zone?',
            'last_login_at' => 'timestamp with time zone?',
            'last_login_ip' => 'varchar(64)?',
            'status' => 'varchar(16)',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'text?',
            'mfa_recovery_codes' => 'jsonb?',
            'mfa_confirmed_at' => 'timestamp with time zone?',
            'mfa_last_used_step' => 'bigint?',
            'locale' => 'varchar(16)?',
        ],
        'sys_role' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'role_code' => 'varchar(32)',
            'name' => 'varchar(64)',
            'archetype' => 'varchar(20)',
            'pack_id' => 'varchar(32)?',
            'pack_version' => 'varchar(20)?',
            'permissions' => 'jsonb',
            'data_scope' => 'jsonb',
            'dynamic_rules' => 'jsonb?',
            'is_readonly' => 'boolean',
            'enabled' => 'boolean',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'sys_user_role' => [
            'user_id' => 'bigint',
            'role_id' => 'bigint',
            'tenant_id' => 'bigint',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'pack_registry' => [
            'id' => 'bigint',
            'pack_id' => 'varchar(32)',
            'version' => 'varchar(20)',
            'name' => 'varchar(64)',
            'core_version_range' => 'varchar(64)',
            'manifest' => 'jsonb',
            'manifest_checksum' => 'varchar(64)',
            'signature' => 'text?',
            'status' => 'varchar(16)',
            'counts' => 'jsonb',
            'published_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'tenant_pack_binding' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'pack_id' => 'varchar(32)',
            'pack_version' => 'varchar(20)',
            'binding_status' => 'varchar(16)',
            'schema_name' => 'varchar(64)',
            'config_snapshot' => 'jsonb?',
            'installed_at' => 'timestamp with time zone?',
            'activated_at' => 'timestamp with time zone?',
            'archived_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'pack_operation_record' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'op_type' => 'varchar(16)',
            'from_pack_id' => 'varchar(32)?',
            'from_version' => 'varchar(20)?',
            'to_pack_id' => 'varchar(32)',
            'to_version' => 'varchar(20)',
            'status' => 'varchar(20)',
            'preview_report' => 'jsonb?',
            'migration_log' => 'jsonb?',
            'approval_id' => 'bigint?',
            'requested_by' => 'bigint',
            'executed_by' => 'bigint?',
            'rollback_point' => 'varchar(255)?',
            'idempotency_key' => 'varchar(128)',
            'error_message' => 'text?',
            'started_at' => 'timestamp with time zone?',
            'finished_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'attachment' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'business_type' => 'varchar(64)',
            'business_id' => 'bigint',
            'field_code' => 'varchar(64)?',
            'filename' => 'varchar(255)',
            'mime' => 'varchar(128)',
            'size_bytes' => 'bigint',
            'storage_driver' => 'varchar(16)',
            'storage_path' => 'varchar(512)',
            'version' => 'integer',
            'sha256' => 'varchar(64)',
            'sensitivity_level' => 'varchar(16)',
            'watermark_flag' => 'boolean',
            'uploaded_by' => 'bigint',
            'status' => 'varchar(16)',
            'created_at' => 'timestamp with time zone',
            'deleted_at' => 'timestamp with time zone?',
        ],
        'notification_template' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'template_code' => 'varchar(64)',
            'pack_id' => 'varchar(32)?',
            'channel' => 'varchar(16)',
            'title_template' => 'varchar(255)',
            'body_template' => 'text',
            'variables_schema' => 'jsonb',
            'version' => 'integer',
            'enabled' => 'boolean',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'notification_outbox' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'rule_id' => 'varchar(64)',
            'dedupe_key' => 'varchar(160)',
            'recipient_type' => 'varchar(16)',
            'recipient_id' => 'bigint',
            'channel' => 'varchar(16)',
            'fallback_channel' => 'varchar(16)?',
            'template_code' => 'varchar(64)',
            'payload' => 'jsonb',
            'status' => 'varchar(16)',
            'lease_until' => 'timestamp with time zone?',
            'retry_count' => 'integer',
            'next_retry_at' => 'timestamp with time zone?',
            'error' => 'text?',
            'scheduled_at' => 'timestamp with time zone?',
            'sent_at' => 'timestamp with time zone?',
            'delivered_at' => 'timestamp with time zone?',
            'receipt' => 'jsonb?',
            'read_at' => 'timestamp with time zone?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
        'notification_preference' => [
            'id' => 'bigint',
            'tenant_id' => 'bigint',
            'user_id' => 'bigint',
            'rule_node' => 'varchar(64)',
            'subscribed' => 'boolean',
            'quiet_hours' => 'jsonb?',
            'preferred_channel' => 'varchar(16)?',
            'fallback_channel' => 'varchar(16)?',
            'mandatory_note' => 'varchar(255)?',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
        ],
    ];

    public function test_all_b1_b10_tables_live_in_the_core_schema(): void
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
                $type = $row->data_type === 'character varying'
                    ? "varchar({$row->character_maximum_length})"
                    : $row->data_type;
                $actual[$row->column_name] = $type.($row->is_nullable === 'YES' ? '?' : '');
            }

            $this->assertSame($expected, $actual, "Columns for [{$table}] do not match the design doc.");
        }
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
            $primaryKeys[$row->table_name][] = $row->column_name;
        }

        foreach (array_keys(self::COLUMNS) as $table) {
            $physical = SqlNaming::physicalTable($table);
            $this->assertSame(
                $table === 'sys_user_role' ? ['user_id', 'role_id'] : ['id'],
                $primaryKeys[$physical] ?? [],
                "Primary key mismatch for [{$physical}]."
            );
        }

        $identityTables = array_map(
            static fn (string $table): string => SqlNaming::physicalTable($table),
            array_keys(array_diff_key(self::COLUMNS, ['sys_user_role' => true]))
        );
        $placeholders = implode(', ', array_fill(0, count($identityTables), '?'));
        $identity = DB::select(
            "select table_name, data_type, is_identity, identity_generation
             from information_schema.columns
             where table_schema = 'core' and column_name = 'id' and table_name in ({$placeholders})",
            $identityTables
        );

        $this->assertCount(count(self::COLUMNS) - 1, $identity);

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
            'idx_sys_tenant_status' => ['sys_tenant', 'status'],
            'idx_sys_org_tenant_id' => ['sys_org', 'tenant_id'],
            'idx_sys_user_tenant_id_status' => ['sys_user', 'tenant_id, status'],
            'idx_sys_user_tenant_id_org_id' => ['sys_user', 'tenant_id, org_id'],
            'idx_sys_user_role_tenant_user' => ['sys_user_role', 'tenant_id, user_id'],
            'idx_pack_registry_status' => ['pack_registry', 'status'],
            'idx_pack_registry_pack_id' => ['pack_registry', 'pack_id'],
            'idx_tenant_pack_binding_tenant_status' => ['tenant_pack_binding', 'tenant_id, binding_status'],
            'idx_pack_op' => ['pack_operation_record', 'tenant_id, status'],
            'idx_attachment_biz' => ['attachment', 'tenant_id, business_type, business_id'],
            'idx_outbox_status' => ['notification_outbox', 'status, next_retry_at'],
            'idx_outbox_recipient' => ['notification_outbox', 'tenant_id, recipient_id, read_at'],
            'idx_outbox_tenant_rule' => ['notification_outbox', 'tenant_id, rule_id, created_at'],
        ];

        foreach ($expected as $name => [$table, $columns]) {
            $physical = SqlNaming::physicalTable($table);
            $this->assertArrayHasKey($name, $indexes, "Index [{$name}] is missing.");
            $this->assertStringContainsString(
                "ON core.{$physical} USING btree ({$columns})",
                $indexes[$name],
                "Index [{$name}] does not target the expected table/columns."
            );
        }
    }

    public function test_unique_constraints_exist(): void
    {
        $rows = DB::select("select indexdef from pg_catalog.pg_indexes where schemaname = 'core'");
        $indexes = array_map(static fn (object $row): string => (string) $row->indexdef, $rows);

        $expected = [
            ['sys_tenant', 'tenant_code'],
            ['sys_org', 'tenant_id, code'],
            ['sys_user', 'tenant_id, username'],
            ['sys_role', 'tenant_id, role_code'],
            ['pack_registry', 'pack_id, version'],
            ['pack_operation_record', 'tenant_id, idempotency_key'],
            ['notification_template', 'tenant_id, template_code, channel, version'],
            ['notification_outbox', 'tenant_id, dedupe_key'],
            ['notification_preference', 'tenant_id, user_id, rule_node'],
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

    public function test_tenant_pack_binding_partial_unique_index(): void
    {
        $row = DB::selectOne(<<<'SQL'
            select ix.indisunique as is_unique, pg_get_expr(ix.indpred, ix.indrelid) as predicate
            from pg_index ix
            join pg_class i on i.oid = ix.indexrelid
            join pg_class t on t.oid = ix.indrelid
            join pg_namespace n on n.oid = t.relnamespace
            where n.nspname = 'core' and t.relname = ? and i.relname = 'uq_tenant_active_binding'
        SQL, [SqlNaming::physicalTable('tenant_pack_binding')]);

        $this->assertNotNull($row, 'Partial unique index uq_tenant_active_binding is missing.');
        $this->assertTrue((bool) $row->is_unique);
        $this->assertNotNull($row->predicate);

        foreach (['installing', 'active', 'frozen', 'switching'] as $status) {
            $this->assertStringContainsString("'{$status}'", $row->predicate);
        }

        $this->assertStringNotContainsString('archived', $row->predicate);
    }

    public function test_foreign_keys_match_the_design_doc(): void
    {
        $rows = DB::select(<<<'SQL'
            select t.relname as table_name, a.attname as column_name, ft.relname as foreign_table,
                   fa.attname as foreign_column, c.confdeltype
            from pg_constraint c
            join pg_class t on t.oid = c.conrelid
            join pg_namespace n on n.oid = t.relnamespace
            join pg_class ft on ft.oid = c.confrelid
            join pg_attribute a on a.attrelid = t.oid and a.attnum = c.conkey[1]
            join pg_attribute fa on fa.attrelid = ft.oid and fa.attnum = c.confkey[1]
            where n.nspname = 'core' and c.contype = 'f'
            order by t.relname, a.attname
        SQL);

        $actual = [];

        foreach ($rows as $row) {
            $actual["{$row->table_name}.{$row->column_name}"] = "{$row->foreign_table}.{$row->foreign_column}:{$row->confdeltype}";
        }

        $this->assertSame([
            SqlNaming::physicalTable('pack_operation_record').'.approval_id' => SqlNaming::physicalTable('approval_record').'.id:a',
            SqlNaming::physicalTable('sys_org').'.parent_id' => SqlNaming::physicalTable('sys_org').'.id:a',
            SqlNaming::physicalTable('sys_org').'.tenant_id' => SqlNaming::physicalTable('sys_tenant').'.id:a',
            SqlNaming::physicalTable('sys_user').'.org_id' => SqlNaming::physicalTable('sys_org').'.id:a',
        ], $actual);
    }

    public function test_check_constraints_exist(): void
    {
        $rows = DB::select(
            "select conname from pg_catalog.pg_constraint where contype = 'c' and conislocal = true and connamespace = 'core'::regnamespace"
        );
        $names = array_map(static fn (object $row): string => (string) $row->conname, $rows);

        $expected = [
            'erik_sys_tenant_status_check',
            'erik_sys_org_status_check',
            'erik_sys_user_status_check',
            'erik_sys_role_archetype_check',
            'erik_pack_registry_status_check',
            'erik_tenant_pack_binding_binding_status_check',
            'erik_pack_operation_record_op_type_check',
            'erik_pack_operation_record_status_check',
            'erik_attachment_storage_driver_check',
            'erik_attachment_sensitivity_level_check',
            'erik_attachment_status_check',
            'erik_notification_template_channel_check',
            'erik_notification_outbox_recipient_type_check',
            'erik_notification_outbox_status_check',
            'erik_notification_outbox_retry_count_check',
            'erik_approval_record_action_check',
            'erik_operation_log_actor_type_check',
            'erik_operation_log_terminal_check',
            'erik_operation_log_result_check',
            'erik_agent_run_trigger_type_check',
            'erik_agent_run_status_check',
            'erik_agent_run_feedback_type_check',
            'erik_sys_config_scope_check',
            'erik_data_request_request_type_check',
            'erik_data_request_status_check',
            'erik_partner_master_type_check',
            'erik_partner_master_status_check',
            'erik_job_run_state_status_check',
            'erik_dictionary_item_status_check',
            'erik_dictionary_item_source_check',
            'erik_tenant_pack_override_override_type_check',
            'erik_tenant_pack_override_status_check',
            'erik_pack_installed_asset_asset_type_check',
            'erik_pack_installed_definition_def_type_check',
            'erik_pack_snapshot_snapshot_type_check',
        ];

        sort($expected);
        $actual = $names;
        sort($actual);

        $this->assertSame($expected, $actual);
    }
}
