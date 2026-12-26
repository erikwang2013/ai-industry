<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create table core.erik_approval_record (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                business_type varchar(64) not null,
                business_id bigint not null,
                step_no integer not null default 1,
                approver_id bigint not null,
                original_approver_id bigint,
                action varchar(16) not null check (action in ('approve', 'reject', 'transfer', 'withdraw', 'timeout_remind', 'comment')),
                comment text,
                request_id varchar(64) not null,
                related_ids jsonb,
                acted_at timestamptz not null,
                created_at timestamptz not null default now()
            );
            create index idx_approval_biz on core.erik_approval_record (tenant_id, business_type, business_id);
            create index idx_approval_approver on core.erik_approval_record (tenant_id, approver_id, acted_at);

            alter table core.erik_pack_operation_record
                add constraint pack_operation_record_approval_id_fkey
                foreign key (approval_id) references core.erik_approval_record (id);

            create table core.erik_operation_log (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                actor_type varchar(16) not null check (actor_type in ('human', 'automation', 'ai_agent', 'system')),
                actor_id bigint,
                terminal varchar(16) not null check (terminal in ('pc', 'h5', 'service', 'api')),
                action varchar(64) not null,
                object_type varchar(64) not null,
                object_id varchar(64),
                before_json jsonb,
                after_json jsonb,
                request_id varchar(64) not null,
                pack_id varchar(32),
                pack_version varchar(20),
                related_approval_id bigint,
                business_no varchar(64),
                result varchar(16) not null check (result in ('success', 'denied', 'error')),
                reason varchar(255),
                ip varchar(64),
                created_at timestamptz not null default now()
            );
            create index idx_log_tenant_obj on core.erik_operation_log (tenant_id, object_type, object_id, created_at);
            create index idx_log_req on core.erik_operation_log (request_id);
            create index idx_log_tenant_time on core.erik_operation_log (tenant_id, created_at);

            create or replace function core.operation_log_append_only() returns trigger
            language plpgsql as $$
            begin
                raise exception 'core.erik_operation_log is append-only; % is not allowed', tg_op
                    using errcode = '42501';
            end;
            $$;
            create trigger trg_operation_log_append_only
                before update or delete on core.erik_operation_log
                for each row execute function core.operation_log_append_only();
            create trigger trg_operation_log_no_truncate
                before truncate on core.erik_operation_log
                for each statement execute function core.operation_log_append_only();

            create table core.erik_agent_run (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                agent_code varchar(32) not null,
                trigger_type varchar(16) not null check (trigger_type in ('schedule', 'event', 'qa', 'manual')),
                trigger_source varchar(64) not null,
                model varchar(64),
                prompt_version varchar(32),
                input_summary jsonb not null,
                output_json jsonb,
                report_type varchar(32),
                status varchar(24) not null check (status in ('running', 'succeeded', 'failed', 'schema_failed', 'blocked')),
                error text,
                token_input integer not null default 0,
                token_output integer not null default 0,
                cost numeric(12,4) not null default 0,
                feedback_type varchar(16) check (feedback_type in ('accept', 'reject', 'correct')),
                feedback_note varchar(500),
                started_at timestamptz not null,
                finished_at timestamptz,
                created_at timestamptz not null default now()
            );
            create index idx_agent_run on core.erik_agent_run (tenant_id, agent_code, created_at);
            create index idx_agent_status on core.erik_agent_run (tenant_id, status);

            create table core.erik_sys_config (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                scope varchar(16) not null check (scope in ('tenant', 'pack')),
                pack_id varchar(32),
                config_key varchar(128) not null,
                value_json jsonb not null,
                description varchar(255),
                version integer not null default 1,
                effective_at timestamptz,
                updated_by bigint not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create unique index uq_sys_config_key on core.erik_sys_config (tenant_id, scope, (coalesce(pack_id, '')), config_key);

            create table core.erik_work_calendar (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                date date not null,
                is_workday boolean not null,
                shift_code varchar(16) not null,
                start_time time,
                end_time time,
                available_hours numeric(4,2) not null default 8.00,
                dept_id bigint,
                equipment_id bigint,
                note varchar(255),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create unique index uq_work_calendar_slot on core.erik_work_calendar (tenant_id, date, shift_code, (coalesce(dept_id, 0)), (coalesce(equipment_id, 0)));

            create table core.erik_data_request (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                request_type varchar(24) not null check (request_type in ('subject_access', 'subject_correct', 'subject_delete', 'tenant_delete', 'retention_cleanup')),
                subject_ref varchar(128) not null,
                applicant varchar(128) not null,
                steps jsonb not null,
                approver_id bigint,
                status varchar(16) not null check (status in ('pending', 'processing', 'completed', 'rejected')),
                completed_at timestamptz,
                deletion_proof_attachment_id bigint,
                result text,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );

            create table core.erik_partner_master (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                code varchar(32) not null,
                type varchar(16) not null check (type in ('supplier', 'customer', 'partner')),
                name varchar(128) not null,
                category varchar(32),
                contact_name varchar(64),
                contact_phone varchar(32),
                contact_email varchar(128),
                status varchar(16) not null check (status in ('enabled', 'disabled')),
                stats jsonb,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, code)
            );
            create index idx_partner on core.erik_partner_master (tenant_id, type, status);
            create index idx_partner_name on core.erik_partner_master (tenant_id, name);

            create table core.erik_job_run_state (
                id bigint generated always as identity primary key,
                tenant_id bigint,
                job_key varchar(128) not null,
                run_id varchar(64) not null unique,
                idempotency_key varchar(160),
                request_hash varchar(64),
                response_json jsonb,
                expires_at timestamptz,
                lock_owner varchar(64),
                lock_expires_at timestamptz,
                status varchar(16) not null check (status in ('pending', 'running', 'succeeded', 'failed', 'skipped')),
                retries integer not null default 0,
                last_run_at timestamptz,
                cursor jsonb,
                payload_summary jsonb,
                error text,
                alert_flag boolean not null default false,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, idempotency_key)
            );
            create index idx_job on core.erik_job_run_state (job_key, status, last_run_at);
            create index idx_job_expires on core.erik_job_run_state (expires_at);

            create table core.erik_dictionary_item (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                dict_code varchar(64) not null,
                item_code varchar(64) not null,
                item_label varchar(128) not null,
                sort integer not null default 0,
                status varchar(16) not null check (status in ('enabled', 'disabled')),
                source varchar(16) not null check (source in ('base', 'pack', 'tenant_override')),
                pack_id varchar(32),
                referenced_count integer not null default 0,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, dict_code, item_code)
            );

            create table core.erik_tenant_pack_override (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                pack_id varchar(32) not null,
                override_type varchar(16) not null check (override_type in ('field', 'enum', 'form', 'automation', 'agent', 'dashboard')),
                target_ref varchar(128) not null,
                override_json jsonb not null,
                version integer not null default 1,
                status varchar(20) not null check (status in ('draft', 'pending_approval', 'effective', 'rolled_back')),
                approved_by bigint,
                effective_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );

            create table core.erik_pack_installed_asset (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                pack_id varchar(32) not null,
                pack_version varchar(20) not null,
                asset_type varchar(16) not null check (asset_type in ('table', 'index', 'constraint', 'view', 'form', 'role', 'automation', 'agent', 'dashboard', 'dictionary', 'seed')),
                asset_key varchar(128) not null,
                schema_name varchar(64),
                checksum varchar(64) not null,
                meta jsonb,
                created_at timestamptz not null default now()
            );
            create index idx_pack_installed_asset on core.erik_pack_installed_asset (tenant_id, pack_id, pack_version, asset_type);

            create table core.erik_pack_installed_definition (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                pack_id varchar(32) not null,
                pack_version varchar(20) not null,
                def_type varchar(16) not null check (def_type in ('form', 'state', 'automation', 'agent', 'dashboard', 'role', 'poka_yoke')),
                code varchar(64) not null,
                body_json jsonb not null,
                checksum varchar(64) not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, def_type, code)
            );

            create table core.erik_pack_snapshot (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                operation_id bigint not null,
                snapshot_type varchar(16) not null check (snapshot_type in ('schema_dump', 'json_export', 'file_archive')),
                storage_path varchar(512) not null,
                checksum varchar(64) not null,
                size_bytes bigint not null,
                expires_at timestamptz,
                created_at timestamptz not null default now()
            );
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop table if exists core.erik_pack_snapshot;
            drop table if exists core.erik_pack_installed_definition;
            drop table if exists core.erik_pack_installed_asset;
            drop table if exists core.erik_tenant_pack_override;
            drop table if exists core.erik_dictionary_item;
            drop table if exists core.erik_job_run_state;
            drop table if exists core.erik_partner_master;
            drop table if exists core.erik_data_request;
            drop table if exists core.erik_work_calendar;
            drop table if exists core.erik_sys_config;
            drop table if exists core.erik_agent_run;
            drop table if exists core.erik_operation_log;
            drop function if exists core.operation_log_append_only();
            alter table core.erik_pack_operation_record drop constraint if exists pack_operation_record_approval_id_fkey;
            drop table if exists core.erik_approval_record;
        SQL);
    }
};
