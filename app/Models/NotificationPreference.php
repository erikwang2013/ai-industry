<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property string $rule_node
 * @property bool $subscribed
 * @property array<mixed>|null $quiet_hours
 * @property string|null $preferred_channel
 * @property string|null $fallback_channel
 * @property string|null $mandatory_note
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'user_id', 'rule_node', 'subscribed', 'quiet_hours',
    'preferred_channel', 'fallback_channel', 'mandatory_note',
])]
class NotificationPreference extends Model
{
    protected $table = 'core.notification_preference';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subscribed' => 'boolean',
            'quiet_hours' => 'array',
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(SysUser::class, 'user_id');
    }
}
