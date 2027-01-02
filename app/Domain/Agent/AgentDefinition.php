<?php

namespace App\Domain\Agent;

use App\Domain\Pack\PackI18n;

/**
 * Normalized, validated tenant agent definition loaded from
 * core.erik_pack_installed_definition (def_type=agent) with B14 overrides
 * (agent.overrides, agent.versions) merged in.
 */
final class AgentDefinition
{
    /**
     * @param  list<array{type: string, cron?: string, event?: string}>  $triggers
     * @param  list<string>  $qaRoles
     * @param  list<string>  $readEntities
     * @param  list<string>  $writeTools
     * @param  list<string>  $writeFields
     * @param  list<string>  $humanGate
     * @param  array<string, mixed>  $limits
     * @param  array<string, mixed>  $params
     * @param  list<string>  $promptVersions
     * @param  array<string, mixed>  $outputSchema
     * @param  list<string>  $schemaVersions
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $code,
        public readonly string $name,
        public readonly bool $enabled,
        public readonly array $triggers,
        public readonly array $qaRoles,
        public readonly array $readEntities,
        public readonly array $writeTools,
        public readonly array $writeFields,
        public readonly array $humanGate,
        public readonly array $limits,
        public readonly array $params,
        public readonly string $prompt,
        public readonly string $promptVersion,
        public readonly string $defaultPromptVersion,
        public readonly array $promptVersions,
        public readonly array $outputSchema,
        public readonly string $schemaVersion,
        public readonly string $defaultSchemaVersion,
        public readonly array $schemaVersions,
        public readonly string $packId,
        public readonly string $packVersion,
        public readonly ?string $reportType,
        public readonly array $raw,
    ) {}

    public function supportsTrigger(string $type): bool
    {
        return $this->trigger($type) !== null;
    }

    /**
     * @return array{type: string, cron?: string, event?: string}|null
     */
    public function trigger(string $type): ?array
    {
        foreach ($this->triggers as $trigger) {
            if ($trigger['type'] === $type) {
                return $trigger;
            }
        }

        return null;
    }

    public function maxToolRounds(bool $qa): int
    {
        $cap = max(1, (int) config('agent.max_tool_rounds_cap', 8));
        $default = $qa
            ? (int) config('agent.qa_max_tool_rounds', 8)
            : (int) config('agent.max_tool_rounds', 3);
        $configured = $this->limits['max_tool_rounds'] ?? $default;
        $configured = is_int($configured) ? $configured : $default;

        return max(1, min($cap, $configured));
    }

    public function timeoutSeconds(): int
    {
        $value = $this->limits['timeout_seconds'] ?? (int) config('agent.timeout_seconds', 30);

        return is_int($value) ? max(1, min(120, $value)) : max(1, min(120, (int) config('agent.timeout_seconds', 30)));
    }

    public function maxTokens(): int
    {
        $value = $this->limits['max_tokens'] ?? (int) config('agent.max_tokens', 1024);

        return is_int($value) ? max(1, min(32768, $value)) : max(1, min(32768, (int) config('agent.max_tokens', 1024)));
    }

    public function temperature(): ?float
    {
        $value = $this->limits['temperature'] ?? null;

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        return null;
    }

    /**
     * Write tools the model may call (registry-known tools only).
     *
     * @return list<string>
     */
    public function effectiveWriteTools(): array
    {
        return array_values(array_intersect($this->writeTools, ToolRegistry::WRITE_TOOLS));
    }

    /**
     * Safe definition summary for admin APIs.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'name' => (string) PackI18n::t($this->name),
            'enabled' => $this->enabled,
            'triggers' => $this->triggers,
            'qa_roles' => $this->qaRoles,
            'read_entities' => $this->readEntities,
            'write_tools' => $this->writeTools,
            'write_fields' => $this->writeFields,
            'human_gate' => $this->humanGate,
            'limits' => $this->limits,
            'params' => $this->params,
            'prompt_version' => $this->promptVersion,
            'default_prompt_version' => $this->defaultPromptVersion,
            'prompt_versions' => $this->promptVersions,
            'schema_version' => $this->schemaVersion,
            'default_schema_version' => $this->defaultSchemaVersion,
            'schema_versions' => $this->schemaVersions,
            'report_type' => $this->reportType,
            'pack_id' => $this->packId,
            'pack_version' => $this->packVersion,
        ];
    }
}
