<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class H5ShellTest extends TestCase
{
    use RefreshDatabase;

    public function test_h5_shell_serves_spa_entries_with_laravel_meta(): void
    {
        foreach (['/h5', '/h5/todos', '/h5/forms/leave?record_id=3'] as $path) {
            $response = $this->get($path);

            $response->assertOk()
                ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
                ->assertSee('id="app"', false)
                ->assertSee('<link rel="manifest" href="/h5/manifest.webmanifest">', false)
                ->assertSee('window.__H5_CONFIG__', false)
                ->assertSee('apiBaseUrl:', false)
                ->assertSee('viewport-fit=cover', false);
        }
    }

    public function test_h5_shell_api_base_url_is_configurable(): void
    {
        config()->set('app.h5_api_base_url', 'https://api.example.com/api/v1');

        $this->get('/h5')
            ->assertOk()
            ->assertSee('apiBaseUrl: '.json_encode('https://api.example.com/api/v1'), false);
    }

    public function test_h5_shell_references_built_assets_or_shows_build_hint(): void
    {
        $response = $this->get('/h5/todos');
        $response->assertOk();

        if (is_file(public_path('h5/.vite/manifest.json'))) {
            $html = (string) $response->getContent();
            $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/h5/assets/[^"]+\.css">#', $html);
            $this->assertMatchesRegularExpression('#<script type="module" src="/h5/assets/[^"]+\.js"></script>#', $html);
            $response->assertDontSee('npm run build:h5');
        } else {
            $response->assertSee('npm run build:h5');
        }
    }

    public function test_h5_route_only_matches_h5_prefix_and_keeps_root_route(): void
    {
        $this->get('/')->assertRedirect('/admin');

        $h5 = app('router')->getRoutes()->match(Request::create('/h5/approvals/leave/9'));
        $this->assertSame('h5.shell', $h5->getName());
        $this->assertSame('h5.shell', Route::getRoutes()->match(Request::create('/h5'))->getName());

        $admin = app('router')->getRoutes()->match(Request::create('/admin/login'));
        $this->assertNotSame('h5.shell', $admin->getName());
    }
}
