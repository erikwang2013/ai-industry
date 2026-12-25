<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WidenEncryptedContactColumnsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_widens_encrypted_columns_and_down_restores_original_widths(): void
    {
        $migration = require database_path('migrations/2026_12_26_000100_widen_encrypted_contact_columns.php');

        if (! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
            $this->fail('Migration must define up() and down().');
        }

        $this->assertSame([
            'sys_tenant.contact_email' => 512,
            'sys_tenant.contact_phone' => 255,
            'sys_user.email' => 512,
            'sys_user.mobile' => 255,
        ], $this->columnWidths());

        $migration->down();

        $this->assertSame([
            'sys_tenant.contact_email' => 128,
            'sys_tenant.contact_phone' => 32,
            'sys_user.email' => 128,
            'sys_user.mobile' => 32,
        ], $this->columnWidths());

        $migration->up();

        $this->assertSame([
            'sys_tenant.contact_email' => 512,
            'sys_tenant.contact_phone' => 255,
            'sys_user.email' => 512,
            'sys_user.mobile' => 255,
        ], $this->columnWidths());
    }

    /**
     * @return array<string, int>
     */
    private function columnWidths(): array
    {
        $rows = DB::table('information_schema.columns')
            ->where('table_schema', 'core')
            ->whereIn('table_name', ['sys_tenant', 'sys_user'])
            ->whereIn('column_name', ['contact_phone', 'contact_email', 'mobile', 'email'])
            ->get(['table_name', 'column_name', 'character_maximum_length']);

        $widths = [];

        foreach ($rows as $row) {
            $widths["{$row->table_name}.{$row->column_name}"] = (int) $row->character_maximum_length;
        }

        ksort($widths);

        return $widths;
    }
}
