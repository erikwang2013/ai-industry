<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $op_type
 * @property string|null $from_pack_id
 * @property string|null $from_version
 * @property string $to_pack_id
 * @property string $to_version
 * @property string $status
 * @property array<mixed>|null $preview_report
 * @property array<mixed>|null $migration_log
 * @property int|null $approval_id
 * @property int $requested_by
 * @property int|null $executed_by
 * @property string|null $rollback_point
 * @property string $idempotency_key
 * @property string|null $error_message
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'op_type', 'from_pack_id', 'from_version', 'to_pack_id', 'to_version',
    'status', 'preview_report', 'migration_log', 'approval_id', 'requested_by', 'executed_by',
    'rollback_point', 'idempotency_key', 'error_message', 'started_at', 'finished_at',
])]
class PackOperationRecord extends Model
{
    protected $table = 'core.pack_operation_record';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'preview_report' => 'array',
            'migration_log' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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
     * @return BelongsTo<ApprovalRecord, $this>
     */
    public function approval(): BelongsTo
    {
        return $this->belongsTo(ApprovalRecord::class, 'approval_id');
    }
}
