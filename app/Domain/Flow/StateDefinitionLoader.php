<?php

namespace App\Domain\Flow;

use App\Domain\Tenancy\SchemaManager;
use App\Models\PackInstalledDefinition;
use InvalidArgumentException;

/**
 * Loads and normalizes a tenant state definition from
 * core.pack_installed_definition (def_type=state, code=entity key).
 *
 * @phpstan-import-type StateDefinition from StateMachine
 * @phpstan-import-type TransitionDef from StateMachine
 */
final class StateDefinitionLoader
{
    /**
     * @return StateDefinition
     */
    public function load(int $tenantId, string $entityKey): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('Tenant id must be a positive integer.');
        }

        $row = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'state')
            ->where('code', $entityKey)
            ->first();

        if (! $row instanceof PackInstalledDefinition) {
            throw new StateDefinitionNotFoundException($tenantId, $entityKey);
        }

        $body = $row->body_json;

        $statusField = $body['status_field'] ?? 'status';

        if (! is_string($statusField) || ! SchemaManager::isValidColumnIdentifier($statusField)) {
            throw new InvalidArgumentException("State definition [{$entityKey}] has an invalid status_field.");
        }

        return [
            'main_entity' => is_string($body['main_entity'] ?? null) ? $body['main_entity'] : $entityKey,
            'status_field' => $statusField,
            'states' => $this->normalizeStates($body['states'] ?? [], $entityKey),
            'transitions' => $this->normalizeTransitions($body['transitions'] ?? [], $entityKey),
            'pack_id' => $row->pack_id,
            'pack_version' => $row->pack_version,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function normalizeStates(mixed $statesRaw, string $entityKey): array
    {
        if ($statesRaw === null || $statesRaw === []) {
            return [];
        }

        if (! is_array($statesRaw) || ! array_is_list($statesRaw)) {
            throw new InvalidArgumentException("State definition [{$entityKey}] has invalid states.");
        }

        $states = [];

        foreach ($statesRaw as $state) {
            if (! is_array($state) || ! is_string($state['code'] ?? null) || $state['code'] === '') {
                throw new InvalidArgumentException("State definition [{$entityKey}] contains a state without a code.");
            }

            $states[$state['code']] = $state;
        }

        return $states;
    }

    /**
     * @return list<TransitionDef>
     */
    private function normalizeTransitions(mixed $transitionsRaw, string $entityKey): array
    {
        if ($transitionsRaw === null) {
            return [];
        }

        if (! is_array($transitionsRaw) || ! array_is_list($transitionsRaw)) {
            throw new InvalidArgumentException("State definition [{$entityKey}] has invalid transitions.");
        }

        $transitions = [];
        $seen = [];

        foreach ($transitionsRaw as $transition) {
            if (! is_array($transition) || ! is_string($transition['code'] ?? null) || $transition['code'] === '') {
                throw new InvalidArgumentException("State definition [{$entityKey}] contains a transition without a code.");
            }

            $code = $transition['code'];

            if (isset($seen[$code])) {
                throw new InvalidArgumentException("State definition [{$entityKey}] has duplicate transition [{$code}].");
            }

            $fromRaw = $transition['from'] ?? null;
            $from = is_string($fromRaw) ? [$fromRaw] : $fromRaw;

            if (! is_array($from) || $from === []) {
                throw new InvalidArgumentException("Transition [{$code}] must declare a non-empty from list.");
            }

            $fromList = [];

            foreach ($from as $state) {
                if (! is_string($state) || $state === '') {
                    throw new InvalidArgumentException("Transition [{$code}] contains an invalid from state.");
                }

                $fromList[] = $state;
            }

            $to = $transition['to'] ?? null;

            if (! is_string($to) || $to === '') {
                throw new InvalidArgumentException("Transition [{$code}] must declare a target state.");
            }

            $requiresApproval = $transition['requires_approval'] ?? false;

            if (! is_bool($requiresApproval)) {
                throw new InvalidArgumentException("Transition [{$code}] requires_approval must be a boolean.");
            }

            $guard = $transition['guard'] ?? null;

            if ($guard !== null && ! is_string($guard)) {
                throw new InvalidArgumentException("Transition [{$code}] guard must be a string.");
            }

            $seen[$code] = true;
            $transitions[] = [
                'code' => $code,
                'from' => $fromList,
                'to' => $to,
                'requires_approval' => $requiresApproval,
                'guard' => $guard,
                'raw' => $transition,
            ];
        }

        return $transitions;
    }
}
