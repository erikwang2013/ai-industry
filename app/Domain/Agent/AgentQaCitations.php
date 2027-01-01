<?php

namespace App\Domain\Agent;

/**
 * QA evidence and citation handling: collects records actually returned by
 * read tools, validates model citations against that evidence (fabricated or
 * unread IDs are rejected) and formats citation payloads.
 */
final class AgentQaCitations
{
    public static function refusal(): string
    {
        return __('No relevant records');
    }

    private const MAX_EVIDENCE = 200;

    private const MAX_CITATIONS = 10;

    /**
     * @param  array<string, array{entity: string, id: int, code: string, label: string, route: string}>  $evidence
     * @param  array<string, mixed>  $data
     */
    public function collect(array &$evidence, string $tool, array $data): void
    {
        if (count($evidence) >= self::MAX_EVIDENCE) {
            return;
        }

        if (in_array($tool, ['read_entity', 'search_records'], true)) {
            $entity = $data['entity'] ?? null;
            $items = $data['items'] ?? null;

            if (! is_string($entity) || ! is_array($items)) {
                return;
            }

            foreach ($items as $row) {
                if (is_array($row)) {
                    $this->addRow($evidence, $entity, $row['id'] ?? null, $row);
                }

                if (count($evidence) >= self::MAX_EVIDENCE) {
                    break;
                }
            }

            return;
        }

        if ($tool === 'get_record_detail') {
            $entity = $data['entity'] ?? null;
            $record = $data['record'] ?? null;

            if (is_string($entity) && is_array($record)) {
                $id = $data['id'] ?? $record['id'] ?? null;
                $this->addRow($evidence, $entity, $id, $record);
            }
        }
    }

    /**
     * @param  array<string, array{entity: string, id: int, code: string, label: string, route: string}>  $evidence
     * @return array{valid: list<string>, invalid: list<string>, malformed: bool}
     */
    public function validateCitations(array $evidence, mixed $citationsRaw): array
    {
        if ($citationsRaw === null) {
            return ['valid' => [], 'invalid' => [], 'malformed' => false];
        }

        if (! is_array($citationsRaw) || ! array_is_list($citationsRaw)) {
            return ['valid' => [], 'invalid' => [], 'malformed' => true];
        }

        $valid = [];
        $invalid = [];

        foreach ($citationsRaw as $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $invalid[] = 'malformed';

                continue;
            }

            $entity = $entry['entity'] ?? null;
            $idRaw = $entry['id'] ?? null;

            if (is_string($idRaw) && ctype_digit($idRaw)) {
                $idRaw = (int) $idRaw;
            }

            if (! is_string($entity) || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $entity) !== 1
                || ! is_int($idRaw) || $idRaw <= 0) {
                $invalid[] = 'malformed';

                continue;
            }

            $key = $entity.':'.$idRaw;

            if (! isset($evidence[$key])) {
                $invalid[] = $key;

                continue;
            }

            if (! in_array($key, $valid, true)) {
                $valid[] = $key;
            }
        }

        return ['valid' => $valid, 'invalid' => array_values(array_unique($invalid)), 'malformed' => false];
    }

    /**
     * @param  array<string, array{entity: string, id: int, code: string, label: string, route: string}>  $evidence
     * @param  list<string>  $keys
     * @return list<array{entity: string, id: int, code: string, label: string, route: string}>
     */
    public function present(array $evidence, array $keys): array
    {
        $citations = [];

        foreach ($keys as $key) {
            if (isset($evidence[$key])) {
                $citations[] = $evidence[$key];
            }

            if (count($citations) >= self::MAX_CITATIONS) {
                break;
            }
        }

        return $citations;
    }

    /**
     * @param  array<string, array{entity: string, id: int, code: string, label: string, route: string}>  $evidence
     * @param  array<string, mixed>  $row
     */
    private function addRow(array &$evidence, string $entity, mixed $idRaw, array $row): void
    {
        if (is_string($idRaw) && ctype_digit($idRaw)) {
            $idRaw = (int) $idRaw;
        }

        if (! is_int($idRaw) || $idRaw <= 0
            || preg_match('/^[a-z][a-z0-9_]{0,62}$/', $entity) !== 1) {
            return;
        }

        $key = $entity.':'.$idRaw;

        if (isset($evidence[$key])) {
            return;
        }

        $code = $this->codeFromRow($row, $idRaw);
        $label = $this->labelFromRow($row, $code);

        $evidence[$key] = [
            'entity' => $entity,
            'id' => $idRaw,
            'code' => $code,
            'label' => $label,
            'route' => '/entities/'.$entity.'/'.$idRaw,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function codeFromRow(array $row, int $id): string
    {
        foreach (['code', 'mold_no', 'project_no', 'doc_no'] as $key) {
            if (is_string($row[$key] ?? null) && trim($row[$key]) !== '') {
                return mb_substr(trim($row[$key]), 0, 64);
            }
        }

        foreach ($row as $key => $value) {
            if (is_string($value) && trim($value) !== ''
                && (str_ends_with($key, '_no') || str_ends_with($key, '_code'))) {
                return mb_substr(trim($value), 0, 64);
            }
        }

        return '#'.$id;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function labelFromRow(array $row, string $fallback): string
    {
        foreach (['name', 'title', 'label'] as $key) {
            if (is_string($row[$key] ?? null) && trim($row[$key]) !== '') {
                return mb_substr(trim($row[$key]), 0, 128);
            }
        }

        return $fallback;
    }
}
