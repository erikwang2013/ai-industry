<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Per-user UI/API locale preference (en base, zh_CN translation). Null falls
 * back to the tenant locale, then the request Accept-Language/config locale.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table core.erik_sys_user add column if not exists locale varchar(16) null');
    }

    public function down(): void
    {
        DB::statement('alter table core.erik_sys_user drop column if exists locale');
    }
};
