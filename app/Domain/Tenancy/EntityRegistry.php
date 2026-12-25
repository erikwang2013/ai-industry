<?php

namespace App\Domain\Tenancy;

use InvalidArgumentException;

/**
 * Whitelist registry of entity definitions consumed by TenantRepository.
 *
 * Task 7 PackRegistry registers manifest entities here; duplicate entity keys
 * or table names are rejected so no pack can shadow another entity.
 */
class EntityRegistry
{
    /**
     * @var array<string, EntityDefinition>
     */
    private array $definitions = [];

    /**
     * @var array<string, string>
     */
    private array $tables = [];

    public function register(EntityDefinition $definition): void
    {
        if (isset($this->definitions[$definition->key])) {
            throw new InvalidArgumentException("Entity [{$definition->key}] is already registered.");
        }

        if (isset($this->tables[$definition->table])) {
            throw new InvalidArgumentException("Table [{$definition->table}] is already registered.");
        }

        $this->definitions[$definition->key] = $definition;
        $this->tables[$definition->table] = $definition->key;
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    public function get(string $key): EntityDefinition
    {
        if (! isset($this->definitions[$key])) {
            throw new InvalidArgumentException("Unknown entity [{$key}].");
        }

        return $this->definitions[$key];
    }

    /**
     * @return array<string, EntityDefinition>
     */
    public function all(): array
    {
        return $this->definitions;
    }

    public function clear(): void
    {
        $this->definitions = [];
        $this->tables = [];
    }
}
