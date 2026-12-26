<?php

namespace App\Domain\Import;

use App\Domain\Record\EntitySchema;
use App\Domain\Record\RecordValidationException;
use App\Domain\Record\RecordValidator;
use JsonException;

/**
 * Dry-run CSV analysis: header mapping, per-row validation through
 * RecordValidator, and in-batch unique-key duplicate detection. Produces a
 * structured error list without writing any business rows.
 */
class ImportAnalyzer
{
    public function __construct(
        private readonly RecordValidator $validator,
        private readonly CsvParser $csv,
    ) {}

    /**
     * @return list<string>
     */
    public function importableKeys(EntitySchema $schema): array
    {
        $keys = [];

        foreach ($schema->fields as $key => $field) {
            if ($this->isImportableField($schema, $key, $field)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @return array{
     *     headers: list<string>,
     *     fields: list<string>,
     *     rows: list<array{row: int, data: array<string, mixed>}>,
     *     errors: list<array{row: int, field: string, message: string}>,
     *     total_rows: int,
     *     valid_rows: int,
     *     invalid_rows: int,
     *     preview: list<array{row: int, data: array<string, mixed>}>
     * }
     */
    public function analyze(EntitySchema $schema, string $content, ?string $filename): array
    {
        $this->assertFormat($filename);
        $maxBytes = $this->positiveConfig('import.max_bytes', 5 * 1024 * 1024);
        $size = strlen($content);

        if ($size > $maxBytes) {
            throw new ImportException('IMPORT_LIMIT_EXCEEDED', 422, "CSV file size {$size} bytes exceeds the limit of {$maxBytes} bytes.");
        }

        $parsed = $this->csv->parse($content);
        $maxRows = $this->positiveConfig('import.max_rows', 5000);

        if (count($parsed['rows']) > $maxRows) {
            throw new ImportException('IMPORT_LIMIT_EXCEEDED', 422, 'CSV data rows '.count($parsed['rows'])." exceed the limit of {$maxRows} rows.");
        }

        if ($parsed['rows'] === []) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'CSV file has no data rows.');
        }

        $importable = $this->importableKeys($schema);
        $lowerMap = [];

        foreach ($importable as $key) {
            $lowerMap[strtolower($key)] = $key;
        }

        $headerErrors = [];
        $fieldByIndex = [];
        $seenFields = [];

        foreach ($parsed['headers'] as $index => $rawHeader) {
            $name = trim($rawHeader);

            if (str_ends_with($name, '*')) {
                $name = trim(substr($name, 0, -1));
            }

            if ($name === '') {
                $headerErrors[] = 'Column '.($index + 1).' has an empty header.';

                continue;
            }

            $fieldKey = $lowerMap[$name] ?? $lowerMap[strtolower($name)] ?? null;

            if ($fieldKey === null) {
                $headerErrors[] = "Column [{$name}] does not map to an importable field of entity [{$schema->entityKey}].";

                continue;
            }

            if (isset($seenFields[$fieldKey])) {
                $headerErrors[] = "Duplicate column [{$name}].";

                continue;
            }

            $seenFields[$fieldKey] = true;
            $fieldByIndex[$index] = $fieldKey;
        }

        foreach ($importable as $key) {
            if (($schema->fields[$key]['required'] ?? false) === true && ! isset($seenFields[$key])) {
                $headerErrors[] = "Missing required column [{$key}].";
            }
        }

        if ($headerErrors !== []) {
            throw new ImportException('IMPORT_HEADER_INVALID', 422, 'CSV header is invalid.', ['header' => $headerErrors]);
        }

        $rowOrder = [];
        $candidates = [];
        $errorsByRow = [];
        $headerCount = count($parsed['headers']);

        foreach ($parsed['rows'] as $entry) {
            $rowNo = $entry['row'];
            $cells = $entry['cells'];
            $rowOrder[] = $rowNo;

            if (count($cells) !== $headerCount) {
                $errorsByRow[$rowNo]['__row'][] = "Column count mismatch: expected {$headerCount}, got ".count($cells).'.';

                continue;
            }

            $data = [];
            $decodeErrors = [];

            foreach ($fieldByIndex as $index => $fieldKey) {
                $value = $cells[$index] ?? '';

                if ($schema->fieldType($fieldKey) === 'json' && $value !== '') {
                    try {
                        $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        $decodeErrors[$fieldKey][] = "Field [{$fieldKey}] must be valid JSON.";

                        continue;
                    }

                    if ($decoded === null) {
                        $data[$fieldKey] = null;

                        continue;
                    }

                    if (! is_array($decoded)) {
                        $decodeErrors[$fieldKey][] = "Field [{$fieldKey}] must be a JSON object or array.";

                        continue;
                    }

                    $data[$fieldKey] = $decoded;

                    continue;
                }

                $data[$fieldKey] = $value;
            }

            if ($decodeErrors !== []) {
                $errorsByRow[$rowNo] = $decodeErrors;

                continue;
            }

            try {
                $clean = $this->validator->validate($schema, $data, null, true);
            } catch (RecordValidationException $exception) {
                $errorsByRow[$rowNo] = $this->normalizeFieldErrors($exception->errors);

                continue;
            }

            $candidates[$rowNo] = $clean;
        }

        $seen = [];

        foreach ($rowOrder as $rowNo) {
            if (! isset($candidates[$rowNo])) {
                continue;
            }

            $clean = $candidates[$rowNo];
            $pending = [];
            $duplicate = null;
            $target = null;

            foreach ($schema->uniqueKeys as $groupIndex => $group) {
                $values = [];
                $complete = true;

                foreach ($group as $column) {
                    if (! array_key_exists($column, $clean) || $clean[$column] === null) {
                        $complete = false;

                        break;
                    }

                    $values[$column] = $schema->toStorageValue($column, $clean[$column]);
                }

                if (! $complete) {
                    continue;
                }

                $signature = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                if (! is_string($signature)) {
                    continue;
                }

                if (isset($seen[$groupIndex][$signature])) {
                    $target = $group[0];

                    foreach ($group as $column) {
                        if (array_key_exists($column, $clean)) {
                            $target = $column;

                            break;
                        }
                    }

                    $duplicate = count($group) === 1
                        ? "Field [{$target}] duplicates row {$seen[$groupIndex][$signature]}."
                        : 'Fields ['.implode(', ', $group)."] combination duplicates row {$seen[$groupIndex][$signature]}.";

                    break;
                }

                $pending[$groupIndex] = $signature;
            }

            if ($duplicate !== null) {
                $errorsByRow[$rowNo][$target][] = $duplicate;
                unset($candidates[$rowNo]);

                continue;
            }

            foreach ($pending as $groupIndex => $signature) {
                $seen[$groupIndex][$signature] = $rowNo;
            }
        }

        $errors = [];
        $invalidRows = 0;

        foreach ($rowOrder as $rowNo) {
            if (! isset($errorsByRow[$rowNo])) {
                continue;
            }

            $invalidRows++;

            foreach ($errorsByRow[$rowNo] as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[] = ['row' => $rowNo, 'field' => (string) $field, 'message' => $message];
                }
            }
        }

        $validRows = [];

        foreach ($rowOrder as $rowNo) {
            if (isset($candidates[$rowNo])) {
                $validRows[] = ['row' => $rowNo, 'data' => $candidates[$rowNo]];
            }
        }

        $previewLimit = $this->positiveConfig('import.preview_rows', 5);

        return [
            'headers' => $parsed['headers'],
            'fields' => array_values(array_filter($importable, static fn (string $key): bool => isset($seenFields[$key]))),
            'rows' => $validRows,
            'errors' => $errors,
            'total_rows' => count($rowOrder),
            'valid_rows' => count($validRows),
            'invalid_rows' => $invalidRows,
            'preview' => array_slice($validRows, 0, $previewLimit),
        ];
    }

    private function assertFormat(?string $filename): void
    {
        if ($filename === null || trim($filename) === '') {
            return;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (in_array($extension, ['xlsx', 'xls'], true)) {
            throw new ImportException(
                'IMPORT_FORMAT_UNSUPPORTED',
                422,
                'Only UTF-8 CSV files are supported; XLSX/XLS files are not supported. Save the sheet as CSV and upload it again.',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function isImportableField(EntitySchema $schema, string $key, array $field): bool
    {
        $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';

        return $type !== 'computed' && $schema->hasColumn($key);
    }

    /**
     * @param  array<string, mixed>  $errors
     * @return array<string, list<string>>
     */
    public function normalizeFieldErrors(array $errors): array
    {
        $normalized = [];

        foreach ($errors as $field => $messages) {
            $list = [];

            if (is_array($messages)) {
                foreach ($messages as $message) {
                    if (is_string($message)) {
                        $list[] = $message;
                    }
                }
            } elseif (is_string($messages)) {
                $list[] = $messages;
            }

            if ($list !== []) {
                $normalized[(string) $field] = $list;
            }
        }

        return $normalized;
    }

    private function positiveConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
