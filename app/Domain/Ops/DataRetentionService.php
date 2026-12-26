<?php

namespace App\Domain\Ops;

use App\Models\AgentRun;
use App\Models\JobRunState;
use App\Models\NotificationOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Opt-in pruning for terminal rows in high-growth operational tables. Only
 * terminal statuses past their configured retention window are eligible;
 * audit logs, approvals, data requests and attachments are never pruned here.
 */
final class DataRetentionService
{
    /**
     * @var array<string, array{model: class-string<Model>, statuses: list<string>, timestamp: string, default_days: int}>
     */
    private const RULES = [
        'notification_outbox' => [
            'model' => NotificationOutbox::class,
            'statuses' => ['sent', 'delivered', 'failed', 'cancelled'],
            'timestamp' => 'created_at',
            'default_days' => 180,
        ],
        'agent_run' => [
            'model' => AgentRun::class,
            'statuses' => ['succeeded', 'failed', 'schema_failed', 'blocked'],
            'timestamp' => 'created_at',
            'default_days' => 365,
        ],
        'job_run_state' => [
            'model' => JobRunState::class,
            'statuses' => ['succeeded', 'failed', 'skipped'],
            'timestamp' => 'updated_at',
            'default_days' => 90,
        ],
    ];

    /**
     * @return list<string>
     */
    public static function tables(): array
    {
        return array_keys(self::RULES);
    }

    /**
     * @return array{generated_at: string, confirm: bool, tables: list<array<string, mixed>>, total_candidates: int, total_deleted: int}
     */
    public function run(bool $confirm = false, ?string $onlyTable = null, int $chunkSize = 1000): array
    {
        if ($onlyTable !== null && ! array_key_exists($onlyTable, self::RULES)) {
            throw new InvalidArgumentException('Unsupported prune table ['.$onlyTable.'].');
        }

        $now = CarbonImmutable::now();
        $chunkSize = max(1, min(5000, $chunkSize));
        $tables = [];
        $totalCandidates = 0;
        $totalDeleted = 0;

        foreach (self::RULES as $table => $rule) {
            if ($onlyTable !== null && $table !== $onlyTable) {
                continue;
            }

            $configured = config('ops.lifecycle.tables.'.$table.'.retention_days', $rule['default_days']);
            $days = is_numeric($configured) && (int) $configured > 0 ? (int) $configured : $rule['default_days'];
            $cutoff = $now->subDays($days);
            /** @var class-string<Model> $modelClass */
            $modelClass = $rule['model'];
            $candidates = (int) $modelClass::query()
                ->whereIn('status', $rule['statuses'])
                ->where($rule['timestamp'], '<', $cutoff)
                ->count();
            $deleted = 0;

            if ($confirm && $candidates > 0) {
                while (true) {
                    $ids = $modelClass::query()
                        ->whereIn('status', $rule['statuses'])
                        ->where($rule['timestamp'], '<', $cutoff)
                        ->orderBy('id')
                        ->limit($chunkSize)
                        ->pluck('id')
                        ->all();

                    if ($ids === []) {
                        break;
                    }

                    $deleted += $modelClass::query()->whereIn('id', $ids)->delete();
                }
            }

            $totalCandidates += $candidates;
            $totalDeleted += $deleted;
            $tables[] = [
                'table' => 'core.'.$table,
                'statuses' => $rule['statuses'],
                'timestamp_column' => $rule['timestamp'],
                'retention_days' => $days,
                'cutoff' => $cutoff->toIso8601String(),
                'candidates' => $candidates,
                'deleted' => $deleted,
            ];
        }

        return [
            'generated_at' => $now->toIso8601String(),
            'confirm' => $confirm,
            'tables' => $tables,
            'total_candidates' => $totalCandidates,
            'total_deleted' => $totalDeleted,
        ];
    }
}
