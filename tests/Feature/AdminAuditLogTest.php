<?php

namespace Tests\Feature;

use App\Filament\Pages\AuditLogAdmin;
use App\Models\OperationLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class AdminAuditLogTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_admin_can_view_filter_and_inspect_tenant_audit_logs(): void
    {
        $tenant = $this->makeTenant(['tenant_code' => 'audit_page']);
        $other = $this->makeTenant(['tenant_code' => 'audit_other']);
        [$admin] = $this->makeUserWithRole($tenant, 'system_admin');
        [$operator] = $this->makeUserWithRole($tenant, 'operator');

        $log = $this->log($tenant->id, 'config.set', 'success', ['config_key' => 'x']);
        $this->log($tenant->id, 'login', 'denied', ['username' => 'alice']);
        $otherLog = $this->log($other->id, 'secret.action', 'success');

        $this->actingAs($admin, 'admin')->get('/admin/audit-logs')
            ->assertOk()
            ->assertSee('审计日志 B12')
            ->assertSee('config.set')
            ->assertDontSee('secret.action');

        $this->actingAs($operator, 'admin')->get('/admin/audit-logs')
            ->assertForbidden();

        Livewire::actingAs($admin, 'admin')
            ->test(AuditLogAdmin::class)
            ->assertSee('config.set')
            ->assertSee('login')
            ->assertDontSee('secret.action')
            ->set('filterAction', 'config.')
            ->assertSee('config.set')
            ->assertDontSee('login')
            ->set('filterResult', 'denied')
            ->assertDontSee('config.set')
            ->set('filterAction', '')
            ->set('filterResult', '')
            ->call('select', $log->id)
            ->assertSet('detail.action', 'config.set')
            ->assertSet('detail.after_json', fn (mixed $value): bool => is_string($value) && str_contains($value, 'config_key'))
            ->call('select', $otherLog->id)
            ->assertSet('detail', null)
            ->assertSet('errorMessage', '审计日志不存在。')
            ->call('closeDetail')
            ->assertSet('detail', null);
    }

    /**
     * @param  array<string, mixed>|null  $after
     */
    private function log(int $tenantId, string $action, string $result, ?array $after = null): OperationLog
    {
        return OperationLog::create([
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => 1,
            'terminal' => 'api',
            'action' => $action,
            'object_type' => 'sys_config',
            'object_id' => '1',
            'after_json' => $after,
            'request_id' => 'req-'.uniqid(),
            'result' => $result,
        ]);
    }
}
