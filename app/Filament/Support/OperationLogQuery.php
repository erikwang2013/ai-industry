<?php

namespace App\Filament\Support;

use App\Domain\Audit\Redactor;
use App\Models\OperationLog;

/**
 * Tenant-scoped B12 operation log reader for the admin panel. Snapshots are
 * passed through the audit Redactor so sensitive values are never displayed.
 */
final class OperationLogQuery
{
    public function __construct(private readonly Redactor $redactor) {}

    /**
     * @param  array{action?: string, result?: string, date_from?: string, date_to?: string}  $filters
     * @return list<array<string, mixed>>
     */
    public function forObject(int $tenantId, string $objectType, string $objectId, array $filters = [], int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));

        $query = OperationLog::query()
            ->where('tenant_id', $tenantId)
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->orderByDesc('id')
            ->limit($limit);

        $action = trim((string) ($filters['action'] ?? ''));

        if ($action !== '') {
            $query->where('action', $action);
        }

        $result = trim((string) ($filters['result'] ?? ''));

        if (in_array($result, ['success', 'error', 'denied'], true)) {
            $query->where('result', $result);
        }

        $from = $this->date($filters['date_from'] ?? '');

        if ($from !== null) {
            $query->where('created_at', '>=', $from.' 00:00:00');
        }

        $to = $this->date($filters['date_to'] ?? '');

        if ($to !== null) {
            $query->where('created_at', '<=', $to.' 23:59:59');
        }

        $rows = [];

        foreach ($query->get() as $log) {
            $rows[] = [
                'id' => (int) $log->id,
                'created_at' => $log->created_at->format('Y-m-d H:i:s'),
                'action' => (string) $log->action,
                'object_type' => (string) $log->object_type,
                'object_id' => $log->object_id,
                'result' => (string) $log->result,
                'reason' => $log->reason,
                'actor_type' => (string) $log->actor_type,
                'actor_id' => $log->actor_id,
                'terminal' => (string) $log->terminal,
                'ip' => $log->ip,
                'business_no' => $log->business_no,
                'before' => is_array($log->before_json) ? $this->redactor->redact($log->before_json) : null,
                'after' => is_array($log->after_json) ? $this->redactor->redact($log->after_json) : null,
            ];
        }

        return $rows;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year) ? $value : null;
    }
}
