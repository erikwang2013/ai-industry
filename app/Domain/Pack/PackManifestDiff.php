<?php

namespace App\Domain\Pack;

/**
 * Structural diff between two pack manifests, used by upgrade preview and
 * compatibility checks.
 *
 * @phpstan-type DiffSet array{added: list<string>, removed: list<string>, changed: list<string>}
 */
final class PackManifestDiff
{
    /**
     * @return array<string, mixed>
     */
    public function diff(PackManifest $from, PackManifest $to): array
    {
        [$fromFields, $toFields, $fromTables, $toTables] = $this->entityMaps($from, $to);

        $result = [
            'tables' => $this->diffSet(array_keys($fromTables), array_keys($toTables)),
            'fields' => $this->diffMaps($fromFields, $toFields),
            'indexes' => $this->diffHashMap($this->indexMap($from), $this->indexMap($to)),
            'constraints' => $this->diffSet(array_keys($this->constraintMap($from)), array_keys($this->constraintMap($to))),
        ];

        foreach ([
            'roles' => 'roles',
            'forms' => 'forms',
            'automations' => 'automations',
            'agents' => 'agents',
            'dashboards' => 'dashboards',
            'dictionaries' => 'dictionaries',
            'coding_rules' => 'codingRules',
            'poka_yoke' => 'pokaYoke',
        ] as $key => $method) {
            $result[$key] = $this->diffRecords($this->recordMap($from->{$method}(), $key === 'coding_rules' ? 'key' : 'code'), $this->recordMap($to->{$method}(), $key === 'coding_rules' ? 'key' : 'code'));
        }

        $fromStates = is_array($from->states()['states'] ?? null) ? $from->states()['states'] : [];
        $toStates = is_array($to->states()['states'] ?? null) ? $to->states()['states'] : [];
        $result['states'] = $this->diffRecords($this->recordMap($fromStates, 'code'), $this->recordMap($toStates, 'code'));

        $fromTransitions = is_array($from->states()['transitions'] ?? null) ? $from->states()['transitions'] : [];
        $toTransitions = is_array($to->states()['transitions'] ?? null) ? $to->states()['transitions'] : [];
        $result['transitions'] = $this->diffRecords($this->recordMap($fromTransitions, 'code'), $this->recordMap($toTransitions, 'code'));

        return $result;
    }

