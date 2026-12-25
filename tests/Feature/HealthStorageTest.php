<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_reports_ok_for_configured_oss_default_disk_without_network_calls(): void
    {
        config(['filesystems.default' => 'oss']);

        $this->getJson('/healthz')
            ->assertOk()
            ->assertJson([
                'status' => 'ok',
                'checks' => [
                    'database' => true,
                    'queue' => true,
                    'storage' => true,
                ],
            ]);
    }

    public function test_healthz_reports_degraded_when_oss_configuration_is_incomplete(): void
    {
        config([
            'filesystems.default' => 'oss',
            'filesystems.disks.oss.secret' => null,
        ]);

        $this->getJson('/healthz')
            ->assertStatus(503)
            ->assertJson([
                'status' => 'degraded',
                'checks' => [
                    'database' => true,
                    'queue' => true,
                    'storage' => false,
                ],
            ]);
    }
}
