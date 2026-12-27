<?php

namespace App\Models;

use Erikwang2013\Encryptable\Encryptable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $code
 * @property string $type
 * @property string $name
 * @property string|null $category
 * @property string|null $contact_name
 * @property string|null $contact_phone
 * @property string|null $contact_email
 * @property string $status
 * @property array<mixed>|null $stats
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'code', 'type', 'name', 'category', 'contact_name', 'contact_phone',
    'contact_email', 'status', 'stats',
])]
class PartnerMaster extends Model
{
    protected $table = 'partner_master';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stats' => 'array',
            'contact_phone' => Encryptable::class,
            'contact_email' => Encryptable::class,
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
