<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Soft delete for B15 work calendar slots: non-super deletes only set
 * deleted_at; the slot unique index becomes partial so a slot can be re-created
 * after a soft delete. Super-permission deletes physically remove the row.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table core.erik_work_calendar add column if not exists deleted_at timestamptz null;
            drop index if exists core.uq_work_calendar_slot;
            create unique index uq_work_calendar_slot on core.erik_work_calendar (tenant_id, date, shift_code, (coalesce(dept_id, 0)), (coalesce(equipment_id, 0))) where deleted_at is null;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            delete from core.erik_work_calendar where deleted_at is not null;
            drop index if exists core.uq_work_calendar_slot;
            create unique index uq_work_calendar_slot on core.erik_work_calendar (tenant_id, date, shift_code, (coalesce(dept_id, 0)), (coalesce(equipment_id, 0)));
            alter table core.erik_work_calendar drop column if exists deleted_at;
        SQL);
    }
};
