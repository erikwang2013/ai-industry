<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestIdMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/request-id', fn (Request $request) => response()->json([
            'attribute' => $request->attributes->get('request_id'),
            'header' => $request->header('X-Request-Id'),
            'context' => Context::get('request_id'),
        ]));
    }

    public function test_generates_uuid_when_header_is_missing(): void
    {
        $response = $this->getJson('/_test/request-id');

        $response->assertOk();
        $requestId = $response->headers->get('X-Request-Id');
        $this->assertIsString($requestId);
        $this->assertTrue(Str::isUuid($requestId));
        $response->assertJson([
            'attribute' => $requestId,
            'header' => $requestId,
            'context' => $requestId,
        ]);
    }

    public function test_accepts_and_propagates_incoming_request_id(): void
    {
        $response = $this->withHeader('X-Request-Id', 'client-trace-123_abc')
            ->getJson('/_test/request-id');

        $response->assertOk()
            ->assertHeader('X-Request-Id', 'client-trace-123_abc')
            ->assertJson([
                'attribute' => 'client-trace-123_abc',
                'header' => 'client-trace-123_abc',
                'context' => 'client-trace-123_abc',
            ]);
    }

    public function test_replaces_unsafe_incoming_request_id_with_uuid(): void
    {
        $response = $this->withHeader('X-Request-Id', str_repeat('a', 100))
            ->getJson('/_test/request-id');

        $response->assertOk();
        $requestId = $response->headers->get('X-Request-Id');
        $this->assertIsString($requestId);
        $this->assertTrue(Str::isUuid($requestId));
        $this->assertNotSame(str_repeat('a', 100), $requestId);
    }

    public function test_request_id_is_attached_to_healthz_responses(): void
    {
        $response = $this->getJson('/healthz');

        $this->assertTrue($response->headers->has('X-Request-Id'));
    }

    public function test_request_id_header_is_present_on_error_responses(): void
    {
        $response = $this->withHeader('X-Request-Id', 'error-trace-1')
            ->get('/_test/does-not-exist');

        $response->assertNotFound()->assertHeader('X-Request-Id', 'error-trace-1');
    }
}
