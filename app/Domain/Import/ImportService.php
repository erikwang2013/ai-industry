<?php

namespace App\Domain\Import;

use App\Domain\Audit\OperationLogger;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Domain\Record\RecordIdempotency;
use App\Domain\Record\RecordService;
use App\Domain\Record\RecordValidationException;
use App\Domain\Record\WriteContext;
use App\Models\SysUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * CSV import tool: template generation, dry-run preview with structured
 * row/field errors and a short-lived signed batch token, and transactional
 * commit through RecordService (one transaction for the whole batch).
 *
 * The import permission is the trust boundary: committed rows are written
 * with a human-attributed WriteContext::onBehalfOf() so per-entity RBAC is
 * not required while B12 audit keeps actor/tenant/pack identity.
 */
class ImportService
{
    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly ImportAnalyzer $analyzer,
        private readonly RecordService $records,
        private readonly RecordIdempotency $idempotency,
        private readonly ImportToken $tokens,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array{
     *     entity: string,
     *     filename: string,
     *     content: string,
     *     headers: list<string>,
     *     fields: list<string>,
     *     required_fields: list<string>
     * }
     */
    public function template(int $tenantId, string $entity): array
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('import', $tenantId);
        $schema = $this->schemas->load($tenantId, $entity);
        $headers = [];
        $fields = [];
        $required = [];

