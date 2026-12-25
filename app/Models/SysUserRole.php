<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * @property int $user_id
 * @property int $role_id
 * @property int $tenant_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable(['user_id', 'role_id', 'tenant_id'])]
class SysUserRole extends Pivot
{
    protected $table = 'core.sys_user_role';

    protected $primaryKey = null;
}
