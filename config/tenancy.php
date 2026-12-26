<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Tenant Usage & Quotas
    |--------------------------------------------------------------------------
    |
    | Default soft quotas per tenant (0 = unlimited). Tenants can override any
    | metric in B14 config with quota.<metric>. Usage is reported read-only and
    | never blocks business traffic; warn_percent controls warning thresholds.
    |
    */

    'quotas' => [
        'users' => (int) env('TENANT_QUOTA_USERS', 0),
        'roles' => (int) env('TENANT_QUOTA_ROLES', 0),
        'attachments' => (int) env('TENANT_QUOTA_ATTACHMENTS', 0),
        'attachments_mb' => (int) env('TENANT_QUOTA_ATTACHMENTS_MB', 0),
        'operation_logs' => (int) env('TENANT_QUOTA_OPERATION_LOGS', 0),
        'notification_outbox' => (int) env('TENANT_QUOTA_NOTIFICATION_OUTBOX', 0),
        'agent_runs' => (int) env('TENANT_QUOTA_AGENT_RUNS', 0),
    ],

    'quota_warn_percent' => (float) env('TENANT_QUOTA_WARN_PERCENT', 80.0),

];
