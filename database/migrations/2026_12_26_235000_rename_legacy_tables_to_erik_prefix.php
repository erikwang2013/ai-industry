<?php

use App\Domain\Tenancy\TablePrefixMigrator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $db = DB::connection();
        (new TablePrefixMigrator)->migrate($db, (string) $db->getTablePrefix());
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // One-way compatibility migration: renaming tables back would break prefixed runtime code and later migrations.
    }
};
