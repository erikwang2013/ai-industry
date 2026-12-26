<?php

namespace App\Domain\Tenancy;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Domain\Llm\LlmConfigService;
use App\Domain\Pack\PackInstallSupport;
use App\Domain\Pack\PackManifestHydrator;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INIT4 tenant pack parameters: validates and writes timezone, coding prefix
 * overrides, attachment limits, notification channels, retention, LLM
 * redaction and approval routes through B14 tenant scope. LLM provider config
 * is delegated to LlmConfigService so API keys stay encrypted and masked.
 */
final class TenantPackParamsService
{
    private const ALLOWED_KEYS = [
        'timezone', 'config', 'coding_prefixes', 'attachment', 'notification_channels',
        'retention', 'llm_redaction', 'approvers', 'approval_routes', 'pack_id',
    ];

    private const ATTACHMENT_KEYS = ['max_mb', 'max_count', 'allowed_extensions'];

    public function __construct(
        private readonly ConfigService $config,
        private readonly LlmConfigService $llm,
        private readonly PackInstallSupport $support,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function update(SysTenant $tenant, array $input, int $actorId): array
    {
        $unknown = array_values(array_diff(array_keys($input), self::ALLOWED_KEYS));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'payload' => ['Unknown parameter(s): '.implode(', ', $unknown).'.'],
            ]);
        }

        $tenantId = $tenant->id;
        $packId = is_string($input['pack_id'] ?? null) && trim($input['pack_id']) !== ''
            ? trim($input['pack_id'])
            : null;
        $timezone = is_string($input['timezone'] ?? null) && trim($input['timezone']) !== ''
            ? trim($input['timezone'])
            : null;
        $writes = [];
        $llmInput = [];

        if (array_key_exists('config', $input)) {
            $config = $input['config'];

            if (! is_array($config) || ($config !== [] && array_is_list($config))) {
                throw ValidationException::withMessages(['config' => ['config must be an object mapping keys to values.']]);
            }

            foreach ($config as $key => $value) {
                if (! is_string($key) || trim($key) === '') {
                    throw ValidationException::withMessages(['config' => ['config keys must be non-empty strings.']]);
                }

                if ($key === 'llm.providers') {
                    $llmInput['providers'] = $value;

                    continue;
                }

                if ($key === 'llm.default_provider') {
                    $llmInput['default_provider'] = $value;

                    continue;
                }

                $this->validateConfigValue($key, $value, "config.{$key}");
                $writes[$key] = $value;
            }
        }

        if (array_key_exists('coding_prefixes', $input)) {
            $prefixes = $this->assertMap($input['coding_prefixes'], 'coding_prefixes');
            $manifest = null;

            foreach ($prefixes as $rawKey => $prefix) {
                $key = (string) $rawKey;

                if (str_starts_with($key, 'coding.')) {
                    $key = substr($key, 7);
                }

                if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) !== 1) {
                    throw ValidationException::withMessages([
                        "coding_prefixes.{$rawKey}" => ['Coding rule key must match ^[a-z][a-z0-9_]{0,63}$.'],
                    ]);
                }

                if (! is_string($prefix)) {
                    throw ValidationException::withMessages([
                        "coding_prefixes.{$rawKey}" => ['Prefix must be a string.'],
                    ]);
                }

                $configKey = 'coding.'.$key;
                $rule = $this->config->get($tenantId, $configKey, $packId);

                if (! is_array($rule) && $packId !== null) {
                    $manifest ??= PackManifestHydrator::hydrate($this->support->resolvePack($packId, null));

                    foreach ($manifest->codingRules() as $candidate) {
                        if (($candidate['key'] ?? null) === $key) {
                            $rule = $candidate;
                            break;
                        }
                    }
                }

                if (! is_array($rule)) {
                    throw ValidationException::withMessages([
                        "coding_prefixes.{$rawKey}" => ["No existing coding rule [{$key}]; pass pack_id or configure the full rule under config."],
                    ]);
                }

                /** @var array<string, mixed> $rule */
                $rule['prefix'] = $prefix;
                $this->validateConfigValue($configKey, $rule, "coding_prefixes.{$rawKey}");
                $writes[$configKey] = $rule;
            }
        }

        if (array_key_exists('attachment', $input)) {
            $attachment = $this->assertMap($input['attachment'], 'attachment');

            foreach ($attachment as $field => $value) {
                $field = (string) $field;

                if (! in_array($field, self::ATTACHMENT_KEYS, true)) {
                    throw ValidationException::withMessages([
                        "attachment.{$field}" => ['Unknown attachment parameter; allowed: '.implode(', ', self::ATTACHMENT_KEYS).'.'],
                    ]);
                }

                $key = 'attachment.'.$field;
                $this->validateConfigValue($key, $value, "attachment.{$field}");
                $writes[$key] = $value;
            }
        }

        if (array_key_exists('notification_channels', $input)) {
            $this->validateConfigValue('notification.channels', $input['notification_channels'], 'notification_channels');
            $writes['notification.channels'] = $input['notification_channels'];
        }

        if (array_key_exists('retention', $input)) {
            $retention = $this->assertMap($input['retention'], 'retention');

            foreach ($retention as $name => $days) {
                $name = (string) $name;

                if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                    throw ValidationException::withMessages([
                        "retention.{$name}" => ['Retention key must match ^[a-z][a-z0-9_]*$.'],
                    ]);
                }

                $suffix = str_ends_with($name, '_days') ? $name : $name.'_days';
                $key = 'retention.'.$suffix;
                $this->validateConfigValue($key, $days, "retention.{$name}");
                $writes[$key] = $days;
            }
        }

        if (array_key_exists('llm_redaction', $input)) {
            $this->validateConfigValue('llm.redaction', $input['llm_redaction'], 'llm_redaction');
            $writes['llm.redaction'] = $input['llm_redaction'];
        }

        if (array_key_exists('approvers', $input)) {
            $approvers = $input['approvers'];

            if (is_string($approvers)) {
                $approvers = [$approvers];
            }

            if (! is_array($approvers) || ! array_is_list($approvers) || $approvers === []) {
                throw ValidationException::withMessages([
                    'approvers' => ['approvers must be a non-empty list of approver references.'],
                ]);
            }

            $existing = $this->config->get($tenantId, 'approval.route.default', $packId);
            $route = is_array($existing) ? $existing : [];
            $routes = is_array($route['routes'] ?? null) ? $route['routes'] : [];
            $updated = false;

            foreach ($routes as $index => $entry) {
                if (is_array($entry) && ($entry['default'] ?? false) === true) {
                    $entry['approvers'] = $approvers;
                    $routes[$index] = $entry;
                    $updated = true;
                    break;
                }
            }

            if (! $updated) {
                $routes[] = ['default' => true, 'approvers' => $approvers];
            }

            $route['routes'] = $routes;
            $this->validateConfigValue('approval.route.default', $route, 'approvers');
            $writes['approval.route.default'] = $route;
        }

        if (array_key_exists('approval_routes', $input)) {
            $approvalRoutes = $this->assertMap($input['approval_routes'], 'approval_routes');

            foreach ($approvalRoutes as $name => $route) {
                $name = (string) $name;

                if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $name) !== 1) {
                    throw ValidationException::withMessages([
                        "approval_routes.{$name}" => ['Approval route key must match ^[a-z][a-z0-9_]{0,63}$.'],
                    ]);
                }

                $key = 'approval.route.'.$name;
                $this->validateConfigValue($key, $route, "approval_routes.{$name}");
                $writes[$key] = $route;
            }
        }

        if ($timezone === null && $writes === [] && $llmInput === []) {
            throw ValidationException::withMessages(['payload' => ['At least one parameter is required.']]);
        }

        $applied = [];

        if ($timezone !== null) {
            $applied[] = 'timezone';
        }

        foreach (array_keys($writes) as $key) {
            $applied[] = $key;
        }

        if (array_key_exists('providers', $llmInput)) {
            $applied[] = 'llm.providers';
        }

        if (array_key_exists('default_provider', $llmInput)) {
            $applied[] = 'llm.default_provider';
        }

        $effective = DB::transaction(function () use ($tenantId, $tenant, $timezone, $writes, $llmInput, $actorId, $applied): array {
            if ($timezone !== null) {
                $tenant->timezone = $timezone;
                $tenant->save();
            }

            foreach ($writes as $key => $value) {
                $this->config->set($tenantId, ConfigService::SCOPE_TENANT, null, $key, $value, $actorId, 'Tenant pack params');
            }

            if ($llmInput !== []) {
                $this->llm->saveConfig($tenantId, $llmInput, $actorId);
            }

            $tenant->refresh();
            $summary = $this->effectiveSummary($tenantId, $tenant);
            $overrides = ['tenant_id' => $tenantId];

            if ($actorId > 0) {
                $overrides['actor_type'] = 'human';
                $overrides['actor_id'] = $actorId;
            }

            $this->logger->log(
                action: 'tenant.pack_params',
                objectType: 'sys_tenant',
                objectId: (string) $tenantId,
                before: null,
                after: [
                    'tenant_id' => $tenantId,
                    'timezone' => $tenant->timezone,
                    'applied' => $applied,
                ],
                overrides: $overrides,
            );

            return $summary;
        });

        $tenant->refresh();

        return [
            'tenant' => [
                'id' => $tenant->id,
                'tenant_code' => $tenant->tenant_code,
                'name' => $tenant->name,
                'status' => $tenant->status,
                'timezone' => $tenant->timezone,
                'locale' => $tenant->locale,
            ],
            'applied' => $applied,
            'effective' => $effective,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function effectiveSummary(int $tenantId, ?SysTenant $tenant = null): array
    {
        $tenant ??= SysTenant::query()->find($tenantId);
        $llm = $this->llm->getConfig($tenantId);
        $rows = SysConfig::query()
            ->where('tenant_id', $tenantId)
            ->where('scope', ConfigService::SCOPE_TENANT)
            ->whereNull('pack_id')
            ->orderBy('config_key')
            ->get();

        $config = [];

        foreach ($rows as $row) {
            if ($row->config_key === 'llm.providers') {
                $config[$row->config_key] = $llm['providers'];

                continue;
            }

            if ($row->config_key === 'llm.default_provider') {
                $config[$row->config_key] = $llm['default_provider'];

                continue;
            }

            $config[$row->config_key] = $row->value_json;
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->first();
        $packId = $binding?->pack_id;
        $codingRules = [];

        foreach ($config as $key => $value) {
            if (str_starts_with($key, 'coding.')) {
                $codingRules[substr($key, 7)] = $value;
            }
        }

        if (is_string($packId) && $packId !== '') {
            $packRows = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->where('scope', ConfigService::SCOPE_PACK)
                ->where('pack_id', $packId)
                ->where('config_key', 'like', 'coding.%')
                ->orderBy('config_key')
                ->get();

            foreach ($packRows as $row) {
                $ruleKey = substr($row->config_key, 7);

                if (array_key_exists($ruleKey, $codingRules)) {
                    continue;
                }

                $rule = $this->config->get($tenantId, $row->config_key, $packId);
                $codingRules[$ruleKey] = $rule;

                if ($rule !== null) {
                    $config[$row->config_key] = $rule;
                }
            }
        }

        ksort($codingRules);
        $codingPrefixes = [];

        foreach ($codingRules as $ruleKey => $rule) {
            $codingPrefixes[$ruleKey] = is_array($rule) && is_string($rule['prefix'] ?? null) ? $rule['prefix'] : null;
        }

        $retention = [];
        $approvalRoutes = [];

        foreach ($config as $key => $value) {
            if (str_starts_with($key, 'retention.')) {
                $retention[substr($key, 10)] = $value;
            }

            if (str_starts_with($key, 'approval.route.')) {
                $approvalRoutes[substr($key, 15)] = $value;
            }
        }

        ksort($retention);
        ksort($approvalRoutes);

        return [
            'pack_id' => $packId,
            'timezone' => $tenant instanceof SysTenant ? $tenant->timezone : (string) config('app.timezone'),
            'locale' => $tenant?->locale,
            'config' => $config,
            'llm' => $llm,
            'coding_prefixes' => $codingPrefixes,
            'coding_rules' => $codingRules,
            'attachment' => [
                'max_mb' => $config['attachment.max_mb'] ?? 20,
                'max_count' => $config['attachment.max_count'] ?? null,
                'allowed_extensions' => $config['attachment.allowed_extensions'] ?? null,
            ],
            'retention' => $retention,
            'approval_routes' => $approvalRoutes,
            'notification_channels' => $config['notification.channels'] ?? null,
            'defaults' => [
                'attachment_max_mb' => $config['attachment.max_mb'] ?? 20,
                'scan_interval_min' => $config['threshold.scan_interval_min'] ?? 10,
            ],
        ];
    }

    private function validateConfigValue(string $key, mixed $value, string $field): void
    {
        try {
            $this->config->validate($key, $value);
        } catch (ConfigValidationException $exception) {
            throw ValidationException::withMessages([$field => [$exception->getMessage()]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function assertMap(mixed $value, string $field): array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw ValidationException::withMessages([$field => ["{$field} must be an object mapping keys to values."]]);
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
