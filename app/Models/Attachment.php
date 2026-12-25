<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $business_type
 * @property int $business_id
 * @property string|null $field_code
 * @property string $filename
 * @property string $mime
 * @property int $size_bytes
 * @property string $storage_driver
 * @property string $storage_path
 * @property int $version
 * @property string $sha256
 * @property string $sensitivity_level
 * @property bool $watermark_flag
 * @property int $uploaded_by
 * @property string $status
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'tenant_id', 'business_type', 'business_id', 'field_code', 'filename', 'mime',
    'size_bytes', 'storage_driver', 'storage_path', 'version', 'sha256',
    'sensitivity_level', 'watermark_flag', 'uploaded_by', 'status',
])]
class Attachment extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $table = 'core.attachment';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'version' => 'integer',
            'watermark_flag' => 'boolean',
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
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(SysUser::class, 'uploaded_by');
    }
}
