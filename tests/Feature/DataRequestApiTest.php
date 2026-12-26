<?php

namespace Tests\Feature;

use App\Domain\DataRequest\DataRequestService;
use App\Models\DataRequest;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class DataRequestApiTest extends TestCase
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

    public function test_data_request_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/data-requests')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/data-requests', [])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/data-requests/1')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/data-requests/1/process', ['action' => 'start'])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_executive_destroy_permission_does_not_grant_read_or_write(): void
    {
        [$executive] = $this->makeUserWithRole($this->tenant, 'executive');
        [$operator] = $this->makeUserWithRole($this->tenant, 'operator');
        $plain = $this->makeUser($this->tenant);
        $created = $this->requests()->create($this->admin, [
            'request_type' => 'subject_access',
            'subject_ref' => 'u1',
            'applicant' => 'alice',
        ]);

        $this->asUser($executive)->getJson('/api/v1/data-requests')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->getJson('/api/v1/data-requests/'.$created['id'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->postJson('/api/v1/data-requests', [
            'request_type' => 'subject_access',
            'subject_ref' => 'u2',
            'applicant' => 'bob',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($executive)->postJson('/api/v1/data-requests/'.$created['id'].'/process', ['action' => 'start'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->getJson('/api/v1/data-requests')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($plain)->postJson('/api/v1/data-requests', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:data:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && ($log->after_json['permission'] ?? null) === 'admin:data:write'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && ($log->after_json['permission'] ?? null) === 'admin:data:read'));
        $this->assertSame('pending', DataRequest::query()->findOrFail($created['id'])->status);
    }

    public function test_system_admin_creates_lists_shows_and_processes_with_audit(): void
    {
        $create = $this->asUser($this->admin)->postJson('/api/v1/data-requests', [
            'request_type' => 'subject_delete',
            'subject_ref' => 'subject-7',
            'applicant' => 'alice',
            'note' => 'api create',
        ]);
        $create->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.request_type', 'subject_delete')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.steps.0.action', 'create')
            ->assertJsonPath('data.steps.0.status_to', 'pending');
        $id = $create->json('data.id');
        $this->assertIsInt($id);

        $this->asUser($this->admin)->getJson('/api/v1/data-requests?status=pending&request_type=subject_delete&page=1&per_page=10')
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $id);

        $this->asUser($this->admin)->getJson('/api/v1/data-requests/'.$id)
            ->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.subject_ref', 'subject-7');

        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$id.'/process', [
            'action' => 'start',
            'note' => 'picked up',
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.steps.1.action', 'start');

        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$id.'/process', [
            'action' => 'complete',
            'note' => 'done',
            'result' => 'removed',
        ])->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.result', 'removed')
            ->assertJsonPath('data.steps.2.status_to', 'completed');
        $this->assertNotNull($this->requests()->get($this->admin, $id)['completed_at']);

        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$id.'/process', ['action' => 'reject'])
            ->assertStatus(409)->assertJsonPath('code', 'DATA_REQUEST_TERMINAL');

        $this->asUser($this->admin)->getJson('/api/v1/data-requests?status=completed')
            ->assertOk()->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.id', $id);

        $this->assertSame(3, OperationLog::query()
            ->whereIn('action', ['data_request.create', 'data_request.start', 'data_request.complete'])
            ->where('object_type', 'data_request')
            ->where('object_id', (string) $id)
            ->where('result', 'success')
            ->count());
    }

    public function test_validation_and_not_found_errors_use_envelope(): void
    {
        $this->asUser($this->admin)->postJson('/api/v1/data-requests', [
            'request_type' => 'nope',
            'subject_ref' => '',
            'applicant' => '',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['errors' => ['request_type', 'subject_ref', 'applicant']]);

        $this->asUser($this->admin)->getJson('/api/v1/data-requests?status=nope')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($this->admin)->getJson('/api/v1/data-requests/999999')
            ->assertStatus(404)->assertJsonPath('code', 'DATA_REQUEST_NOT_FOUND');
        $this->asUser($this->admin)->getJson('/api/v1/data-requests/not-a-number')
            ->assertStatus(404)->assertJsonPath('code', 'DATA_REQUEST_NOT_FOUND');

        $created = $this->requests()->create($this->admin, [
            'request_type' => 'subject_correct',
            'subject_ref' => 'u1',
            'applicant' => 'alice',
        ]);
        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$created['id'].'/process', ['action' => 'bogus'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['errors' => ['action']]);
        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$created['id'].'/process', ['action' => 'complete'])
            ->assertStatus(409)->assertJsonPath('code', 'DATA_REQUEST_INVALID_TRANSITION');
    }

    public function test_cross_tenant_access_returns_404_and_audits_denial(): void
    {
        $otherTenant = $this->makeTenant();
        [$otherAdmin] = $this->makeUserWithRole($otherTenant, 'system_admin');
        $created = $this->requests()->create($otherAdmin, [
            'request_type' => 'tenant_delete',
            'subject_ref' => 'other-tenant-data',
            'applicant' => 'bob',
        ]);

        $this->asUser($this->admin)->getJson('/api/v1/data-requests/'.$created['id'])
            ->assertStatus(404)->assertJsonPath('code', 'DATA_REQUEST_NOT_FOUND');
        $this->asUser($this->admin)->postJson('/api/v1/data-requests/'.$created['id'].'/process', ['action' => 'start'])
            ->assertStatus(404)->assertJsonPath('code', 'DATA_REQUEST_NOT_FOUND');
        $this->asUser($this->admin)->getJson('/api/v1/data-requests')
            ->assertOk()->assertJsonPath('data.pagination.total', 0);

        $denied = OperationLog::query()->where('object_type', 'data_request')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->action === 'data_request.read'
            && $log->reason === 'tenant_mismatch'
            && $log->tenant_id === $this->tenant->id
            && $log->actor_id === $this->admin->id));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->action === 'data_request.start'
            && $log->reason === 'tenant_mismatch'
            && $log->tenant_id === $this->tenant->id
            && $log->actor_id === $this->admin->id));
        $this->assertSame('pending', DataRequest::query()->findOrFail($created['id'])->status);
    }

    private function requests(): DataRequestService
    {
        return $this->app->make(DataRequestService::class);
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('data-request-api-test')->plainTextToken);
    }
}
