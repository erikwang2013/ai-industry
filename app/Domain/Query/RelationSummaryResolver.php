<?php

namespace App\Domain\Query;

use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;

/**
 * Resolves reference fields on a masked record into safe summaries
 * {entity, id, label}. Reference targets must be the tenant's own users or a
 * readable manifest entity within the actor's data scope; hidden or
 * sensitive label fields are never used, and failures degrade to omitted
 * entries rather than leaking or erroring the detail request.
 */
class RelationSummaryResolver
{
    private const PREFERRED_LABELS = ['name', 'title', 'mold_no', 'label', 'code'];

    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly QuerySql $sql,
        private readonly FieldMasker $masker,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @param  array<string, mixed>  $record  Masked record values.
     * @return array<string, array{entity: string, id: int, label: string}>
     */
    public function resolve(SysUser $user, EntitySchema $schema, array $record): array
    {
        $summaries = [];

        foreach ($schema->fields as $key => $definition) {
            if (($definition['type'] ?? null) !== 'reference' || ! array_key_exists($key, $record)) {
                continue;
            }
            $ref = $definition['ref'] ?? null;
            if (! is_string($ref) || $ref === '') {
                continue;
            }
            $id = $this->numericId($record[$key]);
            if ($id === null) {
                continue;
            }
            $summary = $ref === 'sys_user'
                ? $this->resolveUser($user, $id)
                : $this->resolveEntity($user, $schema->tenantId, $ref, $id);
            if ($summary !== null) {
                $summaries[$key] = $summary;
            }
        }

        return $summaries;
    }

    /**
     * @return array{entity: string, id: int, label: string}|null
     */
    private function resolveUser(SysUser $user, int $id): ?array
    {
        $row = DB::table('core.sys_user')
            ->select(['id', 'name', 'username'])
            ->where('tenant_id', (int) $user->tenant_id)
            ->where('id', $id)
            ->where('status', 'active')
            ->first();

        if ($row === null) {
            return null;
        }

        $data = (array) $row;
        $name = is_string($data['name'] ?? null) && trim($data['name']) !== '' ? $data['name'] : null;
        $username = is_string($data['username'] ?? null) ? $data['username'] : '';
        $label = $name ?? $username;
        if ($label === '') {
            return null;
        }

        return ['entity' => 'sys_user', 'id' => $id, 'label' => $label];
    }

    /**
     * @return array{entity: string, id: int, label: string}|null
     */
    private function resolveEntity(SysUser $user, int $tenantId, string $ref, int $id): ?array
    {
        if (! QueryDsl::isIdentifier($ref)) {
            return null;
        }

        try {
            $schema = $this->schemas->load($tenantId, $ref);
        } catch (RecordException) {
            return null;
        }

        if (! $this->permissions->can($user, "entity:{$ref}:read", $ref, null, ['entity' => $ref, 'kind' => 'entity'])) {
            return null;
        }

        $allowed = QueryDsl::allowedColumns($schema);
        $labelField = $this->labelField($user, $schema, $allowed);
        if ($labelField === null) {
            return null;
        }

        $builder = DB::table($schema->qualifiedTable())
            ->select([$schema->primaryKey, $labelField])
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $id)
            ->where('record_status', 'active');
        $this->sql->applyScope($builder, $schema, $allowed, ['user' => $user], $tenantId);

        $row = $builder->first();
        if ($row === null) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = (array) $row;
        $normalized = $schema->normalizeRow($data);
        $value = $normalized[$labelField] ?? null;
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $label = trim((string) $value);
        if ($label === '') {
            return null;
        }

        return ['entity' => $ref, 'id' => $id, 'label' => $label];
    }

    /**
     * @param  array<string, array{type: string, def: array<string, mixed>}>  $allowed
     */
    private function labelField(SysUser $user, EntitySchema $schema, array $allowed): ?string
    {
        $visible = [];
        $probe = [];
        foreach (array_keys($allowed) as $key) {
            if ($key !== 'tenant_id') {
                $probe[$key] = 'sample';
            }
        }
        if ($probe !== []) {
            $masked = $this->masker->mask($user, $schema->entityKey, $probe, array_values($schema->fields));
            foreach (array_keys($masked) as $key) {
                if (is_string($key)) {
                    $visible[$key] = true;
                }
            }
        }

        foreach (self::PREFERRED_LABELS as $candidate) {
            if (isset($visible[$candidate]) && $this->isTextual($allowed[$candidate] ?? null)) {
                return $candidate;
            }
        }

        foreach ($allowed as $key => $meta) {
            if ($key === 'tenant_id' || ! isset($visible[$key]) || ! $this->isTextual($meta)) {
                continue;
            }
            if (QueryDsl::isSensitive($meta['def']) || preg_match('/secret|password|token|hash/i', $key) === 1) {
                continue;
            }

            return $key;
        }

        return null;
    }

    /**
     * @param  array{type: string, def: array<string, mixed>}|null  $meta
     */
    private function isTextual(?array $meta): bool
    {
        return $meta !== null && in_array($meta['type'], ['string', 'text', 'enum'], true);
    }

    private function numericId(mixed $value): ?int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return null;
    }
}
