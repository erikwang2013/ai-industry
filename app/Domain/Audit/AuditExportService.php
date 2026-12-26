<?php

namespace App\Domain\Audit;

use App\Models\OperationLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * Streams append-only B12 audit rows as NDJSON for compliance export. Callers
 * must authorize admin:audit:read and pass a tenant scope; filters are bounded
 * by date and row limit.
 */
final class AuditExportService
{
    /**
     * @param  array{tenant_id: int, from?: string|null, to?: string|null, action?: string|null, object_type?: string|null, object_id?: string|null, result?: string|null, limit?: int}  $filters
     * @return iterable<int, array<string, mixed>>
     */
    public function export(array $filters): iterable
    {
        $limit = max(1, min(50000, (int) ($filters['limit'] ?? 10000)));

        /** @var Builder<OperationLog> $query */
        $query = OperationLog::query()
            ->where('tenant_id', $filters['tenant_id'])
            ->orderBy('id');

        if (! empty($filters['from'])) {
            $query->where('created_at', '>=', $filters['from']);
        }

        if (! empty($filters['to'])) {
            $query->where('created_at', '<=', $filters['to']);
        }

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }

        if (! empty($filters['object_type'])) {
            $query->where('object_type', $filters['object_type']);
        }

        if (! empty($filters['object_id'])) {
            $query->where('object_id', $filters['object_id']);
        }

        if (! empty($filters['result'])) {
            $query->where('result', $filters['result']);
        }

        $count = 0;

        foreach ($query->cursor() as $log) {
            if ($count >= $limit) {
                break;
            }

            $count++;

            yield $this->map($log);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function map(OperationLog $log): array
    {
        return [
            'id' => (int) $log->id,
            'tenant_id' => (int) $log->tenant_id,
            'actor_type' => $log->actor_type,
            'actor_id' => $log->actor_id,
            'terminal' => $log->terminal,
            'action' => $log->action,
            'object_type' => $log->object_type,
            'object_id' => $log->object_id,
            'before_json' => $log->before_json,
            'after_json' => $log->after_json,
            'request_id' => $log->request_id,
            'pack_id' => $log->pack_id,
            'pack_version' => $log->pack_version,
            'related_approval_id' => $log->related_approval_id,
            'business_no' => $log->business_no,
            'result' => $log->result,
            'reason' => $log->reason,
            'ip' => $log->ip,
            'created_at' => $log->created_at->toIso8601String(),
        ];
    }
}
