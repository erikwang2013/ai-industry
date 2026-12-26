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
            create schema if not exists core;

            create table core.erik_sys_tenant (
                id bigint generated always as identity primary key,
                tenant_code varchar(32) not null unique,
                name varchar(128) not null,
                status varchar(16) not null default 'provisioning' check (status in ('provisioning', 'active', 'frozen', 'terminated')),
                timezone varchar(64) not null default 'Asia/Shanghai',
                locale varchar(16) not null default 'zh-CN',
                data_region varchar(32),
                current_pack_id varchar(32),
                current_pack_version varchar(20),
                contact_name varchar(128),
                contact_phone varchar(32),
                contact_email varchar(128),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create index idx_sys_tenant_status on core.erik_sys_tenant (status);

            create table core.erik_sys_org (
                id bigint generated always as identity primary key,
                tenant_id bigint not null references core.erik_sys_tenant (id),
                parent_id bigint references core.erik_sys_org (id),
                code varchar(32) not null,
                name varchar(128) not null,
                path varchar(512) not null,
                sort integer not null default 0,
                status varchar(16) not null check (status in ('enabled', 'disabled')),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, code)
            );
            create index idx_sys_org_tenant_id on core.erik_sys_org (tenant_id);

            create table core.erik_sys_user (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                org_id bigint references core.erik_sys_org (id),
                username varchar(64) not null,
                name varchar(64) not null,
                mobile varchar(32),
                email varchar(128),
                platform_accounts jsonb,
                password_hash varchar(255) not null,
                must_change_password boolean not null default true,
                failed_attempts integer not null default 0,
                locked_until timestamptz,
                last_login_at timestamptz,
                last_login_ip varchar(64),
                status varchar(16) not null check (status in ('active', 'disabled')),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, username)
            );
            create index idx_sys_user_tenant_id_status on core.erik_sys_user (tenant_id, status);
            create index idx_sys_user_tenant_id_org_id on core.erik_sys_user (tenant_id, org_id);

            create table core.erik_sys_role (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                role_code varchar(32) not null,
                name varchar(64) not null,
                archetype varchar(20) not null check (archetype in ('executive', 'domain_admin', 'operator', 'observer', 'system_admin')),
                pack_id varchar(32),
                pack_version varchar(20),
                permissions jsonb not null,
                data_scope jsonb not null,
                dynamic_rules jsonb,
                is_readonly boolean not null default false,
                enabled boolean not null default true,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, role_code)
            );

            create table core.erik_sys_user_role (
                user_id bigint not null,
                role_id bigint not null,
                tenant_id bigint not null,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                primary key (user_id, role_id)
            );
            create index idx_sys_user_role_tenant_user on core.erik_sys_user_role (tenant_id, user_id);

            create table core.erik_pack_registry (
                id bigint generated always as identity primary key,
                pack_id varchar(32) not null,
                version varchar(20) not null,
                name varchar(64) not null,
                core_version_range varchar(64) not null,
                manifest jsonb not null,
                manifest_checksum varchar(64) not null,
                signature text,
                status varchar(16) not null check (status in ('draft', 'validated', 'published', 'deprecated')),
                counts jsonb not null,
                published_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (pack_id, version)
            );
            create index idx_pack_registry_status on core.erik_pack_registry (status);
            create index idx_pack_registry_pack_id on core.erik_pack_registry (pack_id);

            create table core.erik_tenant_pack_binding (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                pack_id varchar(32) not null,
                pack_version varchar(20) not null,
                binding_status varchar(16) not null check (binding_status in ('installing', 'active', 'frozen', 'switching', 'archived')),
                schema_name varchar(64) not null,
                config_snapshot jsonb,
                installed_at timestamptz,
                activated_at timestamptz,
                archived_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create index idx_tenant_pack_binding_tenant_status on core.erik_tenant_pack_binding (tenant_id, binding_status);
            create unique index uq_tenant_active_binding on core.erik_tenant_pack_binding (tenant_id) where binding_status in ('installing', 'active', 'frozen', 'switching');

            create table core.erik_pack_operation_record (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                op_type varchar(16) not null check (op_type in ('install', 'upgrade', 'switch', 'rollback')),
                from_pack_id varchar(32),
                from_version varchar(20),
                to_pack_id varchar(32) not null,
                to_version varchar(20) not null,
                status varchar(20) not null check (status in ('pending', 'previewed', 'approved', 'running', 'succeeded', 'failed', 'rolled_back')),
                preview_report jsonb,
                migration_log jsonb,
                approval_id bigint, -- FK to core.erik_approval_record (B11) once that table exists
                requested_by bigint not null,
                executed_by bigint,
                rollback_point varchar(255),
                idempotency_key varchar(128) not null unique,
                error_message text,
                started_at timestamptz,
                finished_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create index idx_pack_op on core.erik_pack_operation_record (tenant_id, status);

            create table core.erik_attachment (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                business_type varchar(64) not null,
                business_id bigint not null,
                field_code varchar(64),
                filename varchar(255) not null,
                mime varchar(128) not null,
                size_bytes bigint not null,
                storage_driver varchar(16) not null check (storage_driver in ('local', 'oss', 'minio')),
                storage_path varchar(512) not null,
                version integer not null default 1,
                sha256 varchar(64) not null,
                sensitivity_level varchar(16) not null check (sensitivity_level in ('public', 'internal', 'confidential', 'secret')),
                watermark_flag boolean not null default false,
                uploaded_by bigint not null,
                status varchar(16) not null check (status in ('active', 'deleted')),
                created_at timestamptz not null default now(),
                deleted_at timestamptz
            );
            create index idx_attachment_biz on core.erik_attachment (tenant_id, business_type, business_id);

            create table core.erik_notification_template (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                template_code varchar(64) not null,
                pack_id varchar(32),
                channel varchar(16) not null check (channel in ('inapp', 'wecom', 'wechat', 'smtp', 'sms')),
                title_template varchar(255) not null,
                body_template text not null,
                variables_schema jsonb not null,
                version integer not null default 1,
                enabled boolean not null default true,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, template_code, channel, version)
            );

            create table core.erik_notification_outbox (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                rule_id varchar(64) not null,
                dedupe_key varchar(160) not null unique,
                recipient_type varchar(16) not null check (recipient_type in ('user', 'role', 'partner')),
                recipient_id bigint not null,
                channel varchar(16) not null,
                fallback_channel varchar(16),
                template_code varchar(64) not null,
                payload jsonb not null,
                status varchar(16) not null check (status in ('pending', 'sending', 'sent', 'delivered', 'failed', 'cancelled')),
                lease_until timestamptz,
                retry_count integer not null default 0 check (retry_count between 0 and 5),
                next_retry_at timestamptz,
                error text,
                scheduled_at timestamptz,
                sent_at timestamptz,
                delivered_at timestamptz,
                receipt jsonb,
                read_at timestamptz,
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now()
            );
            create index idx_outbox_status on core.erik_notification_outbox (status, next_retry_at);
            create index idx_outbox_recipient on core.erik_notification_outbox (tenant_id, recipient_id, read_at);
            create index idx_outbox_tenant_rule on core.erik_notification_outbox (tenant_id, rule_id, created_at);

            create table core.erik_notification_preference (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                user_id bigint not null,
                rule_node varchar(64) not null,
                subscribed boolean not null default true,
                quiet_hours jsonb,
                preferred_channel varchar(16),
                fallback_channel varchar(16),
                mandatory_note varchar(255),
                created_at timestamptz not null default now(),
                updated_at timestamptz not null default now(),
                unique (tenant_id, user_id, rule_node)
            );
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop table if exists core.erik_notification_preference;
            drop table if exists core.erik_notification_outbox;
            drop table if exists core.erik_notification_template;
            drop table if exists core.erik_attachment;
            drop table if exists core.erik_pack_operation_record;
            drop table if exists core.erik_tenant_pack_binding;
            drop table if exists core.erik_pack_registry;
            drop table if exists core.erik_sys_user_role;
            drop table if exists core.erik_sys_role;
            drop table if exists core.erik_sys_user;
            drop table if exists core.erik_sys_org;
            drop table if exists core.erik_sys_tenant;
        SQL);
    }
};
