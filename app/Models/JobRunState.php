<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $tenant_id
 * @property string $job_key
 * @property string $run_id
 * @property string|null $idempotency_key
 * @property string|null $request_hash
 * @property array<mixed>|null $response_json
 * @property Carbon|null $expires_at
 * @property string|null $lock_owner
 * @property Carbon|null $lock_expires_at
 * @property string $status
 * @property int $retries
 * @property Carbon|null $last_run_at
 * @property array<mixed>|null $cursor
 * @property array<mixed>|null $payload_summary
 * @property string|null $error
 * @property bool $alert_flag
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'job_key', 'run_id', 'idempotency_key', 'request_hash', 'response_json',
    'expires_at', 'lock_owner', 'lock_expires_at', 'status', 'retries', 'last_run_at',
    'cursor', 'payload_summary', 'error', 'alert_flag',
])]
class JobRunState extends Model
{
    protected $table = 'core.job_run_state';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'response_json' => 'array',
            'cursor' => 'array',
            'payload_summary' => 'array',
            'retries' => 'integer',
            'alert_flag' => 'boolean',
            'expires_at' => 'datetime',
            'lock_expires_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<SysTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(SysTenant::class, 'tenant_id');
    }
}
