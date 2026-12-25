<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $pack_id
 * @property string $override_type
 * @property string $target_ref
 * @property array<mixed> $override_json
 * @property int $version
 * @property string $status
 * @property int|null $approved_by
 * @property Carbon|null $effective_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'pack_id', 'override_type', 'target_ref', 'override_json', 'version',
    'status', 'approved_by', 'effective_at',
])]
class TenantPackOverride extends Model
{
    protected $table = 'core.tenant_pack_override';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'override_json' => 'array',
            'version' => 'integer',
            'effective_at' => 'datetime',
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
        return $this->belongsTo(SysUser::class, 'approved_by');
    }
}
