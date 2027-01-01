<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Flow\DomainEvent;
use App\Domain\Record\WriteContext;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class RecordServiceTestPermissionsTest extends RecordServiceTestCase
{
    public function test_user_without_entity_permission_is_denied_and_audited_for_all_writes(): void
    {
        [$user] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
        ]);
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-NOPERM', 'created_by' => (int) $user->id]);
        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-NOPERM', 'created_by' => (int) $user->id]);

        $this->expectRbacDenied('permission_missing', fn () => $this->service->create($user, 'demo_item', RecordTestKit::validData(['code' => 'C-DENY'])));
        $this->expectRbacDenied('permission_missing', fn () => $this->service->update($user, 'demo_item', $id, ['title' => '改'], 1));
        $this->expectRbacDenied('permission_missing', fn () => $this->service->action($user, 'mold_project', $moldId, 'start_progress', [], 1));
        $this->expectRbacDenied('permission_missing', fn () => $this->service->softDelete($user, 'demo_item', $id, '删', 1));

        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame('种子', DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->value('title'));
        $this->assertSame('designing', DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $moldId)->value('status'));
        $this->assertSame(0, OperationLog::query()->where('action', 'like', 'record.%')->count());

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderBy('id')->get();
        $this->assertCount(4, $denied);
        $this->assertSame(['permission_missing', 'permission_missing', 'permission_missing', 'permission_missing'], $denied->pluck('reason')->all());
        $this->assertSame([
            'entity:demo_item:create',
            'entity:demo_item:update',
            'entity:mold_project:transition',
            'entity:demo_item:delete',
        ], $denied->map(fn (OperationLog $log): mixed => $log->after_json['permission'] ?? null)->all());
        $this->assertSame(['demo_item', 'demo_item', 'mold_project', 'demo_item'], $denied->pluck('object_type')->all());

        foreach ($denied as $log) {
            $this->assertSame([(int) $user->id, 'human', $this->tenant->id], [$log->actor_id, $log->actor_type, $log->tenant_id]);
            $this->assertNull($log->object_id);
        }
    }

    public function test_operator_archetype_cannot_write_entities_even_with_explicit_grants(): void
    {
        [$operator] = RecordTestKit::createUserWithRole($this->tenant, 'operator', [
            'permissions' => ['entities' => ['demo_item' => ['*'], 'mold_project' => ['*']]],
            'data_scope' => ['type' => 'all'],
        ]);
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-OP', 'created_by' => (int) $operator->id]);
        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-OP', 'created_by' => (int) $operator->id]);

        $this->expectRbacDenied('operator_entry_restricted', fn () => $this->service->create($operator, 'demo_item', RecordTestKit::validData(['code' => 'C-OP2'])));
        $this->expectRbacDenied('operator_entry_restricted', fn () => $this->service->update($operator, 'demo_item', $id, ['title' => '改'], 1));
        $this->expectRbacDenied('operator_entry_restricted', fn () => $this->service->action($operator, 'mold_project', $moldId, 'start_progress', [], 1));
        $this->expectRbacDenied('operator_entry_restricted', fn () => $this->service->softDelete($operator, 'demo_item', $id, '删', 1));

        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame('种子', DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->value('title'));
        $this->assertSame('designing', DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $moldId)->value('status'));
        $this->assertSame(0, OperationLog::query()->where('action', 'like', 'record.%')->count());

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderBy('id')->get();
        $this->assertCount(4, $denied);
        $this->assertSame(array_fill(0, 4, 'operator_entry_restricted'), $denied->pluck('reason')->all());
        $this->assertSame(array_fill(0, 4, (int) $operator->id), $denied->pluck('actor_id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    public function test_entity_permissions_are_enforced_per_operation_verb(): void
    {
        [$creator] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['entities' => ['demo_item' => ['create']]],
            'data_scope' => ['type' => 'all'],
        ]);
        $created = $this->service->create($creator, 'demo_item', RecordTestKit::validData(['code' => 'C-VERB']));
        $id = $created['record']['id'];
        $this->assertSame((int) $creator->id, $created['record']['created_by']);

        $this->expectRbacDenied('permission_missing', fn () => $this->service->update($creator, 'demo_item', $id, ['title' => '改'], 1));
        $this->expectRbacDenied('permission_missing', fn () => $this->service->softDelete($creator, 'demo_item', $id, '删', 1));
        $this->expectRbacDenied('permission_missing', fn () => $this->service->action($creator, 'demo_item', $id, 'archive'));

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertSame(['测试', 1, 'active'], [$row->title, (int) $row->version, $row->record_status]);
        $this->assertSame(1, OperationLog::query()->where('action', 'record.create')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'like', 'record.%')->where('action', '!=', 'record.create')->count());

        [$editor] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['entities' => ['demo_item' => ['update']]],
            'data_scope' => ['type' => 'all'],
        ]);
        $this->expectRbacDenied('permission_missing', fn () => $this->service->create($editor, 'demo_item', RecordTestKit::validData(['code' => 'C-EDCREATE'])));

        $updated = $this->service->update($editor, 'demo_item', $id, ['title' => '编辑'], 1);
        $this->assertSame(['编辑', 2], [$updated['record']['title'], $updated['record']['version']]);
        $updateLog = OperationLog::query()->where('action', 'record.update')->sole();
        $this->assertSame((int) $editor->id, $updateLog->actor_id);
        $this->assertSame('编辑', $updateLog->after_json['title']);
    }

    public function test_data_scope_self_allows_own_records_and_denies_others(): void
    {
        [$limited] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'permissions' => ['entities' => ['demo_item' => ['*'], 'mold_project' => ['*']]],
            'data_scope' => ['type' => 'self'],
        ]);
        $ownId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-OWN', 'title' => '自己的', 'created_by' => (int) $limited->id]);
        $own = $this->service->update($limited, 'demo_item', $ownId, ['title' => '更新自己的'], 1);
        $this->assertSame(['更新自己的', 2], [$own['record']['title'], $own['record']['version']]);

        $otherId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-OTHER', 'title' => '别人的', 'created_by' => (int) $this->user->id]);
        $otherMoldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-SCOPE', 'created_by' => (int) $this->user->id]);

        $this->expectRbacDenied('record_out_of_scope', fn () => $this->service->update($limited, 'demo_item', $otherId, ['title' => '越权'], 1));
        $this->expectRbacDenied('record_out_of_scope', fn () => $this->service->softDelete($limited, 'demo_item', $otherId, '越权删除', 1));
        $this->expectRbacDenied('record_out_of_scope', fn () => $this->service->action($limited, 'mold_project', $otherMoldId, 'start_progress', [], 1));

        $otherRow = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $otherId)->first();
        $this->assertSame(['别人的', 1, 'active'], [$otherRow->title, (int) $otherRow->version, $otherRow->record_status]);
        $moldRow = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $otherMoldId)->first();
        $this->assertSame(['designing', 1], [$moldRow->status, (int) $moldRow->version]);
        $this->assertSame(1, OperationLog::query()->where('action', 'record.update')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'record.delete')->count());
        $this->assertSame(0, OperationLog::query()->where('action', 'transition')->count());

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderBy('id')->get();
        $this->assertCount(3, $denied);
        $this->assertSame(array_fill(0, 3, 'record_out_of_scope'), $denied->pluck('reason')->all());
        $this->assertSame([
            'entity:demo_item:update',
            'entity:demo_item:delete',
            'entity:mold_project:transition',
        ], $denied->map(fn (OperationLog $log): mixed => $log->after_json['permission'] ?? null)->all());
        $this->assertSame(
            [(string) $otherId, (string) $otherId, (string) $otherMoldId],
            $denied->pluck('object_id')->all(),
        );
        foreach ($denied as $log) {
            $this->assertSame((int) $limited->id, $log->actor_id);
            $this->assertSame((string) $log->object_id, (string) ($log->after_json['record_id'] ?? ''));
        }
    }

    public function test_system_write_context_bypasses_rbac_and_records_system_actor(): void
    {
        Event::fake([DomainEvent::class]);
        $ctx = WriteContext::system($this->tenant->id, 'automation', 99);

        $created = $this->service->create($ctx, 'demo_item', RecordTestKit::validData(['code' => 'C-SYS', 'title' => '系统创建']));
        $id = $created['record']['id'];
        $this->assertSame([99, 99], [$created['record']['created_by'], $created['record']['updated_by']]);
        $this->assertSame(1, $created['record']['version']);

        $updated = $this->service->update($ctx, 'demo_item', $id, ['title' => '系统更新'], 1);
        $this->assertSame(['系统更新', 2, 99], [$updated['record']['title'], $updated['record']['version'], $updated['record']['updated_by']]);

        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-SYS']);
        $transition = $this->service->action($ctx, 'mold_project', $moldId, 'start_progress', [], 1);
        $this->assertSame(['in_progress', 2], [$transition['record']['status'], $transition['record']['version']]);

        $deleted = $this->service->softDelete($ctx, 'demo_item', $id, '系统清理', 2);
        $this->assertSame(['cancelled', 3], [$deleted['record']['record_status'], $deleted['record']['version']]);

        $createLog = OperationLog::query()->where('action', 'record.create')->sole();
        $this->assertSame(['automation', 99, $this->tenant->id, 'DEMO', '1.0.0'], [$createLog->actor_type, $createLog->actor_id, $createLog->tenant_id, $createLog->pack_id, $createLog->pack_version]);
        $this->assertSame(99, $createLog->after_json['created_by']);

        $updateLog = OperationLog::query()->where('action', 'record.update')->sole();
        $this->assertSame(['automation', 99, '系统创建', '系统更新'], [$updateLog->actor_type, $updateLog->actor_id, $updateLog->before_json['title'], $updateLog->after_json['title']]);

        $deleteLog = OperationLog::query()->where('action', 'record.delete')->sole();
        $this->assertSame(['automation', 99, 'cancelled', '系统清理'], [$deleteLog->actor_type, $deleteLog->actor_id, $deleteLog->after_json['record_status'], $deleteLog->reason]);

        $transitionLog = OperationLog::query()->where('action', 'transition')->where('result', 'success')->sole();
        $this->assertSame(['designing', 'in_progress', 2], [$transitionLog->before_json['status'], $transitionLog->after_json['status'], $transitionLog->after_json['version']]);
        $this->assertSame(0, OperationLog::query()->where('action', 'access')->count());

        Event::assertDispatchedTimes(DomainEvent::class, 4);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.created'
            && $event->record['id'] === $id
            && $event->context['actor_type'] === 'automation'
            && $event->context['actor_id'] === 99
            && $event->context['tenant_id'] === $this->tenant->id);
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.updated'
            && $event->before['title'] === '系统创建'
            && $event->after['title'] === '系统更新'
            && $event->context['actor_type'] === 'automation');
        Event::assertDispatched(DomainEvent::class, fn (DomainEvent $event): bool => $event->name() === 'demo_item.deleted'
            && $event->context['actor_type'] === 'automation'
            && $event->context['actor_id'] === 99);
    }

    public function test_system_write_context_defaults_to_system_actor_and_validates_actor_type(): void
    {
        $ctx = WriteContext::system($this->tenant->id);
        $created = $this->service->create($ctx, 'demo_item', RecordTestKit::validData(['code' => 'C-SYSDEF']));

        $this->assertNull($created['record']['created_by']);
        $log = OperationLog::query()->where('action', 'record.create')->sole();
        $this->assertSame(['system', null, $this->tenant->id], [$log->actor_type, $log->actor_id, $log->tenant_id]);

        foreach (['human', 'robot'] as $actorType) {
            try {
                WriteContext::system($this->tenant->id, $actorType, 1);
                $this->fail("Expected InvalidArgumentException for actor type [{$actorType}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_system_context_rejects_invalid_tenants_bad_entities_and_missing_pack_bindings(): void
    {
        $system = WriteContext::system($this->tenant->id);

        $this->expectRecordError('TENANT_NOT_FOUND', 404, fn () => $this->service->create(WriteContext::system(0), 'demo_item', RecordTestKit::validData()));
        $this->expectRecordError('TENANT_NOT_FOUND', 404, fn () => $this->service->create(WriteContext::system(99999999), 'demo_item', RecordTestKit::validData()));
        $this->expectRecordError('ENTITY_NOT_FOUND', 404, fn () => $this->service->create($system, 'no_such_entity', RecordTestKit::validData()));
        $this->expectRecordError('ENTITY_INVALID', 422, fn () => $this->service->create($system, 'demo_item; drop table core.sys_tenant', RecordTestKit::validData()));
        $this->expectRecordError('ENTITY_INVALID', 422, fn () => $this->service->create($system, 'Demo-Item', RecordTestKit::validData()));
        $idError = $this->expectRecordError('VALIDATION_FAILED', 422, fn () => $this->service->action($system, 'mold_project', -1, 'start_progress'));
        $this->assertArrayHasKey('id', $idError->errors);

        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(1, SysTenant::query()->where('id', $this->tenant->id)->count());

        $noPack = RecordTestKit::createTenant();
        $this->tenantIds[] = $noPack->id;
        $this->expectRecordError('PACK_BINDING_MISSING', 422, fn () => $this->service->create(WriteContext::system($noPack->id), 'demo_item', RecordTestKit::validData()));

        $frozen = RecordTestKit::createTenant(['status' => 'frozen']);
        $this->tenantIds[] = $frozen->id;
        $this->expectRecordError('TENANT_FROZEN', 423, fn () => $this->service->create(WriteContext::system($frozen->id), 'demo_item', RecordTestKit::validData()));

        $terminated = RecordTestKit::createTenant(['status' => 'terminated']);
        $this->tenantIds[] = $terminated->id;
        $this->expectRecordError('TENANT_TERMINATED', 403, fn () => $this->service->create(WriteContext::system($terminated->id), 'demo_item', RecordTestKit::validData()));

        $inactive = RecordTestKit::createTenant(['status' => 'provisioning']);
        $this->tenantIds[] = $inactive->id;
        $this->expectRecordError('TENANT_INACTIVE', 403, fn () => $this->service->create(WriteContext::system($inactive->id), 'demo_item', RecordTestKit::validData()));
    }

    public function test_manifest_injection_in_table_name_or_field_name_is_rejected_before_queries(): void
    {
        $tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = $tenant->id;
        PackRegistry::create([
            'pack_id' => 'INJ',
            'version' => '1.0.0',
            'name' => 'Injection Pack',
            'core_version_range' => '>=1.0.0 <2.0.0',
            'manifest' => ['files' => ['entities' => ['entities' => [
                ['key' => 'bad_table', 'table_name' => 'demo_item; drop table core.sys_tenant', 'fields' => [['key' => 'name', 'type' => 'string']]],
                ['key' => 'bad_field', 'table_name' => 'demo_item', 'fields' => [['key' => 'name; drop table x', 'type' => 'string']]],
            ]]]],
            'manifest_checksum' => str_repeat('b', 64),
            'status' => 'published',
            'counts' => [],
            'published_at' => now(),
        ]);
        TenantPackBinding::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'INJ',
            'pack_version' => '1.0.0',
            'binding_status' => 'active',
            'schema_name' => 'tenant_'.$tenant->id,
            'installed_at' => now(),
            'activated_at' => now(),
        ]);
        $ctx = WriteContext::system($tenant->id);

        $this->expectRecordError('ENTITY_INVALID', 422, fn () => $this->service->create($ctx, 'bad_table', ['name' => 'x']));
        $this->expectRecordError('ENTITY_INVALID', 422, fn () => $this->service->create($ctx, 'bad_field', ['name' => 'x']));
        $this->assertSame(1, SysTenant::query()->where('id', $tenant->id)->count());
    }

    public function test_cross_tenant_records_are_not_found_and_remain_untouched(): void
    {
        $otherTenant = $this->createSecondTenant();
        $otherUser = RecordTestKit::createEntityAdmin($otherTenant);
        $otherDemo = $this->service->create($otherUser, 'demo_item', RecordTestKit::validData(['code' => 'C-OTHER', 'title' => '别家']))['record'];
        $otherMold = $this->service->create($otherUser, 'mold_project', [
            'mold_no' => 'M-OTHER',
            'name' => '别家模具',
            'status' => 'designing',
            'amount' => '100.00',
            'production_mode' => 'internal',
            'is_frozen' => false,
        ])['record'];

        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->update($this->user, 'demo_item', $otherDemo['id'], ['title' => '越权'], 1));
        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->softDelete($this->user, 'demo_item', $otherDemo['id'], '越权删除', 1));
        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->action($this->user, 'mold_project', $otherMold['id'], 'start_progress', [], 1));
        $this->expectRecordError('NOT_FOUND', 404, fn () => $this->service->update(WriteContext::system($this->tenant->id), 'demo_item', $otherDemo['id'], ['title' => '系统越权'], 1));

        $demoRow = DB::table('tenant_'.$otherTenant->id.'.demo_item')->where('id', $otherDemo['id'])->first();
        $this->assertSame(['别家', 1, 'active'], [$demoRow->title, (int) $demoRow->version, $demoRow->record_status]);
        $moldRow = DB::table('tenant_'.$otherTenant->id.'.mold_project')->where('id', $otherMold['id'])->first();
        $this->assertSame(['designing', 1], [$moldRow->status, (int) $moldRow->version]);
        $this->assertSame(0, OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'like', 'record.%')->count());
        $this->assertSame(0, OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'access')->count());
    }

    private function expectRbacDenied(string $reason, callable $callback): RbacAccessDeniedException
    {
        try {
            $callback();
        } catch (RbacAccessDeniedException $exception) {
            $this->assertSame(['FORBIDDEN', 403, $reason], [$exception->errorCode, $exception->httpStatus, $exception->reason]);

            return $exception;
        }

        $this->fail("Expected RbacAccessDeniedException [{$reason}] was not thrown.");
    }
}
