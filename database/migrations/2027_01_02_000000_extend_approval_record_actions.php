<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Transition-bound approvals persist their request (action=submit, carrying the
 * target transition in related_ids) and one-time consumption (action=consume)
 * in B11; extend the action check constraint accordingly.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table core.erik_approval_record drop constraint if exists erik_approval_record_action_check;
            alter table core.erik_approval_record
                add constraint erik_approval_record_action_check
                check (action in ('approve', 'reject', 'transfer', 'withdraw', 'timeout_remind', 'comment', 'submit', 'consume'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            delete from core.erik_approval_record where action in ('submit', 'consume');
            alter table core.erik_approval_record drop constraint if exists erik_approval_record_action_check;
            alter table core.erik_approval_record
                add constraint erik_approval_record_action_check
                check (action in ('approve', 'reject', 'transfer', 'withdraw', 'timeout_remind', 'comment'));
        SQL);
    }
};
