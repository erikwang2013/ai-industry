<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $business_type
 * @property int $business_id
 * @property int $step_no
 * @property int $approver_id
 * @property int|null $original_approver_id
 * @property string $action
 * @property string|null $comment
 * @property string $request_id
 * @property array<mixed>|null $related_ids
 * @property Carbon $acted_at
 * @property Carbon $created_at
 */
#[Fillable([
    'tenant_id', 'business_type', 'business_id', 'step_no', 'approver_id',
    'original_approver_id', 'action', 'comment', 'request_id', 'related_ids', 'acted_at',
])]
class ApprovalRecord extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core.approval_record';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'step_no' => 'integer',
            'related_ids' => 'array',
            'acted_at' => 'datetime',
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
     * @return BelongsTo<SysUser, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(SysUser::class, 'approver_id');
    }
}
