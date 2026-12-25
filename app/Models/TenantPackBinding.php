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
 * @property string $pack_version
 * @property string $binding_status
 * @property string $schema_name
 * @property array<mixed>|null $config_snapshot
 * @property Carbon|null $installed_at
 * @property Carbon|null $activated_at
 * @property Carbon|null $archived_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'pack_id', 'pack_version', 'binding_status', 'schema_name',
    'config_snapshot', 'installed_at', 'activated_at', 'archived_at',
])]
class TenantPackBinding extends Model
{
    protected $table = 'core.tenant_pack_binding';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'config_snapshot' => 'array',
            'installed_at' => 'datetime',
            'activated_at' => 'datetime',
            'archived_at' => 'datetime',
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
