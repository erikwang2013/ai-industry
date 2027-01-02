<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\ConfigService;
use App\Domain\Pack\PackI18n;
use App\Domain\Pack\PackPath;
use App\Models\PackRegistry;

/**
 * Resolves agent prompt and output-schema assets from definition inline
 * values, pack manifest assets (files.assets) or pack-directory files with
 * strict relative-path containment, and manages the active prompt/schema
 * version through B14 config key agent.versions (defaults come from the pack
 * definition). Every activation/rollback is audited in B12; AgentRun records
 * the resolved prompt_version.
 */
final class PromptRegistry
{
    public const CONFIG_KEY_VERSIONS = 'agent.versions';

    private const VERSION_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/';

    public function __construct(
        private readonly ConfigService $config,
        private readonly OperationLogger $logger,
        private readonly JsonSchemaValidator $schemas,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     * @return array{
     *     prompt: string,
     *     prompt_version: string,
     *     default_prompt_version: string,
     *     prompt_versions: list<string>,
     *     output_schema: array<string, mixed>,
     *     schema_version: string,
     *     default_schema_version: string,
     *     schema_versions: list<string>
     * }
     */
    public function resolve(int $tenantId, string $agentCode, array $body, string $packId, string $packVersion): array
    {
        $defaultPromptVersion = $this->declaredVersion($body, 'prompt_version');
        $defaultSchemaVersion = $this->declaredVersion($body, 'schema_version');

        $promptMap = $this->versionMap($body, 'prompt_versions', $agentCode);
        $schemaMap = $this->versionMap($body, 'schema_versions', $agentCode);

        if ($promptMap !== [] && ! array_key_exists($defaultPromptVersion, $promptMap)) {
            throw new AgentException('AGENT_PROMPT_INVALID', "prompt_version [{$defaultPromptVersion}] is not defined in prompt_versions for agent [{$agentCode}].");
        }

        if ($schemaMap !== [] && ! array_key_exists($defaultSchemaVersion, $schemaMap)) {
            throw new AgentException('AGENT_SCHEMA_INVALID', "schema_version [{$defaultSchemaVersion}] is not defined in schema_versions for agent [{$agentCode}].");
        }

        $promptVersions = $promptMap !== [] ? array_map('strval', array_keys($promptMap)) : [$defaultPromptVersion];
        $schemaVersions = $schemaMap !== [] ? array_map('strval', array_keys($schemaMap)) : [$defaultSchemaVersion];

        $override = $this->overrideEntry($tenantId, $agentCode);
        $promptVersion = $this->activeVersion($override, 'prompt_version', $defaultPromptVersion, $promptVersions, 'Prompt', $agentCode);
        $schemaVersion = $this->activeVersion($override, 'schema_version', $defaultSchemaVersion, $schemaVersions, 'Schema', $agentCode);

        $promptValue = $promptMap !== []
            ? $promptMap[$promptVersion]
            : ($body['prompt_file'] ?? $body['prompt'] ?? null);

        if ($promptValue === null) {
            throw new AgentException('AGENT_PROMPT_INVALID', "Agent [{$agentCode}] must define prompt_file or prompt.");
        }

        $prompt = $this->resolvePromptValue($promptValue, $agentCode, $packId, $packVersion);

        $schemaValue = $schemaMap !== []
            ? $schemaMap[$schemaVersion]
            : ($body['output_schema'] ?? null);

        if ($schemaValue === null) {
            throw new AgentException('AGENT_SCHEMA_INVALID', "Agent [{$agentCode}] must define output_schema.");
        }

        $schema = $this->resolveSchemaValue($schemaValue, $agentCode, $packId, $packVersion);
        $schemaErrors = $this->schemas->validateSchema($schema);

        if ($schemaErrors !== []) {
            throw new AgentException(
                'AGENT_SCHEMA_INVALID',
                "Invalid output schema for agent [{$agentCode}]: {$schemaErrors[0]}",
                422,
                ['schema' => $schemaErrors],
            );
        }

        return [
            'prompt' => $prompt,
            'prompt_version' => $promptVersion,
            'default_prompt_version' => $defaultPromptVersion,
            'prompt_versions' => $promptVersions,
            'output_schema' => $schema,
            'schema_version' => $schemaVersion,
            'default_schema_version' => $defaultSchemaVersion,
            'schema_versions' => $schemaVersions,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function describe(AgentDefinition $definition): array
    {
        return [
            'agent_code' => $definition->code,
            'current' => [
                'prompt_version' => $definition->promptVersion,
                'schema_version' => $definition->schemaVersion,
            ],
            'default' => [
                'prompt_version' => $definition->defaultPromptVersion,
                'schema_version' => $definition->defaultSchemaVersion,
            ],
            'available' => [
                'prompt_versions' => $definition->promptVersions,
                'schema_versions' => $definition->schemaVersions,
            ],
        ];
    }

    /**
     * Activate one or both version dimensions for an agent. Rejects versions
     * not declared by the agent definition.
     *
     * @return array{prompt_version: string, schema_version: string, default_prompt_version: string, default_schema_version: string}
     */
    public function activate(AgentDefinition $definition, ?string $promptVersion, ?string $schemaVersion, ?int $actorId): array
    {
        if ($promptVersion === null && $schemaVersion === null) {
            throw new AgentException('AGENT_INVALID', 'Provide prompt_version and/or schema_version.');
        }

        $promptVersion = $promptVersion !== null ? trim($promptVersion) : null;
        $schemaVersion = $schemaVersion !== null ? trim($schemaVersion) : null;

        if ($promptVersion !== null && ! in_array($promptVersion, $definition->promptVersions, true)) {
            throw new AgentException('AGENT_VERSION_NOT_FOUND', "Prompt version [{$promptVersion}] is not defined for agent [{$definition->code}].");
        }

        if ($schemaVersion !== null && ! in_array($schemaVersion, $definition->schemaVersions, true)) {
            throw new AgentException('AGENT_VERSION_NOT_FOUND', "Schema version [{$schemaVersion}] is not defined for agent [{$definition->code}].");
        }

        $all = $this->allOverrides($definition->tenantId);
        $before = $this->overrideEntry($definition->tenantId, $definition->code);
        $entry = $before;

        if ($promptVersion !== null) {
            $entry['prompt_version'] = $promptVersion;
        }

        if ($schemaVersion !== null) {
            $entry['schema_version'] = $schemaVersion;
        }

        $all[$definition->code] = $entry;
        $this->config->set($definition->tenantId, ConfigService::SCOPE_TENANT, null, self::CONFIG_KEY_VERSIONS, $all, $actorId, 'Active agent prompt/schema versions');

        $this->logVersionChange('agent.version.activate', $definition, $before, [
            'prompt_version' => $promptVersion ?? $definition->promptVersion,
            'schema_version' => $schemaVersion ?? $definition->schemaVersion,
        ], $actorId);

        return [
            'prompt_version' => $promptVersion ?? $definition->promptVersion,
            'schema_version' => $schemaVersion ?? $definition->schemaVersion,
            'default_prompt_version' => $definition->defaultPromptVersion,
            'default_schema_version' => $definition->defaultSchemaVersion,
        ];
    }

    /**
     * Drop B14 overrides so the agent uses the pack definition's default
     * prompt/schema versions again.
     *
     * @return array{prompt_version: string, schema_version: string}
     */
    public function rollback(AgentDefinition $definition, ?int $actorId): array
    {
        $all = $this->allOverrides($definition->tenantId);
        $before = $this->overrideEntry($definition->tenantId, $definition->code);

        unset($all[$definition->code]);
        $this->config->set($definition->tenantId, ConfigService::SCOPE_TENANT, null, self::CONFIG_KEY_VERSIONS, $all, $actorId, 'Rollback agent prompt/schema versions');

        $after = [
            'prompt_version' => $definition->defaultPromptVersion,
            'schema_version' => $definition->defaultSchemaVersion,
        ];
        $this->logVersionChange('agent.version.rollback', $definition, $before, $after, $actorId);

        return $after;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function declaredVersion(array $body, string $key): string
    {
        if (! array_key_exists($key, $body) || $body[$key] === null) {
            return '1';
        }

        $value = $body[$key];

        if (! is_string($value) || preg_match(self::VERSION_PATTERN, trim($value)) !== 1) {
            throw new AgentException('AGENT_INVALID', "{$key} must be a non-empty version string (max 32 safe chars).");
        }

        return trim($value);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function versionMap(array $body, string $key, string $agentCode): array
    {
        if (! array_key_exists($key, $body) || $body[$key] === null) {
            return [];
        }

        $map = $body[$key];

        if (! is_array($map) || ($map !== [] && array_is_list($map))) {
            throw new AgentException('AGENT_INVALID', "{$key} for agent [{$agentCode}] must be an object keyed by version.");
        }

        $result = [];

        foreach ($map as $version => $value) {
            $versionKey = (string) $version;

            if (preg_match(self::VERSION_PATTERN, $versionKey) !== 1) {
                throw new AgentException('AGENT_INVALID', "{$key} contains an invalid version key for agent [{$agentCode}].");
            }

            $result[$versionKey] = $value;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $override
     * @param  list<string>  $available
     */
    private function activeVersion(array $override, string $key, string $default, array $available, string $label, string $agentCode): string
    {
        $chosen = $override[$key] ?? null;

        if (! is_string($chosen) || trim($chosen) === '') {
            return $default;
        }

        $chosen = trim($chosen);

        if (! in_array($chosen, $available, true)) {
            throw new AgentException('AGENT_VERSION_NOT_FOUND', "{$label} version [{$chosen}] is not defined for agent [{$agentCode}].");
        }

        return $chosen;
    }

    /**
     * @return array<string, mixed>
     */
    private function allOverrides(int $tenantId): array
    {
        $raw = $this->config->get($tenantId, self::CONFIG_KEY_VERSIONS, null, []);

        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $code => $entry) {
            if (is_string($code) && is_array($entry)) {
                $result[$code] = $entry;
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function overrideEntry(int $tenantId, string $agentCode): array
    {
        $all = $this->allOverrides($tenantId);
        $entry = $all[$agentCode] ?? [];

        /** @var array<string, mixed> $entry */
        return $entry;
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function logVersionChange(string $action, AgentDefinition $definition, array $before, array $after, ?int $actorId): void
    {
        $overrides = ['tenant_id' => $definition->tenantId];

        if ($actorId !== null) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        $this->logger->log(
            action: $action,
            objectType: 'agent',
            objectId: $definition->code,
            before: $before === [] ? null : $before,
            after: $after,
            overrides: $overrides,
        );
    }

    private function resolvePromptValue(mixed $value, string $agentCode, string $packId, string $packVersion): string
    {
        if (is_array($value)) {
            if (is_string($value['file'] ?? null)) {
                $content = $this->readPackFile($value['file'], $packId, $packVersion);
                $text = is_string($content) ? $content : null;
            } elseif (is_string($value['text'] ?? null)) {
                $text = $value['text'];
            } elseif (is_string($value['content'] ?? null)) {
                $text = $value['content'];
            } else {
                $text = null;
            }
        } elseif (is_string($value)) {
            $text = $this->looksLikePath($value)
                ? $this->readPackFile($value, $packId, $packVersion)
                : $value;
        } else {
            $text = null;
        }

        if (! is_string($text) || trim($text) === '' || str_contains($text, "\0")) {
            throw new AgentException('AGENT_PROMPT_INVALID', "Prompt for agent [{$agentCode}] is empty or invalid.");
        }

        $max = (int) config('agent.max_prompt_chars', 65536);

        if (mb_strlen($text) > $max) {
            throw new AgentException('AGENT_PROMPT_INVALID', "Prompt for agent [{$agentCode}] exceeds {$max} characters.");
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveSchemaValue(mixed $value, string $agentCode, string $packId, string $packVersion): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            if ($this->looksLikePath($trimmed)) {
                $value = $this->readPackFile($trimmed, $packId, $packVersion);
            }
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $decoded = str_starts_with($trimmed, '{') ? json_decode($trimmed, true) : null;
            $value = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new AgentException('AGENT_SCHEMA_INVALID', "Output schema for agent [{$agentCode}] must be a JSON object.");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private function looksLikePath(string $value): bool
    {
        if ($value === '' || strlen($value) > PackPath::MAX_LENGTH || preg_match('/\s/', $value) === 1) {
            return false;
        }

        if (str_contains($value, '/') || str_contains($value, '\\') || str_contains($value, ':')) {
            return true;
        }

        return preg_match('/^[A-Za-z0-9._-]+\.(md|txt|json|prompt|schema)$/i', $value) === 1;
    }

    private function readPackFile(string $path, string $packId, string $packVersion): mixed
    {
        if (! PackPath::isSafeRelative($path)) {
            throw new AgentException('AGENT_ASSET_INVALID', 'Agent asset path must be a safe pack-relative path.');
        }

        if (PackI18n::isEnglish() && str_starts_with($path, 'prompts/') && ! str_starts_with($path, 'prompts/en/')) {
            $englishPath = 'prompts/en/'.substr($path, strlen('prompts/'));

            if (PackPath::isSafeRelative($englishPath)) {
                try {
                    $english = $this->readPackAsset($englishPath, $packId, $packVersion);
                } catch (AgentException) {
                    $english = null;
                }

                if (is_string($english) && trim($english) !== '') {
                    return $english;
                }
            }
        }

        return $this->readPackAsset($path, $packId, $packVersion);
    }

    private function readPackAsset(string $path, string $packId, string $packVersion): mixed
    {
        $registry = PackRegistry::query()
            ->where('pack_id', $packId)
            ->where('version', $packVersion)
            ->first();

        if (! $registry instanceof PackRegistry) {
            $registry = PackRegistry::query()->where('pack_id', $packId)->orderByDesc('id')->first();
        }

        if ($registry instanceof PackRegistry) {
            $assets = $registry->manifest['files']['assets'] ?? null;

            if (is_array($assets) && array_key_exists($path, $assets)) {
                return $assets[$path];
            }
        }

        $base = rtrim((string) config('pack.packs_path', base_path('packs')), '/\\').'/'.strtolower($packId);
        $baseReal = realpath($base);

        if ($baseReal === false || ! is_dir($baseReal)) {
            throw new AgentException('AGENT_ASSET_NOT_FOUND', "Agent asset [{$path}] was not found.");
        }

        $fileReal = realpath($baseReal.DIRECTORY_SEPARATOR.$path);

        if ($fileReal === false
            || ! is_file($fileReal)
            || ! str_starts_with($fileReal, $baseReal.DIRECTORY_SEPARATOR)) {
            throw new AgentException('AGENT_ASSET_NOT_FOUND', "Agent asset [{$path}] was not found.");
        }

        $raw = @file_get_contents($fileReal);

        if ($raw === false) {
            throw new AgentException('AGENT_ASSET_NOT_FOUND', "Agent asset [{$path}] could not be read.");
        }

        return $raw;
    }
}