        foreach ($this->analyzer->importableKeys($schema) as $key) {
            $field = $schema->fields[$key];
            $isRequired = ($field['required'] ?? false) === true;
            $headers[] = $isRequired ? $key.'*' : $key;
            $fields[] = $key;

            if ($isRequired) {
                $required[] = $key;
            }
        }

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new ImportException('IMPORT_TEMPLATE_FAILED', 500, 'Unable to build CSV template.');
        }

        try {
            fputcsv($handle, $headers, ',', '"', '');
            rewind($handle);
            $csv = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if (! is_string($csv)) {
            throw new ImportException('IMPORT_TEMPLATE_FAILED', 500, 'Unable to build CSV template.');
        }

        return [
            'entity' => $schema->entityKey,
            'filename' => $schema->entityKey.'_import_template.csv',
            'content' => "\xEF\xBB\xBF".$csv,
            'headers' => $headers,
            'fields' => $fields,
            'required_fields' => $required,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(SysUser $user, string $entity, string $content, ?string $filename = null): array
    {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('import', $tenantId);
        $schema = $this->schemas->load($tenantId, $entity);
        $analysis = $this->analyzer->analyze($schema, $content, $filename);
        $checksum = hash('sha256', $content);
        $canCommit = $analysis['errors'] === [] && $analysis['total_rows'] > 0;
        $batchToken = null;
        $expiresAt = null;

        if ($canCommit) {
            $ttl = $this->tokenTtlMinutes();
            $issued = $this->tokens->issue($tenantId, (int) $user->id, $schema->entityKey, $checksum, $ttl);
            $expires = now()->addMinutes($ttl);
            Cache::put($this->cacheKey($issued['claims']['nonce']), [
                'tenant_id' => $tenantId,
                'user_id' => (int) $user->id,
                'entity' => $schema->entityKey,
                'checksum' => $checksum,
                'content' => $content,
            ], $expires);
            $batchToken = $issued['token'];
            $expiresAt = $expires->toIso8601String();
        }

        $this->logger->log('import.preview', 'import', $schema->entityKey, null, [
            'entity' => $schema->entityKey,
            'checksum' => $checksum,
            'total_rows' => $analysis['total_rows'],
            'valid_rows' => $analysis['valid_rows'],
            'invalid_rows' => $analysis['invalid_rows'],
            'can_commit' => $canCommit,
        ], overrides: $this->schemaOverrides($user, $schema));

        return [
            'entity' => $schema->entityKey,
            'checksum' => $checksum,
            'total_rows' => $analysis['total_rows'],
            'valid_rows' => $analysis['valid_rows'],
            'invalid_rows' => $analysis['invalid_rows'],
            'can_commit' => $canCommit,
            'fields' => $analysis['fields'],
            'errors' => $analysis['errors'],
            'preview' => $analysis['preview'],
            'batch_token' => $batchToken,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(
        SysUser $user,
        ?string $entity,
        ?string $batchToken,
        ?string $content,
        ?string $idempotencyKey,
        ?string $filename = null,
    ): array {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('import', $tenantId);
        $resolvedEntity = $entity === null ? null : trim($entity);

        if ($resolvedEntity === '') {
            $resolvedEntity = null;
        }

        $token = $batchToken === null ? null : trim($batchToken);

        if ($token === '') {
            $token = null;
        }

        $claims = null;

        if ($token !== null) {
            $claims = $this->tokens->parse($token);

            if ($claims['exp'] <= now()->getTimestamp()) {
                throw new ImportException('IMPORT_TOKEN_EXPIRED', 422, 'Import batch token has expired; run preview again.');
            }

            if ($claims['tid'] !== $tenantId || $claims['uid'] !== (int) $user->id) {
                $this->logger->denied(
                    'import.commit',
                    'import',
                    'token_actor_mismatch',
                    null,
                    null,
                    ['entity' => $claims['entity']],
                    overrides: $this->humanOverrides($user),
                );

                throw new ImportException('IMPORT_TOKEN_FORBIDDEN', 403, 'Import batch token does not belong to the current user or tenant.');
            }

            $payload = Cache::get($this->cacheKey($claims['nonce']));

            if (! is_array($payload)
                || ($payload['tenant_id'] ?? null) !== $tenantId
                || ($payload['user_id'] ?? null) !== (int) $user->id
                || ($payload['entity'] ?? null) !== $claims['entity']
                || ($payload['checksum'] ?? null) !== $claims['checksum']
                || ! is_string($payload['content'] ?? null)) {
                throw new ImportException('IMPORT_TOKEN_INVALID', 422, 'Import batch token is invalid or expired; run preview again.');
            }

            if ($content !== null) {
                if (! hash_equals($claims['checksum'], hash('sha256', $content))) {
                    throw new ImportException('IMPORT_CONTENT_MISMATCH', 422, 'Submitted content does not match the previewed batch checksum.');
                }
            } else {
                $content = $payload['content'];
            }

            if ($resolvedEntity !== null && $resolvedEntity !== $claims['entity']) {
                throw new ImportException('IMPORT_ENTITY_MISMATCH', 422, 'Submitted entity does not match the previewed batch entity.');
            }

            $resolvedEntity = $claims['entity'];
        } else {
            if ($resolvedEntity === null) {
                throw new ImportException('IMPORT_ENTITY_REQUIRED', 422, 'entity is required when batch_token is not provided.');
            }

            if ($content === null) {
                throw new ImportException('IMPORT_CONTENT_REQUIRED', 422, 'A CSV file upload (file), csv string or batch_token is required.');
            }
        }

        $schema = $this->schemas->load($tenantId, $resolvedEntity);
        $checksum = hash('sha256', $content);
        $explicitKey = $idempotencyKey === null ? null : trim($idempotencyKey);

        if ($explicitKey === '') {
            $explicitKey = null;
        }

        $effectiveKey = $explicitKey ?? ($claims !== null ? 'token-'.$claims['nonce'] : null);
        $requestHash = RecordIdempotency::hash([
            'operation' => 'import.commit',
            'entity' => $resolvedEntity,
            'checksum' => $checksum,
        ]);

        try {
            return $this->idempotency->run(
                $tenantId,
                'import.commit',
                $effectiveKey,
                $requestHash,
                function () use ($schema, $content, $filename, $checksum, $user): array {
                    $analysis = $this->analyzer->analyze($schema, $content, $filename);
                    $batchId = (string) Str::uuid();

                    if ($analysis['errors'] !== []) {
                        throw ImportException::validationFailed(
                            $schema->entityKey,
                            $checksum,
                            $batchId,
                            $analysis['errors'],
                            $analysis['total_rows'],
                        );
                    }

                    $actor = WriteContext::onBehalfOf($user);
                    $recordIds = [];
                    $total = count($analysis['rows']);

                    foreach ($analysis['rows'] as $entry) {
                        try {
                            $created = $this->records->create($actor, $schema->entityKey, $entry['data']);
                        } catch (RecordValidationException $exception) {
                            throw ImportException::validationFailed(
                                $schema->entityKey,
                                $checksum,
                                $batchId,
                                $this->rowErrorList($entry['row'], $this->analyzer->normalizeFieldErrors($exception->errors)),
                                $total,
                                'Import failed during write; the whole batch was rolled back.',
                            );
                        } catch (RecordException $exception) {
                            throw ImportException::validationFailed(
                                $schema->entityKey,
                                $checksum,
                                $batchId,
                                [['row' => $entry['row'], 'field' => '__row', 'message' => $exception->getMessage()]],
                                $total,
                                'Import failed during write; the whole batch was rolled back.',
                            );
                        }

                        $id = $created['record'][$schema->primaryKey] ?? $created['record']['id'] ?? null;

                        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                            $recordIds[] = (int) $id;
                        }
                    }

                    $counts = ['total' => $total, 'imported' => count($recordIds), 'failed' => 0];
                    $result = [
                        'batch_id' => $batchId,
                        'entity' => $schema->entityKey,
                        'status' => 'completed',
                        'total' => $total,
                        'imported' => count($recordIds),
                        'failed' => 0,
                        'counts' => $counts,
                        'errors' => [],
                        'checksum' => $checksum,
                        'record_ids' => $recordIds,
                    ];

                    $this->logger->log('import.commit', 'import', $batchId, null, [
                        'batch_id' => $batchId,
                        'entity' => $schema->entityKey,
                        'checksum' => $checksum,
                        'counts' => $counts,
                        'imported_record_ids' => $recordIds,
                    ], overrides: $this->schemaOverrides($user, $schema));

                    return $result;
                },
            );
        } catch (ImportException $exception) {
            if ($exception->errorCode === 'IMPORT_VALIDATION_FAILED') {
                $batchId = $exception->errors['batch_id'] ?? null;

                $this->logger->error(
                    'import.commit',
                    'import',
                    'validation_failed',
                    is_string($batchId) ? $batchId : null,
                    null,
                    [
                        'entity' => $schema->entityKey,
                        'checksum' => $checksum,
                        'counts' => $exception->errors['counts'] ?? null,
                        'error_count' => is_array($exception->errors['rows'] ?? null) ? count($exception->errors['rows']) : 0,
                    ],
                    overrides: $this->schemaOverrides($user, $schema),
                );
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, list<string>>  $fieldErrors
     * @return list<array{row: int, field: string, message: string}>
     */
    private function rowErrorList(int $row, array $fieldErrors): array
    {
        $errors = [];

        foreach ($fieldErrors as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = ['row' => $row, 'field' => $field, 'message' => $message];
            }
        }

        return $errors;
    }

    private function positiveConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }

    private function tokenTtlMinutes(): int
    {
        return max(1, $this->positiveConfig('import.token_ttl_minutes', 15));
    }

    private function tenantId(SysUser $user): int
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new ImportException('TENANT_NOT_FOUND', 404, 'User is not bound to a tenant.');
        }

        return $tenantId;
    }

    private function cacheKey(string $nonce): string
    {
        return 'import:batch:'.$nonce;
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int}
     */
    private function humanOverrides(SysUser $user): array
    {
        return [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int, pack_id: string|null, pack_version: string|null}
     */
    private function schemaOverrides(SysUser $user, EntitySchema $schema): array
    {
        return [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
            'pack_id' => $schema->packId,
            'pack_version' => $schema->packVersion,
        ];
    }
}
