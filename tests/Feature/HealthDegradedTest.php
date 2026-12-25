<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class HealthDegradedTest extends TestCase
{
    public function test_healthz_returns_503_without_leaking_details_when_database_is_unavailable(): void
    {
        config([
            'database.connections.pgsql.port' => '1',
            'database.connections.pgsql.password' => 'sentinel-secret-password',
        ]);
        DB::purge('pgsql');

        $response = $this->getJson('/healthz');

        $response->assertStatus(503)->assertJson([
            'status' => 'degraded',
            'service' => 'ai-industry',
            'checks' => [
                'database' => false,
                'queue' => false,
                'storage' => true,
            ],
        ]);

        $body = $response->getContent();
        $this->assertIsString($body);
        $this->assertStringNotContainsString('sentinel-secret-password', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('127.0.0.1', $body);
        $this->assertArrayNotHasKey('trace', (array) $response->json());
    }

    public function test_healthz_returns_503_when_queue_connection_is_misconfigured(): void
    {
        config(['queue.default' => 'missing-connection']);

        $this->getJson('/healthz')
            ->assertStatus(503)
            ->assertJson([
                'status' => 'degraded',
                'checks' => [
                    'database' => true,
                    'queue' => false,
                    'storage' => true,
                ],
            ]);
    }

    public function test_healthz_returns_503_when_storage_path_is_not_writable(): void
    {
        config([
            'queue.default' => 'sync',
            'filesystems.disks.local.root' => sys_get_temp_dir().'/ai-industry-missing-'.Str::uuid(),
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
