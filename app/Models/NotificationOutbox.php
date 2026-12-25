<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $rule_id
 * @property string $dedupe_key
 * @property string $recipient_type
 * @property int $recipient_id
 * @property string $channel
 * @property string|null $fallback_channel
 * @property string $template_code
 * @property array<mixed> $payload
 * @property string $status
 * @property Carbon|null $lease_until
 * @property int $retry_count
 * @property Carbon|null $next_retry_at
 * @property string|null $error
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property array<mixed>|null $receipt
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'rule_id', 'dedupe_key', 'recipient_type', 'recipient_id', 'channel',
    'fallback_channel', 'template_code', 'payload', 'status', 'lease_until', 'retry_count',
    'next_retry_at', 'error', 'scheduled_at', 'sent_at', 'delivered_at', 'receipt', 'read_at',
])]
class NotificationOutbox extends Model
{
    protected $table = 'core.notification_outbox';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'retry_count' => 'integer',
            'receipt' => 'array',
            'lease_until' => 'datetime',
            'next_retry_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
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
