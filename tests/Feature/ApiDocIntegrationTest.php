<?php

namespace Tests\Feature;

use Illuminate\Routing\Router;
use Tests\TestCase;

class ApiDocIntegrationTest extends TestCase
{
    public function test_apidoc_routes_are_registered(): void
    {
        $router = app(Router::class);
        $uris = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $uris[] = $route->uri();
        }

        $this->assertContains('apidoc/config', $uris);
        $this->assertContains('apidoc/apiMenus', $uris);
        $this->assertContains('apidoc/apiDetail', $uris);
    }

    public function test_apidoc_config_lists_the_v1_app(): void
    {
        $this->getJson('/apidoc/config')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.apps.0.key', 'v1');
    }

    public function test_apidoc_menus_scan_v1_auth_controller(): void
    {
        $response = $this->getJson('/apidoc/apiMenus?appKey=v1');

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.app.key', 'v1')
            ->assertJsonPath('data.data.0.controller', 'AuthController')
            ->assertJsonFragment(['url' => '/api/v1/auth/login'])
            ->assertJsonFragment(['url' => '/api/v1/me/password']);
    }

    public function test_apidoc_detail_parses_login_and_me_annotations(): void
    {
        $loginPath = 'App\\Http\\Controllers\\Api\\V1\\AuthController@login';

        $login = $this->getJson('/apidoc/apiDetail?'.http_build_query([
            'appKey' => 'v1',
            'path' => $loginPath,
        ]));

        $login->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.title', 'Login')
            ->assertJsonPath('data.url', '/api/v1/auth/login')
            ->assertJsonPath('data.method', 'POST');

        $loginContent = $login->getContent();
        $this->assertIsString($loginContent);
        $this->assertStringContainsString('tenant_code', $loginContent);
        $this->assertStringContainsString('must_change_password', $loginContent);

        $mePath = 'App\\Http\\Controllers\\Api\\V1\\AuthController@me';

        $this->getJson('/apidoc/apiDetail?'.http_build_query([
            'appKey' => 'v1',
            'path' => $mePath,
        ]))
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.url', '/api/v1/me')
            ->assertJsonPath('data.method', 'GET')
            ->assertJsonPath('data.header.0.name', 'Authorization');
    }
}
