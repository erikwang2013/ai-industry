<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            do $$
            declare c record;
            begin
                for c in
                    select conname, conrelid::regclass as tbl
                    from pg_constraint
                    where contype = 'u'
                      and conrelid = 'core.erik_notification_outbox'::regclass
                      and pg_get_constraintdef(oid) like 'UNIQUE (dedupe_key)%'
                loop
                    execute format('alter table %s drop constraint %I', c.tbl, c.conname);
                end loop;
            end
            $$;
        SQL);

        DB::statement('create unique index if not exists uq_notification_outbox_tenant_dedupe on core.erik_notification_outbox (tenant_id, dedupe_key)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists core.uq_notification_outbox_tenant_dedupe');
        DB::statement('alter table core.erik_notification_outbox add constraint erik_notification_outbox_dedupe_key_key unique (dedupe_key)');
    }
};
