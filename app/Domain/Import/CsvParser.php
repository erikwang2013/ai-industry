<?php

namespace App\Domain\Import;

/**
 * Minimal UTF-8 CSV (RFC 4180) parser for import uploads. XLSX/XLS and other
 * binary formats are rejected explicitly; there is no spreadsheet extension
 * point in this phase.
 */
final class CsvParser
{
    /**
     * @return array{headers: list<string>, rows: list<array{row: int, cells: list<string>}>}
     */
    public function parse(string $content): array
    {
        if (str_starts_with($content, "PK\x03\x04") || str_starts_with($content, "\xD0\xCF\x11\xE0")) {
            throw new ImportException(
                'IMPORT_FORMAT_UNSUPPORTED',
                422,
                'Only UTF-8 CSV files are supported; XLSX/XLS files are not supported. Save the sheet as CSV and upload it again.',
            );
        }

        if (str_starts_with($content, "\xFF\xFE") || str_starts_with($content, "\xFE\xFF")) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'CSV file must be UTF-8 encoded.');
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }

        if (str_contains($content, "\0")) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'CSV file contains binary content; only UTF-8 text CSV is supported.');
        }

        if (! mb_check_encoding($content, 'UTF-8')) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'CSV file must be UTF-8 encoded.');
        }

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'Unable to open CSV content for parsing.');
        }

        try {
            fwrite($handle, $content);
            rewind($handle);

            $headers = null;
            $rows = [];
            $recordNo = 0;

            while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
                $normalized = [];

                foreach ($cells as $cell) {
                    $normalized[] = is_string($cell) ? trim($cell) : '';
                }

                if (implode('', $normalized) === '') {
                    continue;
                }

                $recordNo++;

                if ($headers === null) {
                    $headers = $normalized;

                    continue;
                }

                $rows[] = ['row' => $recordNo, 'cells' => $normalized];
            }
        } finally {
            fclose($handle);
        }

        if ($headers === null) {
            throw new ImportException('IMPORT_INVALID_FILE', 422, 'CSV file is empty or missing a header row.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }
}
