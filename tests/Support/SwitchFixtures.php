<?php

namespace Tests\Support;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\DataRequest\DataRequestService;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\PackSwitchService;
use App\Models\DataRequest;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\Storage;

trait SwitchFixtures
{
    use PackUpgradeFixtures;

    protected function cleanupSwitchFixtures(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        Storage::disk('local')->deleteDirectory('archives');
        Storage::disk('local')->deleteDirectory('pack-snapshots');
    }

    protected function publishTextFixture(): PackRegistry
    {
        return $this->app->make(PackPublisher::class)
            ->publish(base_path('tests/Fixtures/packs/text'), '1.0.0')
            ->registry;
    }

    protected function switchOwnerUser(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_TENANT_OWNER,
        ]);

        return $user;
    }

    protected function fullSwitchToText(
        SysTenant $tenant,
        SysUser $requester,
        SysUser $owner,
        SysUser $approver,
        ?string $idempotencyKey = null,
    ): PackOperationRecord {
        if (! PackRegistry::query()->where('pack_id', 'TEXT')->where('status', 'published')->exists()) {
            $this->publishTextFixture();
        }

        $switches = $this->app->make(PackSwitchService::class);
        $key = $idempotencyKey ?? 'switch-'.bin2hex(random_bytes(5));
        $created = $switches->create((int) $tenant->id, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => $key,
            'reason' => 'fixture switch to TEXT',
        ], (int) $requester->id);
        $opId = (int) $created['record']->id;

        $switches->impact((int) $tenant->id, $opId, (int) $requester->id);
        $switches->approve($owner, (int) $tenant->id, $opId, 'owner approved');
        $switches->approve($approver, (int) $tenant->id, $opId, 'platform approved');
        $switches->freeze((int) $tenant->id, $opId, (int) $requester->id);
        $switches->snapshot((int) $tenant->id, $opId, (int) $requester->id);
        $switches->archive((int) $tenant->id, $opId, (int) $requester->id);
        $switches->install((int) $tenant->id, $opId, (int) $requester->id);
        $switches->activate((int) $tenant->id, $opId, (int) $requester->id);

        return PackOperationRecord::query()->findOrFail($opId);
    }

    protected function archivedBinding(SysTenant $tenant): TenantPackBinding
    {
        return TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->where('binding_status', 'archived')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    protected function backdateArchive(TenantPackBinding $binding, int $days = 200): TenantPackBinding
    {
        $archivedAt = now()->subDays($days);
        $config = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
        $daysConfig = is_int($config['archive_retention_days'] ?? null) ? $config['archive_retention_days'] : 180;
        $config['archive_expires_at'] = $archivedAt->copy()->addDays($daysConfig)->toIso8601String();
        $binding->archived_at = $archivedAt;
        $binding->config_snapshot = $config;
        $binding->save();

        return $binding->refresh();
    }

    protected function createCompletedRetentionRequest(
        SysTenant $tenant,
        string $archive,
        SysUser $applicant,
        SysUser $approver,
        ?SysUser $processor = null,
        string $subjectRef = '',
    ): DataRequest {
        $service = $this->app->make(DataRequestService::class);
        $created = $service->create($applicant, [
            'request_type' => 'retention_cleanup',
            'subject_ref' => $subjectRef !== '' ? $subjectRef : 'retention:archive:'.$archive,
            'applicant' => $applicant->username,
            'approver_id' => (int) $approver->id,
            'note' => 'Archive retention cleanup request',
        ]);
        $id = (int) $created['id'];
        $service->process($applicant, $id, ['action' => 'start', 'note' => 'starting cleanup review']);
        $service->process($processor ?? $approver, $id, [
            'action' => 'complete',
            'result' => 'Approved for archive retention cleanup',
        ]);

        return DataRequest::query()->findOrFail($id);
    }
}
