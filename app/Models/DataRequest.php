<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $request_type
 * @property string $subject_ref
 * @property string $applicant
 * @property array<mixed> $steps
 * @property int|null $approver_id
 * @property string $status
 * @property Carbon|null $completed_at
 * @property int|null $deletion_proof_attachment_id
 * @property string|null $result
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'request_type', 'subject_ref', 'applicant', 'steps', 'approver_id',
    'status', 'completed_at', 'deletion_proof_attachment_id', 'result',
])]
class DataRequest extends Model
{
    protected $table = 'core.data_request';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'steps' => 'array',
            'completed_at' => 'datetime',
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

    /**
     * @return BelongsTo<Attachment, $this>
     */
    public function deletionProofAttachment(): BelongsTo
    {
        return $this->belongsTo(Attachment::class, 'deletion_proof_attachment_id');
    }
}
