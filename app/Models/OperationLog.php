<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Append-only audit log; database triggers reject UPDATE, DELETE and TRUNCATE.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string $actor_type
 * @property int|null $actor_id
 * @property string $terminal
 * @property string $action
 * @property string $object_type
 * @property string|null $object_id
 * @property array<mixed>|null $before_json
 * @property array<mixed>|null $after_json
 * @property string $request_id
 * @property string|null $pack_id
 * @property string|null $pack_version
 * @property int|null $related_approval_id
 * @property string|null $business_no
 * @property string $result
 * @property string|null $reason
 * @property string|null $ip
 * @property Carbon $created_at
 */
#[Fillable([
    'tenant_id', 'actor_type', 'actor_id', 'terminal', 'action', 'object_type', 'object_id',
    'before_json', 'after_json', 'request_id', 'pack_id', 'pack_version', 'related_approval_id',
    'business_no', 'result', 'reason', 'ip',
])]
class OperationLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core.operation_log';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'before_json' => 'array',
            'after_json' => 'array',
        ];
    }

    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('core.operation_log is append-only.');
        }

        return parent::save($options);
    }

    public function delete(): bool
    {
        throw new LogicException('core.operation_log is append-only.');
    }

    /**
     * @return BelongsTo<SysTenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(SysTenant::class, 'tenant_id');
    }
}
