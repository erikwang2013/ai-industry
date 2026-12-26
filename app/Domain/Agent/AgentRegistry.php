<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\PackInstalledDefinition;

/**
 * Loads, validates and caches tenant agent definitions from
 * core.erik_pack_installed_definition (def_type=agent) and applies B14
 * overrides (agent.overrides / agent.versions). Every definition is validated
 * at the boundary: identifiers, triggers, QA roles, read entities, write
 * tool/field whitelists, limits, prompt and output schema.
 */
final class AgentRegistry
{
    public const CONFIG_KEY_OVERRIDES = 'agent.overrides';

    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    private const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    private const ROLE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    private const FORBIDDEN_WRITE_PATTERN = '/(^|_)(status|state|states|approval|approvals|approve|approved|approver|version|record_status|qty|quantity|quantities)(_|$)/';

    private const LIMIT_KEYS = ['max_tool_rounds', 'timeout_seconds', 'max_tokens', 'temperature'];

    /**
     * @var array<string, AgentDefinition>
     */
    private array $cache = [];

    /**
     * @var array<int, list<AgentDefinition>>
     */
    private array $listCache = [];

    public function __construct(
        private readonly PromptRegistry $prompts,
        private readonly ConfigService $config,
        private readonly OperationLogger $logger,
        private readonly EntitySchemaLoader $entities,
    ) {}

    /**
     * @throws AgentException
     */
    public function get(int $tenantId, string $code): AgentDefinition
    {
        if ($tenantId <= 0) {
            throw new AgentException('AGENT_NOT_FOUND', 'Agent not found.', 404);
        }

        if (preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new AgentException('AGENT_NOT_FOUND', 'Agent not found.', 404);
        }

        $key = $tenantId.':'.$code;

        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $row = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'agent')
            ->where('code', $code)
            ->first();

        if (! $row instanceof PackInstalledDefinition) {
            throw new AgentException('AGENT_NOT_FOUND', "Agent [{$code}] was not found.", 404);
        }