    /**
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>, 2: array<string, string>, 3: array<string, string>}
     */
    private function entityMaps(PackManifest $from, PackManifest $to): array
    {
        $fromFields = [];
        $toFields = [];
        $fromTables = [];
        $toTables = [];

        foreach ($from->entities() as $entity) {
            $key = is_string($entity['key'] ?? null) ? $entity['key'] : '';
            if ($key === '') {
                continue;
            }
            $fromTables[$key] = implode(',', $this->fieldKeys($entity));
            foreach ($this->fieldsOf($entity) as $fieldKey => $field) {
                $fromFields[$key.'.'.$fieldKey] = $field;
            }
        }

        foreach ($to->entities() as $entity) {
            $key = is_string($entity['key'] ?? null) ? $entity['key'] : '';
            if ($key === '') {
                continue;
            }
            $toTables[$key] = implode(',', $this->fieldKeys($entity));
            foreach ($this->fieldsOf($entity) as $fieldKey => $field) {
                $toFields[$key.'.'.$fieldKey] = $field;
            }
        }

        return [$fromFields, $toFields, $fromTables, $toTables];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function fieldKeys(array $entity): array
    {
        return array_keys($this->fieldsOf($entity));
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, array<string, mixed>>
     */
    private function fieldsOf(array $entity): array
    {
        $fields = [];
        $raw = $entity['fields'] ?? [];

        if (is_array($raw)) {
            foreach ($raw as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && $field['key'] !== '') {
                    $fields[$field['key']] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    private function indexMap(PackManifest $manifest): array
    {
        $map = [];

        foreach ($manifest->entities() as $entity) {
            $key = is_string($entity['key'] ?? null) ? $entity['key'] : '';
            if ($key === '' || ! is_array($entity['indexes'] ?? null)) {
                continue;
            }

            foreach ($entity['indexes'] as $index) {
                if (! is_array($index)) {
                    continue;
                }
                $label = $this->indexLabel($key, $index);
                $map[$label] = PackManifest::checksumFor($index);
            }
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $index
     */
    private function indexLabel(string $entityKey, array $index): string
    {
        if (is_string($index['name'] ?? null) && $index['name'] !== '') {
            return $entityKey.'.'.$index['name'];
        }

        $columns = is_array($index['columns'] ?? null)
            ? implode(',', array_filter($index['columns'], 'is_string'))
            : '';

        return $entityKey.'.'.$columns.(($index['unique'] ?? false) === true ? ':unique' : '');
    }

    /**
     * @return array<string, string>
     */
    private function constraintMap(PackManifest $manifest): array
    {
        $map = [];

        foreach ($manifest->entities() as $entity) {
            $key = is_string($entity['key'] ?? null) ? $entity['key'] : '';
            if ($key === '') {
                continue;
            }

            foreach ($this->fieldsOf($entity) as $fieldKey => $field) {
                if (($field['unique'] ?? false) === true) {
                    $map['unique:'.$key.'.'.$fieldKey] = 'field';
                }
                if (($field['type'] ?? null) === 'reference' && is_string($field['ref'] ?? null)) {
                    $map['reference:'.$key.'.'.$fieldKey.'->'.$field['ref']] = 'field';
                }
            }

            $uniqueKeys = $entity['unique_keys'] ?? [];
            if (is_array($uniqueKeys)) {
                foreach ($uniqueKeys as $uniqueKey) {
                    $columns = is_array($uniqueKey) && is_array($uniqueKey['columns'] ?? null)
                        ? array_filter($uniqueKey['columns'], 'is_string')
                        : (is_array($uniqueKey) ? array_filter($uniqueKey, 'is_string') : []);
                    if ($columns !== []) {
                        $map['unique:'.$key.':'.implode(',', $columns)] = 'unique_keys';
                    }
                }
            }
        }

        return $map;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, array<string, mixed>>
     */
    private function recordMap(array $records, string $keyField): array
    {
        $map = [];

        foreach ($records as $index => $record) {
            $code = $record[$keyField] ?? null;
            $key = is_string($code) && $code !== '' ? $code : '#'.$index;
            $map[$key] = $record;
        }

        return $map;
    }

    /**
     * @param  array<string, array<string, mixed>>  $from
     * @param  array<string, array<string, mixed>>  $to
     * @return array<string, mixed>
     */
    private function diffMaps(array $from, array $to): array
    {
        $added = [];
        $removed = [];
        $changed = [];

        foreach ($to as $key => $value) {
            if (! array_key_exists($key, $from)) {
                $added[$key] = $value;
            } elseif (PackManifest::checksumFor($from[$key]) !== PackManifest::checksumFor($value)) {
                $changed[$key] = ['from' => $from[$key], 'to' => $value];
            }
        }

        foreach ($from as $key => $value) {
            if (! array_key_exists($key, $to)) {
                $removed[$key] = $value;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * @param  array<string, array<string, mixed>>  $from
     * @param  array<string, array<string, mixed>>  $to
     * @return DiffSet
     */
    private function diffRecords(array $from, array $to): array
    {
        $added = [];
        $removed = [];
        $changed = [];

        foreach ($to as $key => $value) {
            if (! array_key_exists($key, $from)) {
                $added[] = $key;
            } elseif (PackManifest::checksumFor($from[$key]) !== PackManifest::checksumFor($value)) {
                $changed[] = $key;
            }
        }

        foreach ($from as $key => $value) {
            if (! array_key_exists($key, $to)) {
                $removed[] = $key;
            }
        }

        return ['added' => $added, 'removed' => $removed, 'changed' => $changed];
    }

    /**
     * @param  array<string, string>  $from
     * @param  array<string, string>  $to
     * @return DiffSet
     */
    private function diffHashMap(array $from, array $to): array
    {
        $changed = [];

        foreach ($to as $key => $hash) {
            if (array_key_exists($key, $from) && $from[$key] !== $hash) {
                $changed[] = $key;
            }
        }

        return [
            'added' => array_values(array_diff(array_keys($to), array_keys($from))),
            'removed' => array_values(array_diff(array_keys($from), array_keys($to))),
            'changed' => $changed,
        ];
    }

    /**
     * @param  list<string>  $from
     * @param  list<string>  $to
     * @return DiffSet
     */
    private function diffSet(array $from, array $to): array
    {
        return [
            'added' => array_values(array_diff($to, $from)),
            'removed' => array_values(array_diff($from, $to)),
            'changed' => [],
        ];
    }
}
