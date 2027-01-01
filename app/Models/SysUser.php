<?php

namespace App\Models;

use Erikwang2013\Encryptable\Encryptable;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int|null $org_id
 * @property string $username
 * @property string $name
 * @property string|null $mobile
 * @property string|null $email
 * @property array<mixed>|null $platform_accounts
 * @property string $password_hash
 * @property bool $must_change_password
 * @property int $failed_attempts
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property string $status
 * @property bool $mfa_enabled
 * @property string|null $mfa_secret
 * @property array<mixed>|null $mfa_recovery_codes
 * @property Carbon|null $mfa_confirmed_at
 * @property int|null $mfa_last_used_step
 * @property string|null $locale
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'org_id', 'username', 'name', 'mobile', 'email', 'platform_accounts',
    'password_hash', 'must_change_password', 'failed_attempts', 'locked_until', 'last_login_at',
    'last_login_ip', 'status', 'mfa_enabled', 'mfa_secret', 'mfa_recovery_codes', 'mfa_confirmed_at', 'mfa_last_used_step',
    'locale',
])]
#[Hidden(['password_hash', 'mfa_secret', 'mfa_recovery_codes'])]
class SysUser extends Model implements Authenticatable, FilamentUser
{
    use AuthenticatableTrait, HasApiTokens;

    protected $table = 'sys_user';

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->status === 'active'
            && ($this->locked_until === null || $this->locked_until->isPast());
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getRememberTokenName(): ?string
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform_accounts' => 'array',
            'must_change_password' => 'boolean',
            'mfa_enabled' => 'boolean',
            'mfa_secret' => 'encrypted',
            'mfa_recovery_codes' => 'array',
            'mfa_confirmed_at' => 'datetime',
            'mfa_last_used_step' => 'integer',
            'failed_attempts' => 'integer',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'mobile' => Encryptable::class,
            'email' => Encryptable::class,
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
     * @return BelongsTo<SysOrg, $this>
     */
    public function org(): BelongsTo
    {
        return $this->belongsTo(SysOrg::class, 'org_id');
    }

    /**
     * @return BelongsToMany<SysRole, $this, SysUserRole>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(SysRole::class, 'sys_user_role', 'user_id', 'role_id')
            ->using(SysUserRole::class)
            ->withPivot('tenant_id')
            ->withTimestamps();
    }

    /**
     * @return HasMany<NotificationPreference, $this>
     */
    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(NotificationPreference::class, 'user_id');
    }

    /**
     * @return HasMany<SysUserPasswordHistory, $this>
     */
    public function passwordHistory(): HasMany
    {
        return $this->hasMany(SysUserPasswordHistory::class, 'user_id');
    }
}
