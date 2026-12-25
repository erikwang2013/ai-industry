<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysOrg;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\SysUserRole;
use App\Models\TenantPackBinding;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CoreModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenant_org_user_and_role_models_round_trip(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $tenant->refresh();

        $this->assertGreaterThan(0, $tenant->id);
        $this->assertSame('provisioning', $tenant->status);
        $this->assertSame('Asia/Shanghai', $tenant->timezone);
        $this->assertSame('zh-CN', $tenant->locale);
        $this->assertInstanceOf(CarbonInterface::class, $tenant->created_at);
        $this->assertInstanceOf(CarbonInterface::class, $tenant->updated_at);
        $this->assertTrue($tenant->created_at->between(now()->subMinute(), now()->addMinute()));

        $parent = SysOrg::create([
            'tenant_id' => $tenant->id,
            'code' => 'HQ',
            'name' => 'Headquarters',
            'path' => '/',
            'status' => 'enabled',
        ]);
        $child = SysOrg::create([
            'tenant_id' => $tenant->id,
            'parent_id' => $parent->id,
            'code' => 'RND',
            'name' => 'R&D',
            'path' => "/{$parent->id}/",
            'sort' => 5,
            'status' => 'enabled',
        ]);
        $parent->refresh();
        $child->refresh();

        $this->assertSame(0, $parent->sort);
        $this->assertSame(5, $child->sort);
        $this->assertSame($parent->id, $child->parent->id);
        $this->assertSame([$child->id], $parent->children->pluck('id')->all());
        $this->assertSame($tenant->id, $parent->tenant->id);
        $this->assertSame(2, $tenant->orgs()->count());

        $user = SysUser::create([
            'tenant_id' => $tenant->id,
            'org_id' => $child->id,
            'username' => 'alice',
            'name' => 'Alice',
            'email' => 'alice@example.test',
            'platform_accounts' => ['dingtalk' => 'alice-dt', 'wecom' => 'alice-wc'],
            'password_hash' => '$2y$12$hash',
            'status' => 'active',
        ]);
        $user->refresh();

        $this->assertTrue($user->must_change_password);
        $this->assertSame(0, $user->failed_attempts);
        $this->assertNull($user->locked_until);
        $this->assertEquals(['dingtalk' => 'alice-dt', 'wecom' => 'alice-wc'], $user->platform_accounts);
        $this->assertArrayNotHasKey('password_hash', $user->toArray());
        $this->assertSame($tenant->id, $user->tenant->id);
        $this->assertSame($child->id, $user->org->id);
        $this->assertSame([$user->id], $tenant->users->pluck('id')->all());
        $this->assertSame([$user->id], $child->users->pluck('id')->all());

        $role = SysRole::create([
            'tenant_id' => $tenant->id,
            'role_code' => 'R1',
            'name' => 'Operator',
            'archetype' => 'operator',
            'permissions' => ['entities' => ['mold_project' => ['read', 'create']]],
            'data_scope' => ['type' => 'owner_or_org', 'owner_field' => 'pm_id'],
        ]);
        $role->refresh();

        $this->assertFalse($role->is_readonly);
        $this->assertTrue($role->enabled);
        $this->assertNull($role->dynamic_rules);
        $this->assertEquals(['entities' => ['mold_project' => ['read', 'create']]], $role->permissions);
        $this->assertEquals(['type' => 'owner_or_org', 'owner_field' => 'pm_id'], $role->data_scope);

        $user->roles()->attach($role->id, ['tenant_id' => $tenant->id]);
        $user->load('roles');
        $role->load('users');

        $this->assertSame('R1', $user->roles->first()->role_code);
        $this->assertSame('alice', $role->users->first()->username);

        $pivot = SysUserRole::where('user_id', $user->id)->where('role_id', $role->id)->first();
        $this->assertNotNull($pivot);
        $this->assertSame($tenant->id, $pivot->tenant_id);
    }

    public function test_pack_and_notification_models_round_trip(): void
    {
        $publishedAt = CarbonImmutable::parse('2026-01-02T03:04:05Z');

        $pack = PackRegistry::create([
            'pack_id' => 'MOLD',
            'version' => '1.0.0',
            'name' => 'Mold Pack',
            'core_version_range' => '>=1.0 <2.0',
            'manifest' => ['pack_id' => 'MOLD', 'entities' => []],
            'manifest_checksum' => str_repeat('a', 64),
            'status' => 'published',
            'counts' => ['tables' => 12, 'roles' => 5],
            'published_at' => $publishedAt,
        ]);
        $pack->refresh();

        $this->assertEquals(['pack_id' => 'MOLD', 'entities' => []], $pack->manifest);
        $this->assertEquals(['tables' => 12, 'roles' => 5], $pack->counts);
        $this->assertTrue($pack->published_at->equalTo($publishedAt));
        $rawPublishedAt = DB::table('core.pack_registry')->where('id', $pack->id)->value('published_at');
        $this->assertStringStartsWith('2026-01-02 03:04:05+00', $rawPublishedAt);

        $binding = TenantPackBinding::create([
            'tenant_id' => 1,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'binding_status' => 'active',
            'schema_name' => 'tenant_1',
            'config_snapshot' => ['manifest_checksum' => str_repeat('a', 64), 'override_version' => 1],
            'installed_at' => $publishedAt,
            'activated_at' => $publishedAt,
        ]);
        $binding->refresh();

        $this->assertEquals(['manifest_checksum' => str_repeat('a', 64), 'override_version' => 1], $binding->config_snapshot);
        $this->assertTrue($binding->installed_at->equalTo($publishedAt));
        $this->assertNull($binding->archived_at);

        $operation = PackOperationRecord::create([
            'tenant_id' => 1,
            'op_type' => 'install',
            'to_pack_id' => 'MOLD',
            'to_version' => '1.0.0',
            'status' => 'running',
            'preview_report' => ['conflicts' => [], 'ddl' => ['create table tenant_1.t1']],
            'migration_log' => [['step' => 1, 'status' => 'ok']],
            'requested_by' => 10,
            'idempotency_key' => 'install-mold-1',
            'started_at' => $publishedAt,
        ]);
        $operation->refresh();

        $this->assertEquals(['conflicts' => [], 'ddl' => ['create table tenant_1.t1']], $operation->preview_report);
        $this->assertEquals([['step' => 1, 'status' => 'ok']], $operation->migration_log);
        $this->assertTrue($operation->started_at->equalTo($publishedAt));
        $this->assertNull($operation->finished_at);
        $this->assertNull($operation->from_pack_id);

        $attachment = Attachment::create([
            'tenant_id' => 1,
            'business_type' => 'design_task',
            'business_id' => 42,
            'field_code' => 'drawing',
            'filename' => 'drawing.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 2048,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/random-key.pdf',
            'sha256' => str_repeat('b', 64),
            'sensitivity_level' => 'internal',
            'uploaded_by' => 10,
            'status' => 'active',
        ]);
        $attachment->refresh();

        $this->assertSame(2048, $attachment->size_bytes);
        $this->assertSame(1, $attachment->version);
        $this->assertFalse($attachment->watermark_flag);
        $this->assertInstanceOf(CarbonInterface::class, $attachment->created_at);
        $this->assertNull($attachment->deleted_at);

        $attachment->delete();
        $this->assertNotNull($attachment->fresh()->deleted_at);
        $this->assertNull(Attachment::find($attachment->id));
        $this->assertNotNull(Attachment::withTrashed()->find($attachment->id));

        $template = NotificationTemplate::create([
            'tenant_id' => 1,
            'template_code' => 'TASK_ASSIGNED',
            'pack_id' => 'MOLD',
            'channel' => 'inapp',
            'title_template' => 'Task {{task_no}} assigned',
            'body_template' => 'Hello {{name}}',
            'variables_schema' => ['task_no' => ['type' => 'string', 'required' => true]],
        ]);
        $template->refresh();

        $this->assertSame(1, $template->version);
        $this->assertTrue($template->enabled);
        $this->assertEquals(['task_no' => ['type' => 'string', 'required' => true]], $template->variables_schema);

        $scheduledAt = CarbonImmutable::parse('2026-02-03T04:05:06Z');
        $outbox = NotificationOutbox::create([
            'tenant_id' => 1,
            'rule_id' => 'A1',
            'dedupe_key' => 'A1:task:42:2026-02-03:assigned',
            'recipient_type' => 'user',
            'recipient_id' => 10,
            'channel' => 'inapp',
            'fallback_channel' => 'smtp',
            'template_code' => 'TASK_ASSIGNED',
            'payload' => ['task_no' => 'T-001', 'name' => 'Alice'],
            'status' => 'pending',
            'scheduled_at' => $scheduledAt,
        ]);
        $outbox->refresh();

        $this->assertSame(0, $outbox->retry_count);
        $this->assertEquals(['task_no' => 'T-001', 'name' => 'Alice'], $outbox->payload);
        $this->assertNull($outbox->receipt);
        $this->assertTrue($outbox->scheduled_at->equalTo($scheduledAt));

        $preference = NotificationPreference::create([
            'tenant_id' => 1,
            'user_id' => 10,
            'rule_node' => 'A1',
            'quiet_hours' => ['start' => '20:00', 'end' => '08:00'],
            'preferred_channel' => 'inapp',
        ]);
        $preference->refresh();

        $this->assertTrue($preference->subscribed);
        $this->assertEquals(['start' => '20:00', 'end' => '08:00'], $preference->quiet_hours);
        $this->assertNull($preference->mandatory_note);
    }

    public function test_unique_constraints_are_enforced(): void
    {
        $tenant = SysTenant::create(['tenant_code' => 't_001', 'name' => 'Acme']);
        $tenant2 = SysTenant::create(['tenant_code' => 't_002', 'name' => 'Beta']);

        $this->assertSqlState('23505', fn () => SysTenant::create(['tenant_code' => 't_001', 'name' => 'Dup']));

        SysOrg::create(['tenant_id' => $tenant->id, 'code' => 'HQ', 'name' => 'HQ', 'path' => '/', 'status' => 'enabled']);
        SysOrg::create(['tenant_id' => $tenant2->id, 'code' => 'HQ', 'name' => 'HQ', 'path' => '/', 'status' => 'enabled']);
        $this->assertSqlState('23505', fn () => SysOrg::create([
            'tenant_id' => $tenant->id, 'code' => 'HQ', 'name' => 'Dup', 'path' => '/', 'status' => 'enabled',
        ]));

        SysUser::create([
            'tenant_id' => $tenant->id, 'username' => 'alice', 'name' => 'Alice', 'password_hash' => 'h', 'status' => 'active',
        ]);
        SysUser::create([
            'tenant_id' => $tenant2->id, 'username' => 'alice', 'name' => 'Alice', 'password_hash' => 'h', 'status' => 'active',
        ]);
        $this->assertSqlState('23505', fn () => SysUser::create([
            'tenant_id' => $tenant->id, 'username' => 'alice', 'name' => 'Dup', 'password_hash' => 'h', 'status' => 'active',
        ]));

        $role = SysRole::create([
            'tenant_id' => $tenant->id, 'role_code' => 'R1', 'name' => 'Op', 'archetype' => 'operator',
            'permissions' => [], 'data_scope' => ['type' => 'all'],
        ]);
        $this->assertSqlState('23505', fn () => SysRole::create([
            'tenant_id' => $tenant->id, 'role_code' => 'R1', 'name' => 'Dup', 'archetype' => 'operator',
            'permissions' => [], 'data_scope' => ['type' => 'all'],
        ]));

        $pack = [
            'pack_id' => 'MOLD', 'version' => '1.0.0', 'name' => 'Mold', 'core_version_range' => '>=1.0',
            'manifest' => [], 'manifest_checksum' => 'sum', 'status' => 'draft', 'counts' => [],
        ];
        PackRegistry::create($pack);
        PackRegistry::create([...$pack, 'version' => '1.0.1']);
        $this->assertSqlState('23505', fn () => PackRegistry::create($pack));

        $operation = [
            'tenant_id' => $tenant->id, 'op_type' => 'install', 'to_pack_id' => 'MOLD', 'to_version' => '1.0.0',
            'status' => 'pending', 'requested_by' => 1, 'idempotency_key' => 'op-1',
        ];
        PackOperationRecord::create($operation);
        $this->assertSqlState('23505', fn () => PackOperationRecord::create($operation));

        $template = [
            'tenant_id' => $tenant->id, 'template_code' => 'T1', 'channel' => 'inapp',
            'title_template' => 't', 'body_template' => 'b', 'variables_schema' => [],
        ];
        NotificationTemplate::create($template);
        NotificationTemplate::create([...$template, 'channel' => 'smtp']);
        $this->assertSqlState('23505', fn () => NotificationTemplate::create($template));

        $outbox = [
            'tenant_id' => $tenant->id, 'rule_id' => 'A1', 'dedupe_key' => 'dedupe-1',
            'recipient_type' => 'user', 'recipient_id' => 1, 'channel' => 'inapp',
            'template_code' => 'T1', 'payload' => [], 'status' => 'pending',
        ];
        NotificationOutbox::create($outbox);
        $this->assertSqlState('23505', fn () => NotificationOutbox::create($outbox));

        $preference = [
            'tenant_id' => $tenant->id, 'user_id' => 1, 'rule_node' => 'A1',
        ];
        NotificationPreference::create($preference);
        NotificationPreference::create([...$preference, 'rule_node' => 'A2']);
        $this->assertSqlState('23505', fn () => NotificationPreference::create($preference));

        SysUserRole::create(['user_id' => 1, 'role_id' => $role->id, 'tenant_id' => $tenant->id]);
        $this->assertSqlState('23505', fn () => SysUserRole::create([
            'user_id' => 1, 'role_id' => $role->id, 'tenant_id' => $tenant->id,
        ]));
    }

    public function test_only_one_live_pack_binding_per_tenant_is_allowed(): void
    {
        $binding = fn (int $tenantId, string $status) => [
            'tenant_id' => $tenantId,
            'pack_id' => 'MOLD',
            'pack_version' => '1.0.0',
            'binding_status' => $status,
            'schema_name' => "tenant_{$tenantId}",
        ];

        TenantPackBinding::create($binding(1, 'active'));

        foreach (['installing', 'active', 'frozen', 'switching'] as $status) {
            $this->assertSqlState('23505', fn () => TenantPackBinding::create($binding(1, $status)));
        }

        TenantPackBinding::create($binding(2, 'active'));

        TenantPackBinding::where('tenant_id', 1)->update(['binding_status' => 'archived', 'archived_at' => now()]);
        TenantPackBinding::create($binding(1, 'active'));
        TenantPackBinding::create($binding(1, 'archived'));
        TenantPackBinding::create($binding(1, 'archived'));

        $this->assertSame(3, TenantPackBinding::where('tenant_id', 1)->where('binding_status', 'archived')->count());
        $this->assertSame(1, TenantPackBinding::where('tenant_id', 1)->where('binding_status', 'active')->count());
    }

    public function test_check_constraints_and_foreign_keys_are_enforced(): void
    {
        $this->assertSqlState('23514', fn () => SysTenant::create([
            'tenant_code' => 't_001', 'name' => 'Bad', 'status' => 'bogus',
        ]));

        $this->assertSqlState('23514', fn () => TenantPackBinding::create([
            'tenant_id' => 1, 'pack_id' => 'MOLD', 'pack_version' => '1.0.0',
            'binding_status' => 'bogus', 'schema_name' => 'tenant_1',
        ]));

        $this->assertSqlState('23514', fn () => NotificationOutbox::create([
            'tenant_id' => 1, 'rule_id' => 'A1', 'dedupe_key' => 'd1', 'recipient_type' => 'user',
            'recipient_id' => 1, 'channel' => 'inapp', 'template_code' => 'T1', 'payload' => [],
            'status' => 'pending', 'retry_count' => 6,
        ]));

        $this->assertSqlState('23514', fn () => Attachment::create([
            'tenant_id' => 1, 'business_type' => 'design_task', 'business_id' => 1,
            'filename' => 'f.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1,
            'storage_driver' => 'local', 'storage_path' => 'x', 'sha256' => 's',
            'sensitivity_level' => 'top-secret', 'uploaded_by' => 1, 'status' => 'active',
        ]));

        $this->assertSqlState('23503', fn () => SysOrg::create([
            'tenant_id' => 999, 'code' => 'HQ', 'name' => 'HQ', 'path' => '/', 'status' => 'enabled',
        ]));

        $this->assertSqlState('23503', fn () => SysUser::create([
            'tenant_id' => 1, 'org_id' => 999, 'username' => 'bob', 'name' => 'Bob',
            'password_hash' => 'h', 'status' => 'active',
        ]));
    }

    /**
     * Run a write inside a savepoint and assert its PostgreSQL SQLSTATE, keeping the test transaction usable.
     */
    private function assertSqlState(string $expected, Closure $write): void
    {
        try {
            DB::transaction(static function () use ($write): void {
                $write();
            });
        } catch (QueryException $exception) {
            $this->assertSame($expected, $exception->getCode(), $exception->getMessage());

            return;
        }

        $this->fail("Expected SQLSTATE {$expected}, but the statement succeeded.");
    }
}
