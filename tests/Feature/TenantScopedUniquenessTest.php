<?php

namespace Tests\Feature;

use App\Domain\Notification\NotificationSupport;
use App\Models\NotificationOutbox;
use App\Models\PackOperationRecord;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';

class TenantScopedUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_dedupe_key_is_tenant_scoped_and_unique_per_tenant(): void
    {
        $tenantA = RecordTestKit::createTenant();
        $tenantB = RecordTestKit::createTenant();

        $row = [
            'rule_id' => 'A1',
            'dedupe_key' => 'shared-dedupe',
            'recipient_type' => 'user',
            'recipient_id' => 7,
            'channel' => 'inapp',
            'template_code' => 'T1',
            'payload' => [],
            'status' => 'pending',
        ];

        NotificationOutbox::create($row + ['tenant_id' => $tenantA->id]);
        NotificationOutbox::create($row + ['tenant_id' => $tenantB->id]);

        $this->assertSame(2, NotificationOutbox::query()->where('dedupe_key', 'shared-dedupe')->count());

        try {
            NotificationOutbox::create($row + ['tenant_id' => $tenantA->id]);
            $this->fail('Expected duplicate (tenant_id, dedupe_key) to fail.');
        } catch (QueryException $exception) {
            $this->assertSame('23505', (string) $exception->getCode());
        }

        $this->assertNotSame(
            NotificationSupport::dedupeKey($tenantA->id, [], 'rule', '42', 'submitted', 'user-7'),
            NotificationSupport::dedupeKey($tenantB->id, [], 'rule', '42', 'submitted', 'user-7'),
        );
    }

    public function test_pack_operation_idempotency_key_is_unique_per_tenant(): void
    {
        $tenantA = RecordTestKit::createTenant();
        $tenantB = RecordTestKit::createTenant();

        $row = [
            'op_type' => 'install',
            'to_pack_id' => 'MOLD',
            'to_version' => '1.0.0',
            'status' => 'pending',
            'requested_by' => 0,
            'idempotency_key' => 'install-1',
        ];

        PackOperationRecord::create($row + ['tenant_id' => $tenantA->id]);
        PackOperationRecord::create($row + ['tenant_id' => $tenantB->id]);

        $this->assertSame(2, PackOperationRecord::query()->where('idempotency_key', 'install-1')->count());

        $this->expectException(QueryException::class);
        PackOperationRecord::create($row + ['tenant_id' => $tenantA->id]);
    }
}
