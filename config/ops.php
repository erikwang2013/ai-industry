<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Operations Observability & Health Thresholds
    |--------------------------------------------------------------------------
    |
    | /metrics requires OPS_METRICS_TOKEN to be configured (sent as
    | Authorization: Bearer <token> or X-Metrics-Token). Thresholds feed
    | ops:health-report and the Prometheus endpoint; warnings never block
    | business traffic.
    |
    */

    'metrics_token' => env('OPS_METRICS_TOKEN', ''),

    'heartbeat_required' => (bool) env('OPS_HEARTBEAT_REQUIRED', true),

    'backup_dir' => env('BACKUP_DIR', storage_path('app/backups')),

    'backup_required' => (bool) env('OPS_BACKUP_REQUIRED', env('APP_ENV') === 'production'),

    'drill_report_dir' => env('OPS_DRILL_REPORT_DIR', storage_path('app/drills')),

    'drill_required' => (bool) env('OPS_DRILL_REQUIRED', env('APP_ENV') === 'production'),

    'drill_max_age_hours' => (int) env('OPS_DRILL_MAX_AGE_HOURS', 192),

    'audit_archive_dir' => env('OPS_AUDIT_ARCHIVE_DIR', storage_path('app/audit-archives')),

    // Volumes checked by the disk check (comma-separated); defaults to storage.
    'disk_paths' => array_values(array_filter(array_map(
        static fn (string $path): string => trim($path),
        explode(',', (string) env('OPS_DISK_PATHS', storage_path())),
    ), static fn (string $path): bool => $path !== '')),

    'thresholds' => [
        'queue_backlog' => (int) env('OPS_QUEUE_BACKLOG_WARN', 500),
        'queue_oldest_seconds' => (int) env('OPS_QUEUE_OLDEST_WARN_SECONDS', 600),
        'failed_jobs' => (int) env('OPS_FAILED_JOBS_WARN', 10),
        'outbox_backlog' => (int) env('OPS_OUTBOX_BACKLOG_WARN', 500),
        'outbox_oldest_seconds' => (int) env('OPS_OUTBOX_OLDEST_WARN_SECONDS', 900),
        'heartbeat_stale_seconds' => (int) env('OPS_HEARTBEAT_STALE_SECONDS', 180),
        'backup_age_hours' => (int) env('OPS_BACKUP_AGE_WARN_HOURS', 36),
        'archive_max_age_minutes' => (int) env('OPS_ARCHIVE_MAX_AGE_MINUTES', 30),
        'disk_free_percent' => (float) env('OPS_DISK_FREE_PERCENT_WARN', 10.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | High-growth Table Lifecycle Report
    |--------------------------------------------------------------------------
    |
    | Logical core tables inspected by maintenance:lifecycle-report. retention
    | days are recommendations for archive/prune tasks, not automatic deletes.
    |
    */

    'lifecycle' => [
        'tables' => [
            'operation_log' => ['label' => 'Audit Log B12', 'retention_days' => 1800, 'partitioned' => true],
            'notification_outbox' => ['label' => 'Notification Outbox B9', 'retention_days' => 180, 'partitioned' => false],
            'agent_run' => ['label' => 'Agent Run Records B13', 'retention_days' => 365, 'partitioned' => false],
            'job_run_state' => ['label' => 'Idempotency/Job State B18', 'retention_days' => 90, 'partitioned' => false],
            'approval_record' => ['label' => 'Approval Records B11', 'retention_days' => 1800, 'partitioned' => false],
            'data_request' => ['label' => 'Data Subject Requests B16', 'retention_days' => 1825, 'partitioned' => false],
            'attachment' => ['label' => 'Attachment Metadata B7', 'retention_days' => 1825, 'partitioned' => false],
        ],
        'warn_table_mb' => (int) env('OPS_LIFECYCLE_WARN_TABLE_MB', 1024),
    ],

];
