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
 * @property string $def_type
 * @property string $code
 * @property array<mixed> $body_json
 * @property string $checksum
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'pack_id', 'pack_version', 'def_type', 'code', 'body_json', 'checksum',
])]
class PackInstalledDefinition extends Model
{
    protected $table = 'core.pack_installed_definition';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'body_json' => 'array',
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
