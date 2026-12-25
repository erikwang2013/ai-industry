<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $operation_id
 * @property string $snapshot_type
 * @property string $storage_path
 * @property string $checksum
 * @property int $size_bytes
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 */
#[Fillable([
    'tenant_id', 'operation_id', 'snapshot_type', 'storage_path', 'checksum', 'size_bytes',
    'expires_at',
])]
class PackSnapshot extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core.pack_snapshot';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SysTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(SysTenant::class, 'tenant_id');
    }

    /**
     * @return BelongsTo<PackOperationRecord, $this>
     */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(PackOperationRecord::class, 'operation_id');
    }
}
