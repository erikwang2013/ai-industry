<?php

namespace App\Domain\Pack;

/**
 * Human-readable one-line descriptions of declarative migration steps.
 */
final class MigrationStepDescriber
{
    /**
     * @param  array<string, mixed>  $step
     */
    public static function describe(string $type, array $step): string
    {
        $entity = is_string($step['entity'] ?? null) ? $step['entity'] : '';
        $field = is_array($step['field'] ?? null) && is_string($step['field']['key'] ?? null)
            ? $step['field']['key']
            : (is_string($step['field'] ?? null) ? $step['field'] : '');

        return match ($type) {
            'add_column' => trim("{$entity}.{$field}", '.'),
            'add_index', 'create_index' => trim($entity.'('.(is_array($step['columns'] ?? null)
                ? implode(',', array_filter($step['columns'], 'is_string'))
                : '').')', '()'),
            'alter_column_nullable' => trim($entity.'.'.$field.' nullable='.(($step['nullable'] ?? false) === true ? 'true' : 'false'), '.'),
            'add_dictionary_item' => (is_string($step['dict_code'] ?? null) ? $step['dict_code'] : '')
                .'.'.(is_string($step['item_code'] ?? null) ? $step['item_code'] : ''),
            'data_map' => 'manual review required',
            default => $type,
        };
    }
}
