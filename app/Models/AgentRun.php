<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $agent_code
 * @property string $trigger_type
 * @property string $trigger_source
 * @property string|null $model
 * @property string|null $prompt_version
 * @property array<mixed> $input_summary
 * @property array<mixed>|null $output_json
 * @property string|null $report_type
 * @property string $status
 * @property string|null $error
 * @property int $token_input
 * @property int $token_output
 * @property string $cost
 * @property string|null $feedback_type
 * @property string|null $feedback_note
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
#[Fillable([
    'tenant_id', 'agent_code', 'trigger_type', 'trigger_source', 'model', 'prompt_version',
    'input_summary', 'output_json', 'report_type', 'status', 'error', 'token_input',
    'token_output', 'cost', 'feedback_type', 'feedback_note', 'started_at', 'finished_at',
])]
class AgentRun extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'agent_run';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'input_summary' => 'array',
            'output_json' => 'array',
            'token_input' => 'integer',
            'token_output' => 'integer',
            'cost' => 'decimal:4',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'created_at' => 'datetime',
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
