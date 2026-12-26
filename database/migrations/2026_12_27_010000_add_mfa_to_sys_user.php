<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table core.erik_sys_user
                add column if not exists mfa_enabled boolean not null default false,
                add column if not exists mfa_secret text,
                add column if not exists mfa_recovery_codes jsonb,
                add column if not exists mfa_confirmed_at timestamptz,
                add column if not exists mfa_last_used_step bigint;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            alter table core.erik_sys_user
                drop column if exists mfa_last_used_step,
                drop column if exists mfa_confirmed_at,
                drop column if exists mfa_recovery_codes,
                drop column if exists mfa_secret,
                drop column if exists mfa_enabled;
        SQL);
    }
};
