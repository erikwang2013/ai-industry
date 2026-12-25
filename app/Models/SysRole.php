<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $role_code
 * @property string $name
 * @property string $archetype
 * @property string|null $pack_id
 * @property string|null $pack_version
 * @property array<mixed> $permissions
 * @property array<mixed> $data_scope
 * @property array<mixed>|null $dynamic_rules
 * @property bool $is_readonly
 * @property bool $enabled
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'role_code', 'name', 'archetype', 'pack_id', 'pack_version',
    'permissions', 'data_scope', 'dynamic_rules', 'is_readonly', 'enabled',
])]
class SysRole extends Model
{
    protected $table = 'core.sys_role';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'permissions' => 'array',
            'data_scope' => 'array',
            'dynamic_rules' => 'array',
            'is_readonly' => 'boolean',
            'enabled' => 'boolean',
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
     * @return BelongsToMany<SysUser, $this, SysUserRole>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(SysUser::class, 'core.sys_user_role', 'role_id', 'user_id')
            ->using(SysUserRole::class)
            ->withPivot('tenant_id')
            ->withTimestamps();
    }
}
