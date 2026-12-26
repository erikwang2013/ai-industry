<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Previous password hashes (one row per successful password change).
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property string $password_hash
 * @property Carbon $created_at
 */
#[Fillable(['tenant_id', 'user_id', 'password_hash'])]
#[Hidden(['password_hash'])]
class SysUserPasswordHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core.sys_user_password_history';

    /**
     * @return BelongsTo<SysUser, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(SysUser::class, 'user_id');
    }
}
