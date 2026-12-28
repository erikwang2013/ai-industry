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
                      and conrelid = 'core.erik_pack_operation_record'::regclass
                      and pg_get_constraintdef(oid) like 'UNIQUE (idempotency_key)%'
                loop
                    execute format('alter table %s drop constraint %I', c.tbl, c.conname);
                end loop;
            end
            $$;
        SQL);

        DB::statement('create unique index if not exists uq_pack_operation_tenant_idempotency on core.erik_pack_operation_record (tenant_id, idempotency_key)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists core.uq_pack_operation_tenant_idempotency');
        DB::statement('alter table core.erik_pack_operation_record add constraint erik_pack_operation_record_idempotency_key_key unique (idempotency_key)');
    }
};
