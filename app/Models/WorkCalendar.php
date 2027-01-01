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
 * @property Carbon $date
 * @property bool $is_workday
 * @property string $shift_code
 * @property string|null $start_time
 * @property string|null $end_time
 * @property string $available_hours
 * @property int|null $dept_id
 * @property int|null $equipment_id
 * @property string|null $note
 * @property Carbon|null $deleted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
#[Fillable([
    'tenant_id', 'date', 'is_workday', 'shift_code', 'start_time', 'end_time',
    'available_hours', 'dept_id', 'equipment_id', 'note',
])]
class WorkCalendar extends Model
{
    use SoftDeletes;

    protected $table = 'work_calendar';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'is_workday' => 'boolean',
            'available_hours' => 'decimal:2',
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
