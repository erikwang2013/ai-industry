<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

class InstallScriptTest extends TestCase
{
    public function test_install_script_has_valid_syntax_and_help(): void
    {
        $syntax = new Process(['bash', '-n', base_path('install.sh')]);
        $syntax->run();
        $this->assertSame(0, $syntax->getExitCode(), $syntax->getErrorOutput());

        $help = new Process(['bash', base_path('install.sh'), '--help']);
        $help->run();
        $this->assertSame(0, $help->getExitCode());
        $output = $help->getOutput();
        $this->assertStringContainsString('AI Industry one-click installer', $output);
        $this->assertStringContainsString('--port PORT', $output);
        $this->assertStringContainsString('--oss-port PORT', $output);
        $this->assertStringContainsString('--skip-storage', $output);
        $this->assertStringContainsString('--dry-run', $output);
        $this->assertStringContainsString('system:bootstrap', $output);
    }

    public function test_install_script_dry_run_prints_plan_without_side_effects(): void
    {
        $env = base_path('.env');
        $before = is_file($env) ? hash_file('sha256', $env) : null;

        $process = new Process(['bash', base_path('install.sh'), '--dry-run', '--port', '8099'], base_path());
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $output = $process->getOutput();
        $this->assertStringContainsString('[dry-run]', $output);
        $this->assertStringContainsString('http://127.0.0.1:8099/healthz', $output);
        $this->assertStringContainsString('docker compose up -d --build', $output);
        $this->assertStringContainsString('system:bootstrap', $output);
        $this->assertStringContainsString('--admin-username=admin', $output);

        $after = is_file($env) ? hash_file('sha256', $env) : null;
        $this->assertSame($before, $after);
    }

    public function test_install_script_rejects_invalid_port(): void
    {
        $process = new Process(['bash', base_path('install.sh'), '--port', '99999', '--dry-run'], base_path());
        $process->run();
        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('--port must be an integer between 1 and 65535', $process->getErrorOutput());

        $oss = new Process(['bash', base_path('install.sh'), '--oss-port', '0', '--dry-run'], base_path());
        $oss->run();
        $this->assertNotSame(0, $oss->getExitCode());
        $this->assertStringContainsString('--oss-port must be an integer between 1 and 65535', $oss->getErrorOutput());
    }
}
