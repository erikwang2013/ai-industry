<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $scope
 * @property string|null $pack_id
 * @property string $config_key
 * @property array<mixed> $value_json
 * @property string|null $description
 * @property int $version
 * @property Carbon|null $effective_at
 * @property int $updated_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'scope', 'pack_id', 'config_key', 'value_json', 'description', 'version',
    'effective_at', 'updated_by',
])]
class SysConfig extends Model
{
    protected $table = 'core.sys_config';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value_json' => 'array',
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
    public function updater(): BelongsTo
    {
        return $this->belongsTo(SysUser::class, 'updated_by');
    }
}
