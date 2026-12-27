<?php

namespace Tests\Support;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Form\FormException;
use App\Domain\Pack\SqlNaming;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/**
 * Shared fixtures/helpers for FormServiceTest (demo pack manifest, form body,
 * tenant/users schema and cleanup).
 */
final class FormTestKit
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function createTenant(array $overrides = []): SysTenant
    {
        $suffix = bin2hex(random_bytes(4));

        return SysTenant::create(array_merge([
            'tenant_code' => 'T'.$suffix,
            'name' => 'Form Tenant '.$suffix,
            'status' => 'active',
            'timezone' => 'Asia/Shanghai',
            'locale' => 'zh-CN',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function createUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        $suffix = bin2hex(random_bytes(4));

        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'form_user_'.$suffix,
            'name' => 'Form User '.$suffix,
            'password_hash' => 'hash',
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
    }

    public static function assignRole(SysUser $user, SysRole $role): void
    {
        $user->roles()->attach($role->id, ['tenant_id' => $user->tenant_id]);
    }

    /**
     * @param  array<string, mixed>  $roleOverrides
     * @return array{0: SysUser, 1: SysRole}
     */
    public static function createUserWithRole(SysTenant $tenant, string $archetype, array $roleOverrides = []): array
    {
        $suffix = bin2hex(random_bytes(4));
        $role = SysRole::create(array_merge([
            'tenant_id' => $tenant->id,
            'role_code' => 'ROLE_'.strtoupper($archetype).'_'.$suffix,
            'name' => $archetype.' '.$suffix,
            'archetype' => $archetype,
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
        ], $roleOverrides));
        $user = self::createUser($tenant);
        self::assignRole($user, $role);

        return [$user, $role];
    }

    /**
     * @return list<array{0: string, 1: string, 2: int, 3: string}>
     */
    public static function dictionaryItems(): array
    {
        return [
            ['draft', '草稿', 10, 'enabled'],
            ['paused', '暂停', 15, 'enabled'],
            ['done', '完成', 20, 'enabled'],
            ['legacy', '旧状态', 30, 'disabled'],
        ];
    }

    /**
     * @param  list<int>  $tenantIds
     */
    public static function dropTenantSchemas(array $tenantIds): void
    {
        foreach ($tenantIds as $tenantId) {
            $schemas = ['tenant_'.$tenantId];
            $rows = DB::select('select nspname from pg_catalog.pg_namespace where nspname like ?', ['preview_'.$tenantId.'_%']);
            foreach ($rows as $row) {
                if (is_object($row) && is_string($row->nspname ?? null)) {
                    $schemas[] = $row->nspname;
                }
            }
            foreach (array_unique($schemas) as $schema) {
                try {
                    DB::statement('drop schema if exists "'.$schema.'" cascade');
                } catch (Throwable) {
                    // Best-effort cleanup; RefreshDatabase also rolls back test transactions.
                }
            }
        }
    }

    public static function createDemoTable(int $tenantId): void
    {
        $schema = 'tenant_'.$tenantId;
        DB::statement('create schema "'.$schema.'"');
        DB::statement('create table "'.$schema.'".'.SqlNaming::quote(SqlNaming::physicalTable('demo_item')).' (id bigserial primary key, tenant_id bigint not null, code varchar(12))');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function validInput(array $overrides = []): array
    {
        return array_merge([
            'code' => 'A-10', 'title' => '测试', 'qty' => 0, 'count' => 50, 'price' => '12.50',
            'active' => true, 'status' => 'draft', 'level' => 'low', 'mode' => 'fast', 'note' => '备注',
            'start_date' => '2026-01-10', 'end_date' => '2026-01-20',
            'plan_start' => '2026-02-01', 'plan_finish' => '2026-02-10',
            'owner_ref' => 5, 'parent_ref' => '6', 'file_id' => [1, 2], 'meta' => ['k' => 'v'],
            'closed_at' => '2026-05-01T10:20:30Z',
        ], $overrides);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function demoEntities(): array
    {
        return [[
            'key' => 'demo_item',
            'table_name' => 'demo_item',
            'fields' => [
                ['key' => 'code', 'type' => 'string', 'length' => 12, 'required' => true, 'unique' => true],
                ['key' => 'title', 'type' => 'string', 'length' => 10, 'required' => true, 'label' => '标题'],
                ['key' => 'qty', 'type' => 'integer', 'required' => true],
                ['key' => 'count', 'type' => 'integer'],
                ['key' => 'price', 'type' => 'decimal', 'precision' => 6, 'scale' => 2],
                ['key' => 'active', 'type' => 'boolean'],
                ['key' => 'status', 'type' => 'enum', 'dictionary' => 'DEMO.status', 'required' => true],
                ['key' => 'level', 'type' => 'enum', 'values' => ['low', 'normal', 'high']],
                ['key' => 'mode', 'type' => 'string', 'length' => 16],
                ['key' => 'reason', 'type' => 'string', 'length' => 20],
                ['key' => 'note', 'type' => 'text'],
                ['key' => 'start_date', 'type' => 'date'],
                ['key' => 'end_date', 'type' => 'date'],
                ['key' => 'plan_start', 'type' => 'date'],
                ['key' => 'plan_finish', 'type' => 'date'],
                ['key' => 'owner_ref', 'type' => 'reference', 'ref' => 'sys_user'],
                ['key' => 'parent_ref', 'type' => 'reference', 'ref' => 'demo_item'],
                ['key' => 'file_id', 'type' => 'attachment'],
                ['key' => 'meta', 'type' => 'json'],
                ['key' => 'total', 'type' => 'computed'],
                ['key' => 'secret', 'type' => 'string', 'length' => 16],
                ['key' => 'closed_at', 'type' => 'datetime'],
            ],
            'validations' => [
                ['rule' => 'price_non_negative', 'expr' => 'price >= 0'],
                ['rule' => 'plan_finish_gte_plan_start', 'expr' => 'plan_finish >= plan_start'],
            ],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    public static function demoForm(): array
    {
        return [
            'code' => 'F1', 'name' => 'Demo Form', 'entity' => 'demo_item', 'mode' => 'edit',
            'title_field' => 'title', 'layout' => ['columns' => 2], 'roles' => ['R1', 'R2'],
            'sections' => [
                ['key' => 'base', 'title' => '基本信息', 'fields' => [
                    'code', 'title', 'qty', 'count', 'price', 'active', 'status', 'level', 'mode', 'reason', 'note',
                    'start_date', 'end_date', 'plan_start', 'plan_finish', 'owner_ref', 'parent_ref', 'file_id', 'meta', 'closed_at',
                ]],
                ['key' => 'advanced', 'title' => '高级', 'fields' => ['total', 'secret', 'id']],
            ],
            'fields' => [
                'code' => ['rules' => 'regex:/^(A|B)-\d+$/|length:8'],
                'title' => ['rules' => ['max' => 5]],
                'count' => ['rules' => ['min:1', 'max:100']],
                'status' => ['component' => 'select', 'help' => '选择状态', 'rules' => 'dictionary_enabled'],
                'mode' => ['rules' => 'in:fast,slow|required_fields:count'],
                'reason' => [
                    'label' => '原因', 'required' => true,
                    'visible_when' => ['field' => 'status', 'op' => 'in', 'value' => ['paused', 'completed']],
                ],
                'secret' => ['roles' => ['R1']],
            ],
            'visible_when' => ['F1.note' => ['field' => 'active', 'op' => 'eq', 'value' => true]],
            'validations' => [['field' => 'end_date', 'rule' => 'date_order:start_date']],
            'actions' => [
                ['code' => 'submit', 'label' => '提交'],
                ['code' => 'save_draft'],
                ['code' => 'approve', 'type' => 'custom', 'permission' => 'form:F1:approve'],
            ],
            'on_submit' => 'automation:DESIGN',
            'submit_api' => 'POST /api/v1/demo',
        ];
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function invalidCases(): array
    {
        return [
            [['code' => 'C-1'], 'code', 'format is invalid'],
            [['code' => 'A-1234567'], 'code', 'at most 8 characters'],
            [['title' => '123456'], 'title', 'at most 5 characters'],
            [['title' => '12345678901'], 'title', 'at most 10 characters'],
            [['qty' => 'abc'], 'qty', 'must be an integer'],
            [['qty' => 2147483648], 'qty', 'out of integer range'],
            [['qty' => []], 'qty', 'required'],
            [['price' => '12345.67'], 'price', 'numeric(6,2)'],
            [['price' => '12.345'], 'price', 'numeric(6,2)'],
            [['price' => 'abc'], 'price', 'must be a number'],
            [['active' => 'yes'], 'active', 'must be a boolean'],
            [['start_date' => '2026-02-30'], 'start_date', 'valid date'],
            [['closed_at' => '2026-01-01T25:00:00Z'], 'closed_at', 'valid datetime'],
            [['owner_ref' => 0], 'owner_ref', 'valid reference'],
            [['parent_ref' => '-1'], 'parent_ref', 'valid reference'],
            [['file_id' => [0]], 'file_id', 'attachment id'],
            [['meta' => 'x'], 'meta', 'JSON object'],
            [['level' => 'urgent'], 'level', 'must be one of'],
            [['mode' => 'turbo'], 'mode', 'must be one of: fast, slow'],
            [['count' => 0], 'count', 'at least 1'],
            [['count' => 101], 'count', 'at most 100'],
            [['note' => []], 'note', 'must be text'],
        ];
    }

    /**
     * @return list<array{0: mixed, 1: bool}>
     */
    public static function conditionCases(): array
    {
        return [
            [['field' => 'status', 'op' => 'eq', 'value' => 'complete'], true],
            [['field' => 'count', 'op' => 'eq', 'value' => '10'], true],
            [['field' => 'status', 'operator' => 'ne', 'value' => 'draft'], true],
            [['field' => 'status', 'op' => 'in', 'value' => ['draft', 'complete']], true],
            [['field' => 'status', 'op' => 'not_in', 'value' => ['draft']], true],
            [['field' => 'count', 'op' => 'gt', 'value' => 9], true],
            [['field' => 'count', 'op' => 'gte', 'value' => 10], true],
            [['field' => 'count', 'op' => 'lt', 'value' => 11], true],
            [['field' => 'count', 'op' => 'lte', 'value' => 10], true],
            [['field' => 'tags', 'op' => 'contains', 'value' => 'b'], true],
            [['field' => 'desc', 'op' => 'contains', 'value' => 'world'], true],
            [['field' => 'empty', 'op' => 'is_null'], true],
            [['field' => 'status', 'op' => 'is_null'], false],
            [['field' => 'status', 'op' => 'is_not_null'], true],
            [['field' => 'kit.qty', 'op' => 'gte', 'value' => 3], true],
            [['field' => 'missing', 'op' => 'gt', 'value' => 0], false],
            [['all' => [['field' => 'status', 'op' => 'eq', 'value' => 'complete'], ['field' => 'count', 'op' => 'gt', 'value' => 5]]], true],
            [['any' => [['field' => 'status', 'op' => 'eq', 'value' => 'x'], ['field' => 'count', 'op' => 'eq', 'value' => 10]]], true],
            [['not' => ['field' => 'status', 'op' => 'eq', 'value' => 'x']], true],
            [[['field' => 'status', 'op' => 'eq', 'value' => 'complete'], ['field' => 'count', 'op' => 'lt', 'value' => 5]], false],
        ];
    }

    public static function expectFormError(TestCase $test, string $code, int $status, callable $callback): FormException
    {
        $caught = null;
        try {
            $callback();
        } catch (FormException $exception) {
            $caught = $exception;
        }
        if (! $caught instanceof FormException) {
            $test->fail("Expected FormException [{$code}] was not thrown.");
        }
        $test->assertSame([$code, $status], [$caught->errorCode, $caught->httpStatus]);

        return $caught;
    }

    public static function expectForbidden(TestCase $test, callable $callback): RbacAccessDeniedException
    {
        $caught = null;
        try {
            $callback();
        } catch (RbacAccessDeniedException $exception) {
            $caught = $exception;
        }
        if (! $caught instanceof RbacAccessDeniedException) {
            $test->fail('Expected RbacAccessDeniedException was not thrown.');
        }
        $test->assertSame(['FORBIDDEN', 403], [$caught->errorCode, $caught->httpStatus]);

        return $caught;
    }
}
