<?php

namespace App\Domain\Config;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\IdentityResolver;
use App\Domain\Audit\OperationLogger;
use App\Models\SysConfig;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * B14 system configuration: validated tenant/pack scoped reads and versioned
 * writes (tenant scope wins over pack scope; effective_at gates visibility).
 * Every write writes a B12 audit row in the same transaction.
 */
class ConfigService
{
    public const SCOPE_TENANT = 'tenant';

    public const SCOPE_PACK = 'pack';

    private const PACK_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly AuditContext $auditContext,
        private readonly IdentityResolver $identity,
        private readonly ConfigValidator $validator,
    ) {}

    /**
     * Effective value: tenant scope first, then matching pack scope, else default.
     */
    public function get(int $tenantId, string $key, ?string $packId = null, mixed $default = null): mixed
    {
        $record = $this->find($tenantId, $key, $packId);

        return $record === null ? $default : $record->value_json;
    }

    /**
     * Effective record (tenant scope first, then matching pack scope), gated by effective_at.
     */
    public function find(int $tenantId, string $key, ?string $packId = null): ?SysConfig
    {
        $tenantRecord = $this->effectiveQuery()
            ->where('tenant_id', $tenantId)
            ->where('config_key', $key)
            ->where('scope', self::SCOPE_TENANT)
            ->whereNull('pack_id')
            ->first();

        if ($tenantRecord !== null) {
            return $tenantRecord;
        }

        if ($packId === null || $packId === '') {
            return null;
        }

        return $this->effectiveQuery()
            ->where('tenant_id', $tenantId)
            ->where('config_key', $key)
            ->where('scope', self::SCOPE_PACK)
            ->where('pack_id', $packId)
            ->first();
    }

    /**
     * Upsert a config row keyed by (tenant_id, scope, coalesce(pack_id,''), config_key),
     * increment version on update and write a B12 audit row in the same transaction.
     *
     * @throws ConfigValidationException
     * @throws QueryException
     */
    public function set(
        int $tenantId,
        string $scope,
        ?string $packId,
        string $key,
        mixed $value,
        ?int $updatedBy = null,
        ?string $description = null,
        CarbonInterface|string|null $effectiveAt = null,
    ): SysConfig {
        if (! in_array($scope, [self::SCOPE_TENANT, self::SCOPE_PACK], true)) {
            throw new ConfigValidationException("Config scope [{$scope}] must be tenant or pack.");
        }

        if ($scope === self::SCOPE_TENANT) {
            if ($packId !== null && $packId !== '') {
                throw new ConfigValidationException('Tenant-scope config must not set pack_id.');
            }

            $packId = null;
        } elseif ($packId === null || preg_match(self::PACK_ID_PATTERN, $packId) !== 1) {
            throw new ConfigValidationException('Pack-scope config requires a valid pack_id (max 32 safe chars).');
        }

        if ($description !== null && mb_strlen($description) > 255) {
            throw new ConfigValidationException('Config description must not exceed 255 characters.');
        }

        $effective = $this->normalizeEffectiveAt($effectiveAt);
        $this->validate($key, $value);
        $actorId = $this->resolveUpdatedBy($updatedBy);

        return DB::transaction(function () use ($tenantId, $scope, $packId, $key, $value, $description, $effective, $updatedBy, $actorId): SysConfig {
            $existing = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->where('scope', $scope)
                ->where('config_key', $key)
                ->whereRaw("coalesce(pack_id, '') = ?", [$packId ?? ''])
                ->lockForUpdate()
                ->first();

            $before = $existing === null ? null : $this->snapshot($existing);

            $row = $existing ?? new SysConfig;
            $row->fill([
                'tenant_id' => $tenantId,
                'scope' => $scope,
                'pack_id' => $packId,
                'config_key' => $key,
                'value_json' => $value,
                'description' => $description,
                'version' => $existing === null ? 1 : $existing->version + 1,
                'effective_at' => $effective,
                'updated_by' => $actorId,
            ]);
            $row->save();

            $overrides = ['tenant_id' => $tenantId];

            if ($scope === self::SCOPE_PACK) {
                $overrides['pack_id'] = $packId;
            }

            if ($updatedBy !== null) {
                $overrides['actor_id'] = $updatedBy;
            }

            $this->logger->log(
                action: 'config.set',
                objectType: 'sys_config',
                objectId: (string) $row->id,
                before: $before,
                after: $this->snapshot($row),
                overrides: $overrides,
            );

            return $row;
        });
    }

    /**
     * Validate a config value for the category implied by the key prefix.
     *
     * @throws ConfigValidationException
     */
    public function validate(string $key, mixed $value): void
    {
        $this->validator->validate($key, $value);
    }

    /**
     * @return Builder<SysConfig>
     */
    private function effectiveQuery(): Builder
    {
        return SysConfig::query()->where(function (Builder $query): void {
            $query->whereNull('effective_at')->orWhere('effective_at', '<=', now());
        });
    }

    private function normalizeEffectiveAt(CarbonInterface|string|null $effectiveAt): ?CarbonInterface
    {
        if ($effectiveAt === null || $effectiveAt instanceof CarbonInterface) {
            return $effectiveAt;
        }

        if (trim($effectiveAt) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($effectiveAt);
        } catch (Throwable) {
            throw new ConfigValidationException("Invalid effective_at [{$effectiveAt}].");
        }
    }

    private function resolveUpdatedBy(?int $updatedBy): int
    {
        if ($updatedBy !== null) {
            return $updatedBy;
        }

        if ($this->auditContext->hasExplicitActor() && $this->auditContext->actorId() !== null) {
            return $this->auditContext->actorId();
        }

        $user = $this->identity->user();

        if ($user !== null) {
            return $this->identity->actorId($user) ?? 0;
        }

        return $this->auditContext->actorId() ?? 0;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(SysConfig $row): array
    {
        return [
            'id' => $row->id,
            'tenant_id' => $row->tenant_id,
            'scope' => $row->scope,
            'pack_id' => $row->pack_id,
            'config_key' => $row->config_key,
            'value_json' => $row->value_json,
            'description' => $row->description,
            'version' => $row->version,
            'effective_at' => $row->effective_at?->toIso8601String(),
            'updated_by' => $row->updated_by,
        ];
    }
}
