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
 * @property string $asset_type
 * @property string $asset_key
 * @property string|null $schema_name
 * @property string $checksum
 * @property array<mixed>|null $meta
 * @property Carbon $created_at
 */
#[Fillable([
    'tenant_id', 'pack_id', 'pack_version', 'asset_type', 'asset_key', 'schema_name',
    'checksum', 'meta',
])]
class PackInstalledAsset extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'core.pack_installed_asset';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'meta' => 'array',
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
