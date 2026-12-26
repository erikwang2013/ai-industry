<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AuditExportTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_admin_audit_export_streams_filtered_ndjson_and_logs_export(): void
    {
        $tenant = $this->makeTenant();
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        [$operator] = $this->makeUserWithRole($tenant, 'operator');

        $this->makeAuditLog($tenant->id, 'invoice.submit', 'success');
        $this->makeAuditLog($tenant->id, 'invoice.submit', 'denied');
        $this->makeAuditLog($tenant->id + 999, 'other.tenant', 'success');

        $this->asUser($operator)->get('/api/v1/admin/audit/export')
            ->assertStatus(403);

        $response = $this->asUser($admin)->get('/api/v1/admin/audit/export?action=invoice.submit&result=success&limit=10');
        $response->assertOk();
        $this->assertStringContainsString('application/x-ndjson', (string) $response->headers->get('Content-Type'));

        $content = (string) $response->streamedContent();
        $lines = array_values(array_filter(explode("\n", trim($content))));
        $this->assertCount(1, $lines);
        $row = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('invoice.submit', $row['action']);
        $this->assertSame('success', $row['result']);
        $this->assertSame($tenant->id, $row['tenant_id']);

        $audit = OperationLog::query()
            ->where('action', 'audit.export')
            ->where('tenant_id', $tenant->id)
            ->first();
        $this->assertInstanceOf(OperationLog::class, $audit);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('success', $audit->result);
    }

    public function test_audit_export_command_writes_ndjson_file(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'audit_cli']);
        $this->makeAuditLog($tenant->id, 'user.create', 'success');
        $this->makeAuditLog($tenant->id, 'user.update', 'success');
        $path = sys_get_temp_dir().'/ai-industry-audit-'.uniqid().'.ndjson';

        try {
            $exit = Artisan::call('audit:export', [
                '--tenant' => $tenant->tenant_code,
                '--output' => $path,
                '--json' => true,
            ]);
            $this->assertSame(0, $exit);
            $meta = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($tenant->id, $meta['tenant_id']);
            $this->assertSame(2, $meta['rows']);
            $lines = array_values(array_filter(explode("\n", trim((string) file_get_contents($path)))));
            $this->assertCount(2, $lines);
        } finally {
            @unlink($path);
        }
    }

    public function test_audit_archive_command_writes_ndjson_and_sha256_manifest(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'audit_archive_cli']);
        $this->makeAuditLog($tenant->id, 'user.create', 'success');
        $this->makeAuditLog($tenant->id, 'user.update', 'success');
        $dir = sys_get_temp_dir().'/ai-industry-audit-archive-'.uniqid();

        try {
            $exit = Artisan::call('audit:archive', [
                '--tenant' => $tenant->tenant_code,
                '--output-dir' => $dir,
                '--json' => true,
            ]);
            $this->assertSame(0, $exit);
            $meta = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($tenant->id, $meta['tenant_id']);
            $this->assertSame(2, $meta['rows']);
            $this->assertTrue($meta['uploaded'] === false);
            $this->assertFileExists($meta['ndjson']);
            $this->assertFileExists($meta['manifest']);

            $manifest = json_decode((string) file_get_contents($meta['manifest']), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame(2, $manifest['rows']);
            $this->assertSame(hash_file('sha256', $meta['ndjson']), $manifest['sha256']);
            $lines = array_values(array_filter(explode("\n", trim((string) file_get_contents($meta['ndjson'])))));
            $this->assertCount(2, $lines);

            $this->assertTrue(OperationLog::query()
                ->where('action', 'audit.archive')
                ->where('result', 'success')
                ->where('tenant_id', $tenant->id)
                ->exists());
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function test_audit_archive_command_reports_upload_failure(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'audit_archive_fail']);
        $dir = sys_get_temp_dir().'/ai-industry-audit-archive-fail-'.uniqid();

        try {
            $exit = Artisan::call('audit:archive', [
                '--tenant' => $tenant->tenant_code,
                '--output-dir' => $dir,
                '--upload-command' => 'sh -c "exit 1" sh',
                '--json' => true,
            ]);
            $this->assertSame(1, $exit);
            $payload = json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('UPLOAD_FAILED', $payload['error_code'] ?? null);
            $this->assertTrue(OperationLog::query()
                ->where('action', 'audit.archive')
                ->where('result', 'error')
                ->where('tenant_id', $tenant->id)
                ->exists());
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
    }

    public function test_audit_export_command_requires_tenant_and_valid_result(): void
    {
        $this->assertSame(1, Artisan::call('audit:export'));
        $tenant = $this->makeTenant(['tenant_code' => 'audit_cli_bad']);
        $this->assertSame(2, Artisan::call('audit:export', [
            '--tenant' => $tenant->tenant_code,
            '--result' => 'bogus',
        ]));
    }

    private function makeAuditLog(int $tenantId, string $action, string $result): OperationLog
    {
        return OperationLog::create([
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => 1,
            'terminal' => 'api',
            'action' => $action,
            'object_type' => 'test',
            'object_id' => '1',
            'request_id' => 'req-'.uniqid(),
            'result' => $result,
        ]);
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('audit-test')->plainTextToken);
    }
}
