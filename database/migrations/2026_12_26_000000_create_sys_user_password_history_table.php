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
            create table core.erik_sys_user_password_history (
                id bigint generated always as identity primary key,
                tenant_id bigint not null,
                user_id bigint not null,
                password_hash varchar(255) not null,
                created_at timestamptz not null default now()
            );
            create index idx_sys_user_password_history_tenant_user on core.erik_sys_user_password_history (tenant_id, user_id);
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::unprepared('drop table if exists core.erik_sys_user_password_history;');
    }
};
