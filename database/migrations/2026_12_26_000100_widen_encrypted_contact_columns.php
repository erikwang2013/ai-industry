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
        // Encryptable ciphertext exceeds the original phone/email widths (varchar(32)/varchar(128)).
        DB::unprepared(<<<'SQL'
            alter table core.erik_sys_tenant
                alter column contact_phone type varchar(255),
                alter column contact_email type varchar(512);
            alter table core.erik_sys_user
                alter column mobile type varchar(255),
                alter column email type varchar(512);
        SQL);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Fails loudly if encrypted values still exceed the original widths, which is preferred over truncation.
        DB::unprepared(<<<'SQL'
            alter table core.erik_sys_tenant
                alter column contact_phone type varchar(32),
                alter column contact_email type varchar(128);
            alter table core.erik_sys_user
                alter column mobile type varchar(32),
                alter column email type varchar(128);
        SQL);
    }
};
