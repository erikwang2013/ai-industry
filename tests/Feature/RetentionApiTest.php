<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Retention\RetentionService;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class RetentionApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private SysTenant $tenant;

    private SysUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant();
        [$this->admin] = $this->makeUserWithRole($this->tenant, 'system_admin');
    }

    public function test_retention_summary_requires_authentication(): void
    {
        $this->getJson('/api/v1/admin/retention/summary')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_system_admin_reads_retention_summary_and_other_roles_are_denied_audited(): void
    {
        [$executive] = $this->makeUserWithRole($this->tenant, 'executive');
        [$operator] = $this->makeUserWithRole($this->tenant, 'operator');
        $config = $this->app->make(ConfigService::class);
        $config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'retention.log_days', 30, $this->admin->id);
        DB::table('core.operation_log')->insert([
            'tenant_id' => $this->tenant->id,
            'actor_type' => 'system',
            'actor_id' => null,
            'terminal' => 'api',
            'action' => 'retention.test',
            'object_type' => 'test',
            'object_id' => '1',
            'request_id' => 'ret-api-1',
            'result' => 'success',
            'created_at' => now()->subDays(60),
        ]);
        $this->app->make(RetentionService::class)->scan($this->tenant->id);

        $this->asUser($executive)->getJson('/api/v1/admin/retention/summary')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->getJson('/api/v1/admin/retention/summary')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $response = $this->asUser($this->admin)->getJson('/api/v1/admin/retention/summary');
        $response->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $this->tenant->id)
            ->assertJsonPath('data.categories.log.configured', true)
            ->assertJsonPath('data.categories.log.retention_days', 30)
            ->assertJsonPath('data.categories.log.due_count', 1)
            ->assertJsonPath('data.categories.attachment.configured', false)
            ->assertJsonCount(1, 'data.open_requests')
            ->assertJsonPath('data.open_requests.0.subject_ref', 'retention:log')
            ->assertJsonPath('data.open_requests.0.status', 'pending');

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:data:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && ($log->after_json['permission'] ?? null) === 'admin:data:read'));
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('retention-api-test')->plainTextToken);
    }
}
