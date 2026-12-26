<?php

namespace App\Domain\Pack;

use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Models\PackRegistry;
use App\Models\SysConfig;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Read-only drift inspection extending PackHealthChecker: compares schema,
 * assets, definitions, roles, dictionaries, B14 config and effective overrides
 * against the installed baseline and classifies each drift by severity and
 * whether pack:repair may safely restore it.
 *
 * @phpstan-type DriftEntry array{
 *     section: string,
 *     severity: string,
 *     message: string,
 *     repairable: bool,
 *     action: string,
 *     target?: array<string, mixed>
 * }
 */
final class PackDriftService
{
    private const CONFIG_PREFIXES = ['coding.', 'approval.route.', 'threshold.', 'attachment.', 'retention.', 'notification.'];

    public function __construct(
        private readonly PackHealthChecker $health,
        private readonly ConfigService $configs,
        private readonly TenantOverrideService $overrides,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function check(int $tenantId): array
    {
        $health = $this->health->check($tenantId);
        $drifts = [];

        foreach ($health['errors'] as $error) {
            $drifts[] = $this->classify((string) $error);
        }

        $binding = TenantPackBinding::query()->where('tenant_id', $tenantId)->orderByDesc('id')->first();
        $manifest = null;
        $registry = null;

        if ($binding instanceof TenantPackBinding) {
            $registry = PackRegistry::query()
                ->where('pack_id', $binding->pack_id)
                ->where('version', $binding->pack_version)
                ->first();
            if ($registry instanceof PackRegistry) {
                try {
                    $manifest = PackManifestHydrator::hydrate($registry);
                } catch (Throwable $error) {
                    $drifts[] = [
                        'section' => 'manifest',
                        'severity' => 'critical',
                        'message' => (string) $this->paths->redact($error->getMessage()),
                        'repairable' => false,
                        'action' => 'manual_review',
                    ];
                }
            }
        }

        if ($binding instanceof TenantPackBinding && $manifest instanceof PackManifest) {
            $drifts = array_merge($drifts, $this->configDrifts($tenantId, $binding, $manifest));
            $drifts = array_merge($drifts, $this->overrideDrifts($tenantId, $binding, $manifest));
        }

        $extraChecks = [
            [
                'name' => 'config_validation',
                'ok' => ! $this->hasSection($drifts, 'config_validation'),
            ],
            [
                'name' => 'overrides',
                'ok' => ! $this->hasSection($drifts, 'overrides'),
            ],
        ];
        $checks = array_merge($health['checks'], $extraChecks);
        $critical = false;
        foreach ($drifts as $drift) {
            if ($drift['severity'] === 'critical') {
                $critical = true;
                break;
            }
        }
        $ok = $health['ok'] === true && $drifts === [];

        return [
            'ok' => $ok,
            'tenant_id' => $tenantId,
            'pack_id' => $binding?->pack_id,
            'pack_version' => $binding?->pack_version,
            'binding_status' => $binding?->binding_status,
            'severity' => $critical ? 'critical' : ($drifts === [] ? 'ok' : 'warning'),
            'checks' => $checks,
            'drifts' => $drifts,
            'checked_at' => Carbon::now()->toIso8601String(),
        ];
    }

    /**
     * @return DriftEntry
     */
    private function classify(string $raw): array
    {
        $message = (string) $this->paths->redact($raw);
        $section = 'internal';
        if (preg_match('/^\[([a-z_]+)\]\s*(.*)$/s', $message, $matches) === 1) {
            $section = $matches[1];
            $message = $matches[2];
        }

        $entry = static function (string $severity, bool $repairable, string $action, array $target = []) use ($section, $message): array {
            $out = [
                'section' => $section,
                'severity' => $severity,
                'message' => $message,
                'repairable' => $repairable,
                'action' => $action,
            ];
            if ($target !== []) {
                $out['target'] = $target;
            }

            return $out;
        };

        if (str_starts_with($message, 'Asset [') && str_contains($message, 'checksum mismatch')) {
            return $entry('warning', true, 'restore_metadata');
        }

        if ($section === 'indexes') {
            if (preg_match('/^Missing index \[([^\]]+)\] on table \[([^\]]+)\]/', $message, $m) === 1) {
                return $entry('warning', true, 'recreate_index', ['name' => $m[1], 'table' => $m[2]]);
            }
            if (preg_match('/^Index \[([^\]]+)\] on table \[([^\]]+)\] has a uniqueness mismatch/', $message, $m) === 1) {
                return $entry('warning', true, 'recreate_index', ['name' => $m[1], 'table' => $m[2], 'unique_mismatch' => true]);
            }

            return $entry('critical', false, 'manual_review');
        }

        if ($section === 'constraints') {
            if (preg_match('/^Missing constraint \[([^\]]+)\] on table \[([^\]]+)\]/', $message, $m) === 1) {
                return $entry('warning', true, 'recreate_constraint', ['name' => $m[1], 'table' => $m[2]]);
            }

            return $entry('critical', false, 'manual_review');
        }

        if (in_array($section, ['roles', 'definitions', 'dictionaries'], true)) {
            if ($section === 'roles' && str_contains($message, 'is not owned by pack')) {
                return $entry('warning', false, 'manual_review');
            }

            return $entry('warning', true, 'restore_metadata');
        }

        if ($section === 'config') {
            if (str_starts_with($message, 'Coding rule [')) {
                return $entry('warning', true, 'restore_metadata');
            }

            return $entry('warning', false, 'manual_review');
        }

        if (in_array($section, ['tenant', 'binding', 'manifest', 'schema', 'tables', 'columns', 'internal'], true)) {
            if (in_array($section, ['binding', 'manifest'], true)
                && (str_contains($message, 'missing manifest_checksum') || str_contains($message, 'Binding manifest checksum does not match'))) {
                return $entry('warning', true, 'restore_metadata');
            }

            return $entry('critical', false, 'manual_review');
        }

        return $entry('critical', false, 'manual_review');
    }

    /**
     * @return list<DriftEntry>
     */
    private function configDrifts(int $tenantId, TenantPackBinding $binding, PackManifest $manifest): array
    {
        $drifts = [];
        $rows = SysConfig::query()
            ->where('tenant_id', $tenantId)
            ->where(function ($query): void {
                foreach (self::CONFIG_PREFIXES as $index => $prefix) {
                    if ($index === 0) {
                        $query->where('config_key', 'like', $prefix.'%');
                    } else {
                        $query->orWhere('config_key', 'like', $prefix.'%');
                    }
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            try {
                $this->configs->validate((string) $row->config_key, $row->value_json);
            } catch (ConfigValidationException $error) {
                $drifts[] = [
                    'section' => 'config_validation',
                    'severity' => 'warning',
                    'message' => (string) $this->paths->redact("Config [{$row->config_key}] failed validation: {$error->getMessage()}"),
                    'repairable' => false,
                    'action' => 'manual_config_review',
                ];
            }
        }

        foreach ($manifest->codingRules() as $rule) {
            $key = is_string($rule['key'] ?? null) ? $rule['key'] : '';
            if ($key === '') {
                continue;
            }
            $row = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->where('scope', ConfigService::SCOPE_PACK)
                ->where('pack_id', $binding->pack_id)
                ->where('config_key', 'coding.'.$key)
                ->first();
            if (! $row instanceof SysConfig) {
                continue;
            }
            $value = $row->value_json;
            if (PackManifest::checksumFor($value) !== PackManifest::checksumFor($rule)) {
                $drifts[] = [
                    'section' => 'config',
                    'severity' => 'warning',
                    'message' => "Coding rule [coding.{$key}] differs from the manifest baseline.",
                    'repairable' => true,
                    'action' => 'restore_metadata',
                ];
            }
        }

        return $drifts;
    }

    /**
     * @return list<DriftEntry>
     */
    private function overrideDrifts(int $tenantId, TenantPackBinding $binding, PackManifest $manifest): array
    {
        $drifts = [];
        foreach ($this->overrides->incompatibleOverrides($tenantId, $binding->pack_id, $manifest, ['effective']) as $problem) {
            $drifts[] = [
                'section' => 'overrides',
                'severity' => 'warning',
                'message' => "Effective override [{$problem['id']}] [{$problem['override_type']}:{$problem['target_ref']}] is incompatible with the installed manifest: {$problem['reason']}",
                'repairable' => false,
                'action' => 'manual_override_review',
            ];
        }

        return $drifts;
    }

    /**
     * @param  list<DriftEntry>  $drifts
     */
    private function hasSection(array $drifts, string $section): bool
    {
        foreach ($drifts as $drift) {
            if ($drift['section'] === $section) {
                return true;
            }
        }

        return false;
    }
}
