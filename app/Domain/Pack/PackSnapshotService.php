<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackSnapshot;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;
use Throwable;

/**
 * Creates, lists, verifies and restores local pack snapshots (B6 pack_snapshot).
 *
 * Snapshot files are JSON documents under pack-snapshots/tenant_<id>/ with a
 * sha256 checksum over the exact file bytes. Restore verifies the checksum
 * before replacing tenant schema data and core pack metadata.
 */
final class PackSnapshotService
{
    private const FORMAT = 'ai-industry.pack_snapshot.v1';

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private const SNAPSHOT_TYPES = ['json_export', 'schema_dump', 'file_archive'];

    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly PackSnapshotSchemaReader $reader,
        private readonly PackSnapshotSchemaRestorer $restorer,
        private readonly PackSnapshotMetadataStore $metadata,
        private readonly PackInstallSupport $support,
        private readonly OperationLogger $logger,
    ) {}

    public function create(int $tenantId, int $operationId, string $snapshotType = 'json_export'): PackSnapshot
    {
        if (! in_array($snapshotType, self::SNAPSHOT_TYPES, true)) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_INVALID,
                "Snapshot type [{$snapshotType}] is invalid.",
                422,
            );
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }

        $binding = TenantPackBinding::query()->where('tenant_id', $tenantId)->orderByDesc('id')->first();
        $schema = $this->schemas->tenantSchema($tenantId);
        $name = 'pack-snapshots/tenant_'.$tenantId.'/op_'.$operationId.'_'.bin2hex(random_bytes(8)).'.json';
        $this->assertSafePath($tenantId, $name);
        $disk = Storage::disk('local');
        $disk->makeDirectory(dirname($name));
        $fullPath = $disk->path($name);
        $handle = fopen($fullPath, 'wb');

        if ($handle === false) {
            throw new RuntimeException('Snapshot file could not be opened for writing.');
        }

        $hash = hash_init('sha256');
        $write = static function (string $chunk) use ($handle, $hash): void {
            fwrite($handle, $chunk);
            hash_update($hash, $chunk);
        };

        try {
            $head = [
                'format' => self::FORMAT,
                'created_at' => Carbon::now()->toIso8601String(),
                'tenant_id' => $tenantId,
                'operation_id' => $operationId,
                'pack_id' => $binding->pack_id ?? $tenant->current_pack_id,
                'pack_version' => $binding->pack_version ?? $tenant->current_pack_version,
                'schema' => $schema,
                'tenant' => [
                    'status' => $tenant->status,
                    'current_pack_id' => $tenant->current_pack_id,
                    'current_pack_version' => $tenant->current_pack_version,
                ],
            ] + $this->metadata->capture($tenantId) + [
                'schema_exists' => $this->schemas->schemaExists($schema),
            ];
            $headJson = json_encode($head, self::JSON_FLAGS);
            $write(substr($headJson, 0, -1).',"tables":{');

            // shortcut: all schema tables are read into memory before writing; stream table-by-table if tenant data grows large.
            $schemaData = $this->reader->capture($tenantId, $schema, $this->support->adminConnectionName());
            $first = true;

            foreach ($schemaData['tables'] as $table => $def) {
                $segment = ($first ? '' : ',').json_encode($table, self::JSON_FLAGS).':'.json_encode($def, self::JSON_FLAGS);
                $write($segment);
                $first = false;
            }
            $write('}}');
            fflush($handle);
            fclose($handle);
            $handle = null;
            $checksum = hash_final($hash);
            clearstatcache(true, $fullPath);
            $size = (int) filesize($fullPath);
        } catch (Throwable $error) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }

            throw $error;
        }

        return $this->recordSnapshot($tenantId, $operationId, $name, $checksum, $size, $snapshotType);
    }

    public function recordSnapshot(
        int $tenantId,
        int $operationId,
        string $storagePath,
        string $checksum,
        int $sizeBytes,
        string $snapshotType = 'json_export',
    ): PackSnapshot {
        $this->assertSafePath($tenantId, $storagePath);
        $existing = PackSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->where('operation_id', $operationId)
            ->where('storage_path', $storagePath)
            ->orderByDesc('id')
            ->first();

        if ($existing instanceof PackSnapshot) {
            return $existing;
        }

        return PackSnapshot::create([
            'tenant_id' => $tenantId,
            'operation_id' => $operationId,
            'snapshot_type' => $snapshotType,
            'storage_path' => $storagePath,
            'checksum' => $checksum,
            'size_bytes' => $sizeBytes,
            'expires_at' => null,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId): array
    {
        return PackSnapshot::query()
            ->where('tenant_id', $tenantId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (PackSnapshot $row): array => $this->serialize($row))
            ->all();
    }

    public function verify(PackSnapshot|int $snapshot): bool
    {
        try {
            $row = $snapshot instanceof PackSnapshot ? $snapshot : $this->find($snapshot);
            $this->loadVerified($row);

            return true;
        } catch (PackInstallException) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(PackSnapshot|int $snapshot, ?int $actorId = null): array
    {
        $row = $snapshot instanceof PackSnapshot ? $snapshot : $this->find($snapshot);
        $data = $this->loadVerified($row);
        $tenantId = (int) $row->tenant_id;
        $schema = is_string($data['schema'] ?? null) ? $data['schema'] : '';
        $tables = $data['tables'] ?? null;

        if ($schema !== $this->schemas->tenantSchema($tenantId) || ! is_array($tables)) {
            throw new PackInstallException(PackInstallException::PACK_SNAPSHOT_INVALID, 'Snapshot payload is invalid.', 422);
        }

        $schemaExists = ($data['schema_exists'] ?? true) === true;
        $adminConnection = $this->support->adminConnectionName();
        // shortcut: when schema_admin uses a separate connection, schema restore commits independently of core metadata restore.
        $schemaResult = $this->restorer->restore($tenantId, $schema, $schemaExists, $tables, $adminConnection);

        return DB::transaction(function () use ($row, $data, $tenantId, $schemaResult, $actorId): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_snapshot:'.$tenantId]);
            $before = $this->metadata->summary($tenantId);
            $this->metadata->restore($tenantId, $data);
            $after = $this->metadata->summary($tenantId);
            $packId = is_string($data['pack_id'] ?? null) ? $data['pack_id'] : null;
            $packVersion = is_string($data['pack_version'] ?? null) ? $data['pack_version'] : null;
            $overrides = $this->auditOverrides($tenantId, $packId, $packVersion, $actorId);

            $this->logger->log(
                action: 'pack.snapshot.restore',
                objectType: 'pack_snapshot',
                objectId: (string) $row->id,
                before: $before,
                after: $after + [
                    'snapshot_id' => $row->id,
                    'operation_id' => $row->operation_id,
                    'restored_tables' => $schemaResult['tables'],
                    'restored_rows' => $schemaResult['rows'],
                ],
                overrides: $overrides,
            );

            return [
                'ok' => true,
                'snapshot_id' => $row->id,
                'tenant_id' => $tenantId,
                'operation_id' => $row->operation_id,
                'pack_id' => $packId,
                'pack_version' => $packVersion,
                'restored_tables' => $schemaResult['tables'],
                'restored_rows' => $schemaResult['rows'],
                'checksum' => $row->checksum,
            ];
        });
    }

    public function find(int $id): PackSnapshot
    {
        $row = PackSnapshot::query()->find($id);

        if (! $row instanceof PackSnapshot) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_NOT_FOUND,
                "Pack snapshot [{$id}] was not found.",
                404,
            );
        }

        return $row;
    }

    public function findByOperation(int $operationId): ?PackSnapshot
    {
        $row = PackSnapshot::query()->where('operation_id', $operationId)->orderByDesc('id')->first();

        return $row instanceof PackSnapshot ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function serialize(PackSnapshot $row): array
    {
        return [
            'id' => $row->id,
            'tenant_id' => $row->tenant_id,
            'operation_id' => $row->operation_id,
            'snapshot_type' => $row->snapshot_type,
            'storage_path' => $row->storage_path,
            'checksum' => $row->checksum,
            'size_bytes' => $row->size_bytes,
            'expires_at' => $row->expires_at?->toIso8601String(),
            'created_at' => $row->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function loadVerified(PackSnapshot $row): array
    {
        $path = (string) $row->storage_path;
        $this->assertSafePath((int) $row->tenant_id, $path);
        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_NOT_FOUND,
                "Snapshot file for [{$row->id}] was not found.",
                404,
            );
        }

        $fullPath = $disk->path($path);
        $actual = @hash_file('sha256', $fullPath);
        $size = @filesize($fullPath);

        if (! is_string($actual) || ! hash_equals((string) $row->checksum, $actual)
            || ($row->size_bytes > 0 && $size !== $row->size_bytes)) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_CHECKSUM_MISMATCH,
                "Snapshot [{$row->id}] checksum verification failed.",
                409,
            );
        }

        try {
            $decoded = json_decode((string) file_get_contents($fullPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new PackInstallException(PackInstallException::PACK_SNAPSHOT_INVALID, 'Snapshot file is not valid JSON.', 422);
        }

        if (! is_array($decoded)
            || ($decoded['format'] ?? null) !== self::FORMAT
            || ($decoded['tenant_id'] ?? null) !== (int) $row->tenant_id) {
            throw new PackInstallException(PackInstallException::PACK_SNAPSHOT_INVALID, 'Snapshot payload is invalid.', 422);
        }

        return $decoded;
    }

    private function assertSafePath(int $tenantId, string $path): void
    {
        $pattern = '#^pack-snapshots/tenant_'.$tenantId.'/[A-Za-z0-9][A-Za-z0-9._-]*\.json$#';

        if ($path === '' || strlen($path) > 512 || str_contains($path, "\0") || str_contains($path, '\\')
            || str_contains($path, '..') || str_starts_with($path, '/') || preg_match($pattern, $path) !== 1) {
            throw new PackInstallException(PackInstallException::PACK_SNAPSHOT_INVALID, 'Snapshot storage path is invalid.', 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function auditOverrides(int $tenantId, ?string $packId, ?string $packVersion, ?int $actorId): array
    {
        $overrides = ['tenant_id' => $tenantId];

        if ($packId !== null) {
            $overrides['pack_id'] = $packId;
        }
        if ($packVersion !== null) {
            $overrides['pack_version'] = $packVersion;
        }
        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        return $overrides;
    }
}
