<?php

namespace App\Models;

use Erikwang2013\Encryptable\Encryptable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $tenant_code
 * @property string $name
 * @property string $status
 * @property string $timezone
 * @property string $locale
 * @property string|null $data_region
 * @property string|null $current_pack_id
 * @property string|null $current_pack_version
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_code', 'name', 'status', 'timezone', 'locale', 'data_region',
    'current_pack_id', 'current_pack_version', 'contact_name', 'contact_phone', 'contact_email',
])]
class SysTenant extends Model
{
    protected $table = 'core.sys_tenant';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contact_phone' => Encryptable::class,
            'contact_email' => Encryptable::class,
        ];
    }

    /**
     * @return HasMany<SysUser, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(SysUser::class, 'tenant_id');
    }

    /**
     * @return HasMany<SysOrg, $this>
     */
    public function orgs(): HasMany
    {
        return $this->hasMany(SysOrg::class, 'tenant_id');
    }

    /**
     * @return HasMany<SysRole, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(SysRole::class, 'tenant_id');
    }

    /**
     * @return HasMany<TenantPackBinding, $this>
     */
    public function packBindings(): HasMany
    {
        return $this->hasMany(TenantPackBinding::class, 'tenant_id');
    }
}
