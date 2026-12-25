<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $pack_id
 * @property string $version
 * @property string $name
 * @property string $core_version_range
 * @property array<mixed> $manifest
 * @property string $manifest_checksum
 * @property string|null $signature
 * @property string $status
 * @property array<mixed> $counts
 * @property Carbon|null $published_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'pack_id', 'version', 'name', 'core_version_range', 'manifest', 'manifest_checksum',
    'signature', 'status', 'counts', 'published_at',
])]
class PackRegistry extends Model
{
    protected $table = 'core.pack_registry';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'counts' => 'array',
            'published_at' => 'datetime',
        ];
    }
}
