<?php

namespace Tests\Unit;

use App\Domain\Audit\AuditContext;
use Tests\TestCase;

class AuditContextTest extends TestCase
{
    public function test_defaults_and_reset_restore_documented_values(): void
    {
        $context = $this->app->make(AuditContext::class);

        $this->assertNull($context->requestId());
        $this->assertSame('system', $context->actorType());
        $this->assertNull($context->actorId());
        $this->assertSame('service', $context->terminal());
        $this->assertSame(0, $context->tenantId());
        $this->assertNull($context->packId());
        $this->assertNull($context->packVersion());
        $this->assertNull($context->ip());
        $this->assertNull($context->source());
        $this->assertFalse($context->hasExplicitActor());
        $this->assertFalse($context->hasExplicitTenantId());
        $this->assertFalse($context->hasExplicitPack());

        $context->setRequestId('req-1')
            ->setActor('ai_agent', null)
            ->setTerminal('api')
            ->setTenantId(9)
            ->setPack('MOLD', '1.2.0')
            ->setIp('10.0.0.5')
            ->setSource('queue');

        $this->assertSame('req-1', $context->requestId());
        $this->assertSame('ai_agent', $context->actorType());
        $this->assertNull($context->actorId());
        $this->assertSame('api', $context->terminal());
        $this->assertSame(9, $context->tenantId());
        $this->assertSame('MOLD', $context->packId());
        $this->assertSame('1.2.0', $context->packVersion());
        $this->assertSame('10.0.0.5', $context->ip());
        $this->assertSame('queue', $context->source());
        $this->assertTrue($context->hasExplicitActor());
        $this->assertTrue($context->hasExplicitTenantId());
        $this->assertTrue($context->hasExplicitPack());

        $context->reset();

        $this->assertNull($context->requestId());
        $this->assertSame('system', $context->actorType());
        $this->assertNull($context->actorId());
        $this->assertSame('service', $context->terminal());
        $this->assertSame(0, $context->tenantId());
        $this->assertNull($context->packId());
        $this->assertNull($context->packVersion());
        $this->assertNull($context->ip());
        $this->assertNull($context->source());
        $this->assertFalse($context->hasExplicitActor());
        $this->assertFalse($context->hasExplicitTenantId());
        $this->assertFalse($context->hasExplicitPack());
    }

    public function test_non_explicit_capture_stores_values_without_marking_caller_intent(): void
    {
        $context = $this->app->make(AuditContext::class);

        $context->setActor('human', 77, explicit: false)
            ->setTenantId(7, explicit: false)
            ->setPack('MOLD', '1.2.0', explicit: false);

        $this->assertSame('human', $context->actorType());
        $this->assertSame(77, $context->actorId());
        $this->assertSame(7, $context->tenantId());
        $this->assertSame('MOLD', $context->packId());
        $this->assertSame('1.2.0', $context->packVersion());
        $this->assertFalse($context->hasExplicitActor());
        $this->assertFalse($context->hasExplicitTenantId());
        $this->assertFalse($context->hasExplicitPack());
    }

    public function test_context_is_a_scoped_singleton(): void
    {
        $this->assertSame(
            $this->app->make(AuditContext::class),
            $this->app->make(AuditContext::class),
        );
    }
}
