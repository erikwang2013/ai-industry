<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Encryptable ciphertext for partner contact fields exceeds the original
     * varchar(32)/varchar(128) widths.
     */
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table core.erik_partner_master
                alter column contact_phone type varchar(255),
                alter column contact_email type varchar(512);
        SQL);
    }

    public function down(): void
    {
        // Fails loudly if encrypted values still exceed the original widths.
        DB::unprepared(<<<'SQL'
            alter table core.erik_partner_master
                alter column contact_phone type varchar(32),
                alter column contact_email type varchar(128);
        SQL);
    }
};
