<?php

namespace App\Domain\Pack;

use App\Models\PackOperationRecord;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared state/report/audit helpers for the controlled pack switch state
 * machine. Switch progress lives in B6 preview_report (context per stage) and
 * migration_log (ordered step entries); approvals live in B11.
 */
final class PackSwitchSupport
{
    public const OP_TYPE = 'switch';

    public const ROLE_TENANT_OWNER = 'tenant_owner';

    public const ROLE_PLATFORM_ADMIN = 'platform_admin';

    public const ROLES = [self::ROLE_TENANT_OWNER, self::ROLE_PLATFORM_ADMIN];

    /**
     * @throws PackInstallException
     */
    public function findOperation(int $tenantId, int $opId): PackOperationRecord
    {
        $record = $opId > 0
            ? PackOperationRecord::query()
                ->where('id', $opId)
                ->where('tenant_id', $tenantId)
                ->where('op_type', self::OP_TYPE)
                ->first()
            : null;

        if (! $record instanceof PackOperationRecord) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Pack switch operation [{$opId}] was not found.",
                404,
            );
        }

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    public function report(PackOperationRecord $record): array
    {
        return is_array($record->preview_report) ? $record->preview_report : [];
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    public function patchReport(PackOperationRecord $record, array $patch): void
    {
        $record->preview_report = array_replace($this->report($record), $patch);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    public function appendLog(
        PackOperationRecord $record,
        string $step,
        string $status,
        ?string $detail = null,
        array $extra = [],
    ): void {
        $log = is_array($record->migration_log) ? $record->migration_log : [];
        $entry = ['step' => $step, 'status' => $status, 'at' => now()->toIso8601String()];

        if ($detail !== null && $detail !== '') {
            $entry['detail'] = $detail;
        }

        $log[] = array_replace($entry, $extra);
        $record->migration_log = $log;
    }

    public function hasStep(PackOperationRecord $record, string $step): bool
    {
        $log = is_array($record->migration_log) ? $record->migration_log : [];

        foreach ($log as $entry) {
            if (is_array($entry) && ($entry['step'] ?? null) === $step && ($entry['status'] ?? null) === 'succeeded') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function request(PackOperationRecord $record): array
    {
        $request = $this->report($record)['request'] ?? null;

        return is_array($request) ? $request : [];
    }

    public function originalBindingId(PackOperationRecord $record): ?int
    {
        $value = $this->request($record)['original_binding_id'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    public function originalTenantStatus(PackOperationRecord $record): string
    {
        $value = $this->request($record)['original_tenant_status'] ?? null;

        return is_string($value) && in_array($value, ['active', 'frozen'], true) ? $value : 'active';
    }

    public function originalBindingStatus(PackOperationRecord $record): string
    {
        $value = $this->request($record)['original_binding_status'] ?? null;

        return is_string($value) && in_array($value, ['active', 'frozen'], true) ? $value : 'active';
    }

    /**
     * @return array<string, mixed>
     */
    public function originalBindingConfig(PackOperationRecord $record): array
    {
        $value = $this->request($record)['original_binding_config_snapshot'] ?? null;

        return is_array($value) ? $value : [];
    }

    public function redact(PathRedactor $paths, string $message, int $limit = 1000): string
    {
        $redacted = (string) $paths->redact($message);

        return mb_substr($redacted, 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public function overrides(int $tenantId, ?string $packId, ?string $packVersion, ?int $actorId, array $extra = []): array
    {
        $overrides = ['tenant_id' => $tenantId];

        if ($packId !== null && $packId !== '') {
            $overrides['pack_id'] = $packId;
        }

        if ($packVersion !== null && $packVersion !== '') {
            $overrides['pack_version'] = $packVersion;
        }

        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        /** @var array<string, mixed> $merged */
        $merged = array_replace($overrides, $extra);

        return $merged;
    }

    public function requestId(): string
    {
        return (string) Str::uuid();
    }

    public function failure(Throwable $error, string $step, PathRedactor $paths, string $fallbackCode): PackInstallException
    {
        if ($error instanceof PackInstallException) {
            $message = $this->redact($paths, $error->getMessage());

            if ($message === $error->getMessage()) {
                return $error;
            }

            return new PackInstallException($error->errorCode, $message, $error->httpStatus, $error->issues, $error);
        }

        $raw = $error->getMessage() !== '' ? $error->getMessage() : $error::class;

        return new PackInstallException(
            $fallbackCode,
            $this->redact($paths, "Pack switch failed at [{$step}]: {$raw}"),
            500,
            [],
            $error,
        );
    }
}
