<?php

namespace Tests\Feature;

use App\Domain\Tenancy\Exceptions\TenantFrozenException;
use App\Domain\Tenancy\Exceptions\TenantNotFoundException;
use App\Domain\Tenancy\Exceptions\TenantNotResolvedException;
use App\Domain\Tenancy\Exceptions\TenantTerminatedException;
use App\Domain\Tenancy\TenantContext;
use App\Models\SysTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\AssertThrows;
use Tests\TestCase;

class TenantContextTest extends TestCase
{
    use AssertThrows, RefreshDatabase;

    private function makeTenant(string $status): SysTenant
    {
        return SysTenant::create([
            'tenant_code' => 't_'.Str::lower(Str::random(8)),
            'name' => 'Tenant '.$status,
            'status' => $status,
        ]);
    }

    public function test_defaults_clear_required_accessor_and_scoped_singleton(): void
    {
        $context = $this->app->make(TenantContext::class);

        $this->assertNull($context->tenantId());
        $this->assertNull($context->tenant());
        $this->assertSame($context, $this->app->make(TenantContext::class));

        $unresolved = $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $context->requireTenantId());
        $this->assertSame('TENANT_NOT_RESOLVED', TenantNotResolvedException::ERROR_CODE);
        $this->assertStringContainsString('No tenant context', $unresolved->getMessage());

        $tenant = $this->makeTenant('active');
        $returned = $context->set($tenant->id);

        $this->assertSame($tenant->id, $returned->id);
        $this->assertSame($tenant->id, $context->tenantId());
        $this->assertSame($tenant->id, $context->requireTenantId());
        $this->assertSame($returned, $context->tenant());

        $context->clear();

        $this->assertNull($context->tenantId());
        $this->assertNull($context->tenant());
    }

    public function test_set_rejects_non_positive_missing_and_terminated_tenants(): void
    {
        $context = $this->app->make(TenantContext::class);

        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $context->set(0));
        $this->assertThrowsAndReturn(InvalidArgumentException::class, fn () => $context->set(-3));

        $missing = $this->assertThrowsAndReturn(TenantNotFoundException::class, fn () => $context->set(999999));
        $this->assertInstanceOf(TenantNotFoundException::class, $missing);
        $this->assertSame(999999, $missing->tenantId);
        $this->assertSame('TENANT_NOT_FOUND', TenantNotFoundException::ERROR_CODE);
        $this->assertNull($context->tenantId());

        $terminated = $this->makeTenant('terminated');
        $exception = $this->assertThrowsAndReturn(TenantTerminatedException::class, fn () => $context->set($terminated->id));
        $this->assertInstanceOf(TenantTerminatedException::class, $exception);
        $this->assertSame($terminated->id, $exception->tenantId);
        $this->assertSame('TENANT_TERMINATED', TenantTerminatedException::ERROR_CODE);
        $this->assertSame(403, TenantTerminatedException::HTTP_STATUS);
        $this->assertNull($context->tenantId());
    }

    public function test_frozen_tenant_resolves_read_only_and_rejects_writes(): void
    {
        $frozen = $this->makeTenant('frozen');
        $context = $this->app->make(TenantContext::class);

        $context->set($frozen->id);
        $context->assertNotTerminated();
        $this->assertSame($frozen->id, $context->tenantId());

        $exception = $this->assertThrowsAndReturn(TenantFrozenException::class, fn () => $context->assertWritable());
        $this->assertInstanceOf(TenantFrozenException::class, $exception);
        $this->assertSame($frozen->id, $exception->tenantId);
        $this->assertSame('TENANT_FROZEN', TenantFrozenException::ERROR_CODE);
        $this->assertSame(423, TenantFrozenException::HTTP_STATUS);
    }

    public function test_assert_helpers_reject_terminated_status_and_unresolved_context(): void
    {
        $context = $this->app->make(TenantContext::class);
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $context->assertNotTerminated());
        $this->assertThrowsAndReturn(TenantNotResolvedException::class, fn () => $context->assertWritable());

        $tenant = $this->makeTenant('active');
        $context->set($tenant->id);
        $context->assertNotTerminated();
        $context->assertWritable();

        $cached = $context->tenant();
        $this->assertNotNull($cached);
        $cached->setAttribute('status', 'terminated');

        $this->assertThrowsAndReturn(TenantTerminatedException::class, fn () => $context->assertNotTerminated());
        $this->assertThrowsAndReturn(TenantTerminatedException::class, fn () => $context->assertWritable());
    }

    public function test_run_scopes_nested_tenants_mirrors_shared_context_and_restores(): void
    {
        $first = $this->makeTenant('active');
        $second = $this->makeTenant('active');
        $context = $this->app->make(TenantContext::class);
        $this->assertFalse(Context::has('tenant_id'));

        $result = $context->run($first->id, function () use ($context, $first, $second): string {
            $this->assertSame($first->id, $context->tenantId());
            $this->assertSame($first->id, $context->tenant()?->id);
            $this->assertSame($first->id, Context::get('tenant_id'));

            $inner = $context->run($second->id, function () use ($context, $second): string {
                $this->assertSame($second->id, $context->tenantId());
                $this->assertSame($second->id, Context::get('tenant_id'));

                return 'inner';
            });

            $this->assertSame('inner', $inner);
            $this->assertSame($first->id, $context->tenantId());
            $this->assertSame($first->id, $context->tenant()->id);
            $this->assertSame($first->id, Context::get('tenant_id'));

            return 'outer';
        });

        $this->assertSame('outer', $result);
        $this->assertNull($context->tenantId());
        $this->assertNull($context->tenant());
        $this->assertFalse(Context::has('tenant_id'));
    }

    public function test_run_restores_previous_state_when_callback_throws(): void
    {
        $previous = $this->makeTenant('active');
        $next = $this->makeTenant('active');
        $context = $this->app->make(TenantContext::class);
        $context->set($previous->id);
        Context::add('tenant_id', $previous->id);

        $exception = $this->assertThrowsAndReturn(RuntimeException::class, function () use ($context, $next): void {
            $context->run($next->id, function () use ($context, $next): void {
                $this->assertSame($next->id, $context->tenantId());
                $this->assertSame($next->id, Context::get('tenant_id'));

                throw new RuntimeException('job failed');
            });
        });

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertSame('job failed', $exception->getMessage());
        $this->assertSame($previous->id, $context->tenantId());
        $this->assertSame($previous->id, $context->tenant()?->id);
        $this->assertSame($previous->id, Context::get('tenant_id'));
    }

    public function test_run_rejects_terminated_tenant_without_clobbering_previous_context(): void
    {
        $previous = $this->makeTenant('active');
        $terminated = $this->makeTenant('terminated');
        $context = $this->app->make(TenantContext::class);
        $context->set($previous->id);
        Context::add('tenant_id', $previous->id);

        $exception = $this->assertThrowsAndReturn(
            TenantTerminatedException::class,
            fn () => $context->run($terminated->id, fn () => 'never'),
        );

        $this->assertInstanceOf(TenantTerminatedException::class, $exception);
        $this->assertSame($terminated->id, $exception->tenantId);
        $this->assertSame($previous->id, $context->tenantId());
        $this->assertSame($previous->id, Context::get('tenant_id'));
    }
}
