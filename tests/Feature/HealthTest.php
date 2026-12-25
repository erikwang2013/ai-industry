<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_reports_ok_when_all_checks_pass(): void
    {
        $response = $this->getJson('/healthz');

        $response->assertOk()
            ->assertHeader('X-Request-Id')
            ->assertJson([
                'status' => 'ok',
                'service' => 'ai-industry',
                'version' => config('app.version'),
                'checks' => [
                    'database' => true,
                    'queue' => true,
                    'storage' => true,
                ],
            ])
            ->assertJsonStructure([
                'status',
                'service',
                'version',
                'checks' => ['database', 'queue', 'storage'],
                'time',
                'request_id',
            ]);

        $time = $response->json('time');
        $this->assertIsString($time);
        $this->assertNotFalse(DateTimeImmutable::createFromFormat(DATE_ATOM, $time));

        $requestId = $response->headers->get('X-Request-Id');
        $this->assertIsString($requestId);
        $this->assertSame($requestId, $response->json('request_id'));
    }
}
