<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $dict_code
 * @property string $item_code
 * @property string $item_label
 * @property int $sort
 * @property string $status
 * @property string $source
 * @property string|null $pack_id
 * @property int $referenced_count
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'dict_code', 'item_code', 'item_label', 'sort', 'status', 'source',
    'pack_id', 'referenced_count',
])]
class DictionaryItem extends Model
{
    protected $table = 'core.dictionary_item';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'referenced_count' => 'integer',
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
