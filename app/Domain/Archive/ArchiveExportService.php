<?php

namespace App\Domain\Archive;

use App\Domain\Audit\OperationLogger;
use App\Domain\Audit\Redactor;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

/**
 * Tenant archive export package: manifest.json + per-entity NDJSON data in a
 * zip (or a single JSON bundle when ext-zip is unavailable), written to the
 * local storage disk with a SHA-256 checksum and B12 action "export" audit.
 *
 * Optional options: entities (subset), fields (per-entity field trimming,
 * system columns are always kept) and mask_sensitive (default true; masks
 * audit-sensitive key names plus manifest fields flagged sensitive/pii).
 *
 * Archive schema cleanup (SW10 / pack:cleanup-archives, drop tenant schema)
 * is a separate P4 flow; this service only produces the export package.
 */
class ArchiveExportService
{
    private const SYSTEM_COLUMNS = [
        'tenant_id', 'record_status', 'version',
        'created_at', 'created_by', 'updated_at', 'updated_by',
    ];

    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly OperationLogger $logger,
        private readonly Redactor $redactor,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function export(SysUser $user, array $options = []): array
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new ArchiveException('TENANT_NOT_FOUND', 404, 'User is not bound to a tenant.');
        }

        app(FeatureFlagService::class)->assertEnabled('archive_export', $tenantId);

        $tenant = $this->assertWritable($tenantId, $user);
        $maskSensitive = $options['mask_sensitive'] ?? true;

        if (! is_bool($maskSensitive)) {
            throw $this->validation(['mask_sensitive' => ['mask_sensitive must be a boolean.']]);
        }

        try {
            $allKeys = $this->schemas->entityKeys($tenantId);
        } catch (RecordException $exception) {
            throw new ArchiveException('ARCHIVE_EXPORT_UNAVAILABLE', 422, $exception->getMessage());
        }

        $entities = $this->resolveEntities($options['entities'] ?? null, $allKeys);
        $requestedFields = $this->resolveRequestedFields($options['fields'] ?? null, $entities);
        $exportId = (string) Str::uuid();
        $generatedAt = now()->toIso8601String();
        $entityData = [];
        $perEntityCounts = [];
        $totalRows = 0;

        foreach ($entities as $entityKey) {
            try {
                $schema = $this->schemas->load($tenantId, $entityKey);
            } catch (RecordException $exception) {
                throw new ArchiveException('ARCHIVE_EXPORT_UNAVAILABLE', 422, $exception->getMessage());
            }

            $businessFields = [];
            $sensitiveFields = [];

            foreach ($schema->fields as $fieldKey => $field) {
                $type = is_string($field['type'] ?? null) ? $field['type'] : 'string';

                if (($field['sensitive'] ?? false) === true || ($field['pii'] ?? false) === true) {
                    $sensitiveFields[] = $fieldKey;
                }

                if ($type === 'computed' || ! $schema->hasColumn($fieldKey)) {
                    continue;
                }

                $businessFields[] = $fieldKey;
            }

            $selected = $requestedFields[$entityKey] ?? null;

            if ($selected !== null) {
                foreach ($selected as $fieldKey) {
                    if (! isset($schema->fields[$fieldKey])) {
                        throw $this->validation(['fields.'.$entityKey => ["Field [{$fieldKey}] is not defined on entity [{$entityKey}]."]]);
                    }

                    if ($schema->fieldType($fieldKey) === 'computed' || ! $schema->hasColumn($fieldKey)) {
                        throw $this->validation(['fields.'.$entityKey => ["Field [{$fieldKey}] is not exportable on entity [{$entityKey}]."]]);
                    }
                }

                $businessFields = array_values(array_filter(
                    $businessFields,
                    static fn (string $key): bool => in_array($key, $selected, true),
                ));
            }

            $systemColumns = [$schema->primaryKey];

            foreach (self::SYSTEM_COLUMNS as $column) {
                if ($schema->hasColumn($column)) {
                    $systemColumns[] = $column;
                }
            }

            $columns = array_values(array_unique([...$systemColumns, ...$businessFields]));
            // shortcut: rows are buffered in memory for the package; stream to temp files if tenant archives outgrow PHP memory limits.
            $rows = DB::table($schema->qualifiedTable())
                ->where('tenant_id', $tenantId)
                ->orderBy($schema->primaryKey)
                ->select($columns)
                ->cursor();
            $lines = [];
            $count = 0;
            $redacted = $this->redactedValue();

            foreach ($rows as $row) {
                $normalized = $schema->normalizeRow((array) $row);
                $record = [];

                foreach ($columns as $column) {
                    $record[$column] = $normalized[$column] ?? null;
                }

                if ($maskSensitive) {
                    $record = $this->redactor->redact($record);

                    foreach ($sensitiveFields as $fieldKey) {
                        if (array_key_exists($fieldKey, $record)) {
                            $record[$fieldKey] = $redacted;
                        }
                    }
                }

                $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

                if (! is_string($line)) {
                    throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to encode export data.');
                }

                $lines[] = $line;
                $count++;
            }

            $entityData[] = [
                'key' => $schema->entityKey,
                'table' => $schema->table,
                'primary_key' => $schema->primaryKey,
                'columns' => $columns,
                'row_count' => $count,
                'ndjson' => implode("\n", $lines).($lines === [] ? '' : "\n"),
            ];
            $perEntityCounts[$schema->entityKey] = $count;
            $totalRows += $count;
        }

        $manifestEntities = [];

        foreach ($entityData as $entity) {
            $manifestEntities[] = [
                'key' => $entity['key'],
                'table' => $entity['table'],
                'primary_key' => $entity['primary_key'],
                'columns' => $entity['columns'],
                'row_count' => $entity['row_count'],
            ];
        }

        $counts = [
            'entities' => count($entityData),
            'rows' => $totalRows,
            'per_entity' => $perEntityCounts,
        ];
        $manifest = [
            'export_id' => $exportId,
            'tenant_id' => $tenantId,
            'tenant_code' => $tenant->tenant_code,
            'generated_at' => $generatedAt,
            'generated_by' => (int) $user->id,
            'format' => 'ndjson',
            'mask_sensitive' => $maskSensitive,
            'entities' => $manifestEntities,
            'counts' => $counts,
        ];

        $packaged = $this->package($manifest, $entityData);
        $path = 'archives/tenant_'.$tenantId.'/'.$exportId.'.'.$packaged['extension'];
        $disk = 'local';
        $storage = Storage::disk($disk);

        if (! $storage->put($path, $packaged['bytes'])) {
            throw new ArchiveException('ARCHIVE_STORAGE_FAILED', 500, 'Unable to store archive package.');
        }

        $checksum = hash('sha256', $packaged['bytes']);
        $sizeBytes = strlen($packaged['bytes']);
        $auditAfter = [
            'export_id' => $exportId,
            'format' => $packaged['format'],
            'path' => $path,
            'checksum' => $checksum,
            'size_bytes' => $sizeBytes,
            'counts' => $counts,
            'mask_sensitive' => $maskSensitive,
            'entities' => $entities,
        ];

        try {
            $this->logger->log(
                'export',
                'archive',
                $exportId,
                null,
                $auditAfter,
                overrides: ['tenant_id' => $tenantId, 'actor_type' => 'human', 'actor_id' => (int) $user->id],
            );
        } catch (Throwable $exception) {
            $storage->delete($path);

            throw $exception;
        }

        return [
            'export_id' => $exportId,
            'tenant_id' => $tenantId,
            'disk' => $disk,
            'path' => $path,
            'format' => $packaged['format'],
            'checksum' => $checksum,
            'size_bytes' => $sizeBytes,
            'counts' => $counts,
            'mask_sensitive' => $maskSensitive,
            'generated_at' => $generatedAt,
        ];
    }

    /**
     * @param  list<string>  $allKeys
     * @return list<string>
     */
    private function resolveEntities(mixed $option, array $allKeys): array
    {
        if ($option === null) {
            if ($allKeys === []) {
                throw new ArchiveException('ARCHIVE_EMPTY', 422, 'Tenant has no exportable entities.');
            }

            return $allKeys;
        }

        if (! is_array($option) || ! array_is_list($option)) {
            throw $this->validation(['entities' => ['entities must be a list of entity keys.']]);
        }

        if ($option === []) {
            throw $this->validation(['entities' => ['entities must not be empty.']]);
        }

        $entities = [];

        foreach ($option as $key) {
            if (! is_string($key) || ! in_array($key, $allKeys, true)) {
                $label = is_string($key) ? $key : gettype($key);
                throw $this->validation(['entities' => ["Unknown entity [{$label}]."]]);
            }

            if (! in_array($key, $entities, true)) {
                $entities[] = $key;
            }
        }

        return $entities;
    }

    /**
     * @param  list<string>  $entities
     * @return array<string, list<string>>
     */
    private function resolveRequestedFields(mixed $option, array $entities): array
    {
        if ($option === null) {
            return [];
        }

        if (! is_array($option)) {
            throw $this->validation(['fields' => ['fields must map entity keys to lists of field names.']]);
        }

        $requested = [];

        foreach ($option as $entityKey => $fieldList) {
            if (! is_string($entityKey) || ! in_array($entityKey, $entities, true)) {
                $label = is_string($entityKey) ? $entityKey : (string) $entityKey;
                throw $this->validation(['fields' => ["fields references unknown or unselected entity [{$label}]."]]);
            }

            if (! is_array($fieldList) || ! array_is_list($fieldList)) {
                throw $this->validation(['fields.'.$entityKey => ['Field list must be an array of field names.']]);
            }

            $list = [];

            foreach ($fieldList as $fieldKey) {
                if (! is_string($fieldKey) || $fieldKey === '') {
                    throw $this->validation(['fields.'.$entityKey => ['Field names must be non-empty strings.']]);
                }

                $list[] = $fieldKey;
            }

            $requested[$entityKey] = array_values(array_unique($list));
        }

        return $requested;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  list<array{key: string, table: string, primary_key: string, columns: list<string>, row_count: int, ndjson: string}>  $entityData
     * @return array{format: string, extension: string, bytes: string}
     */
    private function package(array $manifest, array $entityData): array
    {
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_string($manifestJson)) {
            throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to encode archive manifest.');
        }

        if (class_exists(ZipArchive::class)) {
            $tmp = tempnam(sys_get_temp_dir(), 'archive_');

            if ($tmp === false) {
                throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to allocate archive temp file.');
            }

            try {
                $zip = new ZipArchive;
                $opened = $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);

                if ($opened !== true) {
                    throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to create archive zip.');
                }

                if (! $zip->addFromString('manifest.json', $manifestJson)) {
                    throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to add manifest to archive.');
                }

                foreach ($entityData as $entity) {
                    if (! $zip->addFromString('data/'.$entity['key'].'.ndjson', $entity['ndjson'])) {
                        throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to add entity data to archive.');
                    }
                }

                if (! $zip->close()) {
                    throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to finalize archive zip.');
                }

                $bytes = file_get_contents($tmp);

                if (! is_string($bytes)) {
                    throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to read archive zip.');
                }
            } finally {
                if (is_file($tmp)) {
                    @unlink($tmp);
                }
            }

            return ['format' => 'zip', 'extension' => 'zip', 'bytes' => $bytes];
        }

        $bundle = [
            'manifest' => $manifest,
            'data' => array_map(static fn (array $entity): array => [
                'key' => $entity['key'],
                'columns' => $entity['columns'],
                'ndjson' => $entity['ndjson'],
            ], $entityData),
        ];
        $bytes = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_string($bytes)) {
            throw new ArchiveException('ARCHIVE_EXPORT_FAILED', 500, 'Unable to encode archive package.');
        }

        return ['format' => 'json', 'extension' => 'json', 'bytes' => $bytes];
    }

    private function assertWritable(int $tenantId, SysUser $user): SysTenant
    {
        if ($user->status !== 'active' || ($user->locked_until !== null && $user->locked_until->isFuture())) {
            throw new ArchiveException('FORBIDDEN', 403, 'User is not active.');
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new ArchiveException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        if ($tenant->status !== 'active') {
            throw new ArchiveException('TENANT_INACTIVE', 403, 'Tenant is not active.');
        }

        return $tenant;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function validation(array $errors): ArchiveException
    {
        return new ArchiveException('ARCHIVE_VALIDATION_FAILED', 422, 'Validation failed.', $errors);
    }

    private function redactedValue(): string
    {
        $value = config('audit.redacted_value', Redactor::DEFAULT_REPLACEMENT);

        return is_string($value) && $value !== '' ? $value : Redactor::DEFAULT_REPLACEMENT;
    }
}
