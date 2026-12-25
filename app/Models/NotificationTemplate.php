<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $template_code
 * @property string|null $pack_id
 * @property string $channel
 * @property string $title_template
 * @property string $body_template
 * @property array<mixed> $variables_schema
 * @property int $version
 * @property bool $enabled
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'template_code', 'pack_id', 'channel', 'title_template',
    'body_template', 'variables_schema', 'version', 'enabled',
])]
class NotificationTemplate extends Model
{
    protected $table = 'core.notification_template';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'variables_schema' => 'array',
            'version' => 'integer',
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
}