        return $this->cache[$key] = $this->definitionFromRow($row);
    }

    /**
     * @return list<AgentDefinition>
     */
    public function forTenant(int $tenantId): array
    {
        if ($tenantId <= 0) {
            return [];
        }

        if (isset($this->listCache[$tenantId])) {
            return $this->listCache[$tenantId];
        }

        $rows = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'agent')
            ->orderBy('code')
            ->get();

        $definitions = [];

        foreach ($rows as $row) {
            $definitions[] = $this->definitionFromRow($row);
            $this->cache[$tenantId.':'.$row->code] = $definitions[count($definitions) - 1];
        }

        return $this->listCache[$tenantId] = $definitions;
    }

    public function qaAgent(int $tenantId): ?AgentDefinition
    {
        foreach ($this->forTenant($tenantId) as $definition) {
            if ($definition->enabled && $definition->supportsTrigger('qa')) {
                return $definition;
            }
        }

        return null;
    }

    public function forget(int $tenantId, ?string $code = null): void
    {
        unset($this->listCache[$tenantId]);

        if ($code === null) {
            foreach (array_keys($this->cache) as $key) {
                if (str_starts_with($key, $tenantId.':')) {
                    unset($this->cache[$key]);
                }
            }

            return;
        }

        unset($this->cache[$tenantId.':'.$code]);
    }

    /**
     * @return array<string, mixed>
     */
    public function overridesForTenant(int $tenantId): array
    {
        $raw = $this->config->get($tenantId, self::CONFIG_KEY_OVERRIDES, null, []);

        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $code => $entry) {
            if (is_string($code) && is_array($entry) && ! array_is_list($entry)) {
                /** @var array<string, mixed> $entry */
                $result[$code] = $entry;
            }
        }

        return $result;
    }

    /**
     * Persist admin overrides (enabled / limits / params) into B14 and audit.
     *
     * @param  array<string, mixed>  $changes  keys: enabled, limits (array|null), params (array|null)
     */
    public function saveOverrides(int $tenantId, string $code, array $changes, ?int $actorId): AgentDefinition
    {
        $this->get($tenantId, $code);

        $all = $this->overridesForTenant($tenantId);
        $before = $all[$code] ?? [];
        $entry = $before;

        if (array_key_exists('enabled', $changes)) {
            if (! is_bool($changes['enabled'])) {
                throw new AgentException('AGENT_INVALID', 'enabled must be a boolean.');
            }

            $entry['enabled'] = $changes['enabled'];
        }

        if (array_key_exists('limits', $changes)) {
            if ($changes['limits'] === null) {
                unset($entry['limits']);
            } else {
                if (! is_array($changes['limits']) || ($changes['limits'] !== [] && array_is_list($changes['limits']))) {
                    throw new AgentException('AGENT_INVALID', 'limits must be an object.');
                }

                $entry['limits'] = $this->normalizeLimits($changes['limits']);
            }
        }

        if (array_key_exists('params', $changes)) {
            if ($changes['params'] === null || $changes['params'] === []) {
                unset($entry['params']);
            } else {
                if (! is_array($changes['params']) || array_is_list($changes['params'])) {
                    throw new AgentException('AGENT_INVALID', 'params must be an object.');
                }

                $entry['params'] = $this->normalizeParams($changes['params']);
            }
        }

        if ($entry === []) {
            unset($all[$code]);
        } else {
            $all[$code] = $entry;
        }

        $this->config->set(
            $tenantId,
            ConfigService::SCOPE_TENANT,
            null,
            self::CONFIG_KEY_OVERRIDES,
            $all === [] ? [] : $all,
            $actorId,
            'Agent admin overrides',
        );

        $overrides = ['tenant_id' => $tenantId];
        if ($actorId !== null) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        $this->logger->log(
            action: 'agent.update',
            objectType: 'agent',
            objectId: $code,
            before: $before === [] ? null : $before,
            after: $entry,
            overrides: $overrides,
        );

        $this->forget($tenantId, $code);

        return $this->get($tenantId, $code);
    }

    public function definitionFromRow(PackInstalledDefinition $row): AgentDefinition
    {
        $tenantId = (int) $row->tenant_id;
        $code = (string) $row->code;
        $body = $this->normalizeBody($row->body_json, $code);

        if (! isset($body['code'])) {
            $body['code'] = $code;
        }

        if (! is_string($body['code']) || $body['code'] !== $code || preg_match(self::CODE_PATTERN, $code) !== 1) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] code must match the definition row code and use safe characters.");
        }

        $name = $body['name'] ?? null;

        if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 128) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] name must be a non-empty string (max 128 chars).");
        }

        $enabled = $body['enabled'] ?? true;

        if (! is_bool($enabled)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] enabled must be a boolean.");
        }

        $override = $this->overridesForTenant($tenantId)[$code] ?? [];

        if (array_key_exists('enabled', $override)) {
            if (! is_bool($override['enabled'])) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] enabled override must be a boolean.");
            }
            $enabled = $override['enabled'];
        }

        $triggers = $this->normalizeTriggers($code, $body['triggers'] ?? []);
        $qaRoles = $this->normalizeRoles($code, $body['qa_roles'] ?? []);
        $readEntities = $this->normalizeReadEntities($tenantId, $code, $body['read_entities'] ?? $body['read'] ?? []);
        $writeTools = $this->normalizeWriteTools($code, $body['write_tools'] ?? []);
        $writeFields = $this->normalizeWriteFields($code, $body['write_fields'] ?? [], $readEntities);
        $humanGate = $this->normalizeHumanGate($code, $body['human_gate'] ?? []);

        $definitionLimits = array_key_exists('limits', $body) ? $body['limits'] : [];
        if (! is_array($definitionLimits) || ($definitionLimits !== [] && array_is_list($definitionLimits))) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] limits must be an object.");
        }

        $overrideLimits = $override['limits'] ?? [];
        if (! is_array($overrideLimits) || ($overrideLimits !== [] && array_is_list($overrideLimits))) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] limits override must be an object.");
        }

        $limits = $this->normalizeLimits(array_merge($this->normalizeLimits($definitionLimits), $this->normalizeLimits($overrideLimits)));

        $definitionParams = array_key_exists('params', $body) ? $body['params'] : [];
        if (! is_array($definitionParams) || ($definitionParams !== [] && array_is_list($definitionParams))) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] params must be an object.");
        }

        $definitionParams = $this->normalizeParams($definitionParams);
        $overrideParams = $override['params'] ?? [];
        if (! is_array($overrideParams) || ($overrideParams !== [] && array_is_list($overrideParams))) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] params override must be an object.");
        }

        $params = array_replace($definitionParams, $this->normalizeParams($overrideParams));

        $reportType = $body['report_type'] ?? null;
        if ($reportType !== null && (! is_string($reportType) || preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reportType) !== 1)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] report_type must be snake_case (max 32 chars).");
        }

        $resolved = $this->prompts->resolve(
            $tenantId,
            $code,
            $body,
            (string) $row->pack_id,
            (string) $row->pack_version,
        );

        return new AgentDefinition(
            tenantId: $tenantId,
            code: $code,
            name: trim($name),
            enabled: $enabled,
            triggers: $triggers,
            qaRoles: $qaRoles,
            readEntities: $readEntities,
            writeTools: $writeTools,
            writeFields: $writeFields,
            humanGate: $humanGate,
            limits: $limits,
            params: $params,
            prompt: $resolved['prompt'],
            promptVersion: $resolved['prompt_version'],
            defaultPromptVersion: $resolved['default_prompt_version'],
            promptVersions: $resolved['prompt_versions'],
            outputSchema: $resolved['output_schema'],
            schemaVersion: $resolved['schema_version'],
            defaultSchemaVersion: $resolved['default_schema_version'],
            schemaVersions: $resolved['schema_versions'],
            packId: (string) $row->pack_id,
            packVersion: (string) $row->pack_version,
            reportType: $reportType,
            raw: $body,
        );
    }

    /**
     * @return list<string>
     */
    public function knownEntityKeys(int $tenantId): array
    {
        try {
            return $this->entities->entityKeys($tenantId);
        } catch (RecordException) {
            return [];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeBody(mixed $body, string $code): array
    {
        if (is_string($body)) {
            $decoded = json_decode($body, true);
            $body = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($body) || ($body !== [] && array_is_list($body))) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] body_json must be an object.");
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @return list<array{type: string, cron?: string, event?: string}>
     */
    private function normalizeTriggers(string $code, mixed $raw): array
    {
        if (! is_array($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] triggers must be a list.");
        }

        $triggers = [];

        foreach ($raw as $index => $entry) {
            if (is_string($entry)) {
                $entry = ['type' => $entry];
            }

            if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] triggers[{$index}] must be a type name or object.");
            }

            $type = $entry['type'] ?? null;

            if (! is_string($type) || ! in_array($type, ['schedule', 'event', 'qa', 'manual'], true)) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] trigger type must be schedule, event, qa or manual.");
            }

            $normalized = ['type' => $type];

            if ($type === 'schedule') {
                $cron = $entry['cron'] ?? null;

                if (! is_string($cron) || trim($cron) === '' || strlen($cron) > 64 || count(preg_split('/\s+/', trim($cron)) ?: []) !== 5) {
                    throw new AgentException('AGENT_INVALID', "Agent [{$code}] schedule trigger requires a 5-field cron expression.");
                }

                $normalized['cron'] = trim($cron);
            }

            if ($type === 'event') {
                $event = $entry['event'] ?? null;

                if (! is_string($event) || preg_match('/^[a-z][a-z0-9_]*\.(\*|[a-z][a-z0-9_.]*)$/', trim($event)) !== 1) {
                    throw new AgentException('AGENT_INVALID', "Agent [{$code}] event trigger requires event as <entity>.<event>.");
                }

                $normalized['event'] = trim($event);
            }

            $triggers[] = $normalized;
        }

        return $triggers;
    }

    /**
     * @return list<string>
     */
    private function normalizeRoles(string $code, mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] qa_roles must be a list.");
        }

        $roles = [];

        foreach ($raw as $role) {
            if (! is_string($role) || preg_match(self::ROLE_PATTERN, trim($role)) !== 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] qa_roles contains an invalid role code.");
            }

            $roles[] = trim($role);
        }

        return array_values(array_unique($roles));
    }

    /**
     * @return list<string>
     */
    private function normalizeReadEntities(int $tenantId, string $code, mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] read_entities must be a list.");
        }

        $entities = [];

        foreach ($raw as $entity) {
            if (! is_string($entity) || preg_match(self::IDENTIFIER_PATTERN, trim($entity)) !== 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] read_entities contains an invalid entity key.");
            }

            $entities[] = trim($entity);
        }

        $entities = array_values(array_unique($entities));
        $known = $this->knownEntityKeys($tenantId);

        if ($known !== []) {
            foreach ($entities as $entity) {
                if (! in_array($entity, $known, true)) {
                    throw new AgentException('AGENT_INVALID', "Agent [{$code}] read_entities references unknown entity [{$entity}].");
                }
            }
        }

        return $entities;
    }

    /**
     * @return list<string>
     */
    private function normalizeWriteTools(string $code, mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_tools must be a list.");
        }

        $allowed = array_values(array_unique([
            ...ToolRegistry::WRITE_TOOLS,
            ...array_filter((array) config('pack.agent_write_tools', []), 'is_string'),
        ]));
        $tools = [];

        foreach ($raw as $tool) {
            if (! is_string($tool) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', trim($tool)) !== 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_tools contains an invalid tool name.");
            }

            $tool = trim($tool);

            if (preg_match(self::FORBIDDEN_WRITE_PATTERN, $tool) === 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_tools cannot grant status/approval/version/quantity automation.");
            }

            if (! in_array($tool, $allowed, true)) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_tools contains unsupported tool [{$tool}].");
            }

            $tools[] = $tool;
        }

        return array_values(array_unique($tools));
    }

    /**
     * @param  list<string>  $readEntities
     * @return list<string>
     */
    private function normalizeWriteFields(string $code, mixed $raw, array $readEntities): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_fields must be a list.");
        }

        $fields = [];

        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $entity = $entry['entity'] ?? null;
                $field = $entry['field'] ?? null;
            } elseif (is_string($entry) && substr_count($entry, '.') === 1) {
                [$entity, $field] = explode('.', $entry, 2);
            } else {
                $entity = null;
                $field = null;
            }

            if (! is_string($entity) || ! is_string($field)
                || preg_match(self::IDENTIFIER_PATTERN, $entity) !== 1
                || preg_match(self::IDENTIFIER_PATTERN, $field) !== 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_fields entries must be entity.field identifiers.");
            }

            if (preg_match(self::FORBIDDEN_WRITE_PATTERN, $field) === 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_fields cannot target status/approval/version/quantity fields.");
            }

            if ($readEntities !== [] && ! in_array($entity, $readEntities, true)) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] write_fields entity [{$entity}] must be listed in read_entities.");
            }

            $fields[] = $entity.'.'.$field;
        }

        return array_values(array_unique($fields));
    }

    /**
     * @return list<string>
     */
    private function normalizeHumanGate(string $code, mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', "Agent [{$code}] human_gate must be a list.");
        }

        $gates = [];

        foreach ($raw as $gate) {
            if (! is_string($gate) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/', trim($gate)) !== 1) {
                throw new AgentException('AGENT_INVALID', "Agent [{$code}] human_gate contains an invalid gate name.");
            }

            $gates[] = trim($gate);
        }

        return array_values(array_unique($gates));
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, int|float>
     */
    private function normalizeLimits(array $raw): array
    {
        $limits = [];

        foreach ($raw as $key => $value) {
            if (! is_string($key) || ! in_array($key, self::LIMIT_KEYS, true)) {
                throw new AgentException('AGENT_INVALID', 'limits supports only: '.implode(', ', self::LIMIT_KEYS).'.');
            }

            if ($key === 'max_tool_rounds') {
                if (! is_int($value) || $value < 1 || $value > 10) {
                    throw new AgentException('AGENT_INVALID', 'limits.max_tool_rounds must be an integer 1..10.');
                }
            } elseif ($key === 'timeout_seconds') {
                if (! is_int($value) || $value < 1 || $value > 120) {
                    throw new AgentException('AGENT_INVALID', 'limits.timeout_seconds must be an integer 1..120.');
                }
            } elseif ($key === 'max_tokens') {
                if (! is_int($value) || $value < 1 || $value > 32768) {
                    throw new AgentException('AGENT_INVALID', 'limits.max_tokens must be an integer 1..32768.');
                }
            } elseif ($key === 'temperature') {
                if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0 || $value > 2) {
                    throw new AgentException('AGENT_INVALID', 'limits.temperature must be a number 0..2.');
                }

                $value = (float) $value;
            }

            $limits[$key] = $value;
        }

        return $limits;
    }

    /**
     * @param  array<mixed>  $raw
     * @return array<string, mixed>
     */
    private function normalizeParams(array $raw): array
    {
        if ($raw !== [] && array_is_list($raw)) {
            throw new AgentException('AGENT_INVALID', 'params must be an object.');
        }

        $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_string($encoded) || strlen($encoded) > 8192) {
            throw new AgentException('AGENT_INVALID', 'params must be JSON-serializable and at most 8192 bytes.');
        }

        /** @var array<string, mixed> $raw */
        return $raw;
    }
}
