<?php

namespace App\Domain\Pack;

use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use Composer\Semver\Semver;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared helpers for pack preview/install: published-pack lookup, platform
 * compatibility conflicts, preview report payload and idempotency resolution.
 *
 * @phpstan-type PreviewReport array{
 *     pack: array{pack_id: string, version: string, checksum: string},
 *     compatible: bool,
 *     conflicts: list<string>,
 *     ddl: array{schema: string, tables: list<array{name: string, columns: int, indexes: int, unique: int}>, estimated_duration_ms: int},
 *     resources: array{roles: int, forms: int, automations: int, agents: int, dashboards: int, dictionaries: int, seed_rows: int},
 *     defaults: array{timezone: string, attachment_max_mb: int, scan_interval_min: int},
 *     fallbacks: list<mixed>,
 *     rollback_plan: list<string>
 * }
 */
final class PackInstallSupport
{
    public const ACTIVE_BINDING_STATUSES = ['installing', 'active', 'frozen', 'switching'];

    public function resolvePack(string $packId, ?string $version): PackRegistry
    {
        $query = PackRegistry::query()
            ->where('pack_id', $packId)
            ->where('status', 'published');

        if ($version !== null && $version !== '') {
            $query->where('version', $version);
        }

        $row = $query->orderByDesc('published_at')->orderByDesc('id')->first();

        if ($row === null) {
            $label = $version !== null && $version !== '' ? "{$packId} v{$version}" : $packId;
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "Published pack [{$label}] was not found.",
                404,
            );
        }

        return $row;
    }

    /**
     * @return list<string>
     */
    public function compatibilityConflicts(PackManifest $manifest, PackRegistry $row): array
    {
        $conflicts = [];
        $configuredCore = config('app.core_version', '1.0.0');
        $coreVersion = is_string($configuredCore) && $configuredCore !== '' ? $configuredCore : '1.0.0';

        try {
            if (! Semver::satisfies($coreVersion, $row->core_version_range)) {
                $conflicts[] = "Core version [{$coreVersion}] does not satisfy pack requirement [{$row->core_version_range}].";
            }
        } catch (Throwable $error) {
            $conflicts[] = "Pack core version range [{$row->core_version_range}] is invalid: {$error->getMessage()}";
        }

        $configuredSchemas = config('pack.schema_compat', []);
        $supportedSchemas = is_array($configuredSchemas)
            ? array_values(array_filter($configuredSchemas, 'is_string'))
            : [];

        if (! in_array($manifest->schemaCompat, $supportedSchemas, true)) {
            $conflicts[] = "Schema compatibility [{$manifest->schemaCompat}] is not supported (supported: ".implode(', ', $supportedSchemas).').';
        }

        $configuredCapabilities = config('pack.capabilities', []);
        $supportedCapabilities = is_array($configuredCapabilities)
            ? array_values(array_filter($configuredCapabilities, 'is_string'))
            : [];

        foreach ($manifest->capabilitiesRequired as $capability) {
            if (! in_array($capability, $supportedCapabilities, true)) {
                $conflicts[] = "Required capability [{$capability}] is not supported by this platform.";
            }
        }

        return $conflicts;
    }

    public function adminConnectionName(): ?string
    {
        $configured = config('database.schema_admin_connection');

        if (! is_string($configured) || $configured === '') {
            return null;
        }

        $default = config('database.default');

        return is_string($default) && $configured === $default ? null : $configured;
    }

    /**
     * @param  list<string>  $conflicts
     * @return PreviewReport
     */
    public function buildReport(
        SysTenant $tenant,
        PackManifest $manifest,
        DdlPlan $plan,
        int $estimatedDurationMs,
        array $conflicts,
    ): array {
        $counts = $manifest->counts;

        return [
            'pack' => [
                'pack_id' => $manifest->packId,
                'version' => $manifest->version,
                'checksum' => $manifest->manifestChecksum,
            ],
            'compatible' => $conflicts === [],
            'conflicts' => $conflicts,
            'ddl' => [
                'schema' => $plan->schema,
                'tables' => $plan->tables,
                'estimated_duration_ms' => $estimatedDurationMs,
            ],
            'resources' => [
                'roles' => $counts['roles'] ?? count($manifest->roles()),
                'forms' => $counts['forms'] ?? count($manifest->forms()),
                'automations' => $counts['automations'] ?? count($manifest->automations()),
                'agents' => $counts['agents'] ?? count($manifest->agents()),
                'dashboards' => $counts['dashboards'] ?? count($manifest->dashboards()),
                'dictionaries' => count($manifest->dictionaries()),
                'seed_rows' => 0,
            ],
            'defaults' => [
                'timezone' => $tenant->timezone,
                'attachment_max_mb' => 20,
                'scan_interval_min' => 10,
            ],
            'fallbacks' => [],
            'rollback_plan' => [
                'drop_schema:'.$plan->schema,
                'delete_pack_binding',
                'revoke_seed',
            ],
        ];
    }

    public function estimateDuration(int $statementCount): int
    {
        return max(50, $statementCount * 20);
    }

    public function assertIdempotencyKey(string $idempotencyKey): void
    {
        if (trim($idempotencyKey) === '' || strlen($idempotencyKey) > 128) {
            throw new PackInstallException(
                PackInstallException::IDEMPOTENCY_KEY_INVALID,
                'Idempotency key must be non-empty and at most 128 characters.',
                422,
            );
        }
    }

    public function resolveExisting(
        PackOperationRecord $existing,
        int $tenantId,
        string $packId,
        ?string $version,
    ): PackOperationRecord {
        $this->assertExistingMatches($existing, $tenantId, $packId, $version);

        if (in_array($existing->status, ['succeeded', 'failed', 'rolled_back', 'pending'], true)) {
            return $existing;
        }

        throw new PackInstallException(
            PackInstallException::IDEMPOTENCY_IN_PROGRESS,
            "Operation [{$existing->id}] with idempotency key [{$existing->idempotency_key}] is still [{$existing->status}].",
            409,
        );
    }

    public function assertExistingMatches(
        PackOperationRecord $existing,
        int $tenantId,
        string $packId,
        ?string $version,
    ): void {
        $versionMatches = $version === null || $version === '' || $existing->to_version === $version;

        if ($existing->op_type !== 'install'
            || $existing->tenant_id !== $tenantId
            || $existing->to_pack_id !== $packId
            || ! $versionMatches) {
            throw new PackInstallException(
                PackInstallException::IDEMPOTENCY_CONFLICT,
                "Idempotency key [{$existing->idempotency_key}] is already bound to another operation.",
                409,
            );
        }
    }

    public function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), '23505')
            || Str::contains($exception->getMessage(), 'duplicate key value violates unique constraint');
    }
}
