<?php

namespace App\Domain\Pack;

use App\Models\PackRegistry;
use App\Models\TenantPackBinding;

/**
 * Maps pack drift entries onto a safe, minimal repair plan using the target
 * manifest's DDL statements. Only missing/mismatched indexes, missing
 * constraints and pack metadata restoration are planned; everything else is
 * refused for manual review.
 *
 * @phpstan-type RepairContext array{
 *     binding: \App\Models\TenantPackBinding,
 *     registry: \App\Models\PackRegistry,
 *     manifest: PackManifest,
 *     schema: string,
 *     plan: DdlPlan,
 *     indexes: array<string, array{statement: string, table: string}>,
 *     constraints: array<string, array{statement: string, table: string}>
 * }
 */
final class PackRepairPlanner
{
    /**
     * @return array{
     *     indexes: array<string, array{statement: string, table: string}>,
     *     constraints: array<string, array{statement: string, table: string}>
     * }
     */
    public function statements(DdlPlan $plan): array
    {
        $indexes = [];
        $constraints = [];

        foreach ($plan->statements as $statement) {
            if (preg_match('/^create (?:unique )?index "([^"]+)" on "[^"]+"\."([^"]+)"/', $statement, $matches) === 1) {
                $indexes[$matches[1]] = ['statement' => $statement, 'table' => $matches[2]];
            } elseif (preg_match('/^alter table "[^"]+"\."([^"]+)" add constraint "([^"]+)" /', $statement, $matches) === 1) {
                $constraints[$matches[2]] = ['statement' => $statement, 'table' => $matches[1]];
            }
        }

        return ['indexes' => $indexes, 'constraints' => $constraints];
    }

    /**
     * @param  list<array<string, mixed>>  $drifts
     * @param  array{
     *     binding: TenantPackBinding,
     *     registry: PackRegistry,
     *     manifest: PackManifest,
     *     schema: string,
     *     plan: DdlPlan,
     *     indexes: array<string, array{statement: string, table: string}>,
     *     constraints: array<string, array{statement: string, table: string}>,
     * }|null  $context
     * @return array{actions: list<array<string, mixed>>, refused: list<array<string, mixed>>}
     */
    public function plan(array $drifts, ?array $context): array
    {
        if ($context === null) {
            return [
                'actions' => [],
                'refused' => array_map(fn (array $d): array => $this->refused($d, 'context_unavailable'), $drifts),
            ];
        }

        $schema = $context['schema'];
        $quotedSchema = SqlNaming::quote($schema);
        $actions = [];
        $refused = [];
        $restorePlanned = false;

        foreach ($drifts as $drift) {
            if (($drift['repairable'] ?? false) !== true) {
                $refused[] = $this->refused($drift, 'not_repairable');

                continue;
            }
            $action = is_string($drift['action'] ?? null) ? $drift['action'] : '';
            $target = is_array($drift['target'] ?? null) ? $drift['target'] : [];

            if ($action === 'recreate_index') {
                $name = is_string($target['name'] ?? null) ? $target['name'] : '';
                $table = is_string($target['table'] ?? null) ? $target['table'] : '';
                $found = $context['indexes'][$name] ?? null;
                if ($name === '' || $table === '' || $found === null || $found['table'] !== $table) {
                    $refused[] = $this->refused($drift, 'definition_not_found');

                    continue;
                }
                $actions[] = [
                    'type' => 'recreate_index',
                    'name' => $name,
                    'table' => $table,
                    'schema' => $schema,
                    'drop_statement' => 'drop index if exists '.$quotedSchema.'.'.SqlNaming::quote($name),
                    'statement' => $found['statement'],
                ];

                continue;
            }

            if ($action === 'recreate_constraint') {
                $name = is_string($target['name'] ?? null) ? $target['name'] : '';
                $table = is_string($target['table'] ?? null) ? $target['table'] : '';
                $found = $context['constraints'][$name] ?? null;
                if ($name === '' || $table === '' || $found === null || $found['table'] !== $table) {
                    $refused[] = $this->refused($drift, 'definition_not_found');

                    continue;
                }
                $actions[] = [
                    'type' => 'recreate_constraint',
                    'name' => $name,
                    'table' => $table,
                    'schema' => $schema,
                    'drop_statement' => 'alter table '.$quotedSchema.'.'.SqlNaming::quote($table)
                        .' drop constraint if exists '.SqlNaming::quote($name),
                    'statement' => $found['statement'],
                ];

                continue;
            }

            if ($action === 'restore_metadata') {
                if (! $restorePlanned) {
                    $restorePlanned = true;
                    $actions[] = [
                        'type' => 'restore_metadata',
                        'description' => 'Restore pack assets, definitions, roles, dictionaries and coding rules from the installed manifest.',
                    ];
                }

                continue;
            }

            $refused[] = $this->refused($drift, 'not_repairable');
        }

        return ['actions' => $actions, 'refused' => $refused];
    }

    /**
     * @param  array<string, mixed>  $drift
     * @return array<string, mixed>
     */
    private function refused(array $drift, string $reason): array
    {
        return [
            'section' => $drift['section'] ?? 'unknown',
            'severity' => $drift['severity'] ?? 'warning',
            'message' => $drift['message'] ?? '',
            'action' => $drift['action'] ?? 'manual_review',
            'reason' => $reason,
        ];
    }
}
