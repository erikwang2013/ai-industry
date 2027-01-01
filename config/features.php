<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Business Feature Kill Switches
    |--------------------------------------------------------------------------
    |
    | Every key below is a tenant-scoped kill switch stored in B14 as
    | feature.<key>.enabled (boolean, default true). A global emergency stop is
    | available with FEATURE_<UPPER_KEY>_ENABLED=false and cannot be overridden
    | by a tenant when disabled. Defaults keep all modules enabled.
    |
    */

    'definitions' => [
        'llm' => [
            'name' => 'LLM Model Calls',
            'category' => 'ai',
            'description' => 'Disables LLM chat/connectivity tests and agent model calls; LLM configuration remains viewable and editable.',
        ],
        'automation' => [
            'name' => 'Automation Engine',
            'category' => 'workflow',
            'description' => 'Skips event-driven automation actions and scheduled automation:scan runs.',
        ],
        'notifications' => [
            'name' => 'Notification Delivery',
            'category' => 'notification',
            'description' => 'Stops notification enqueueing, channel delivery, retry/fallback, digest and escalation scans; message center reads stay available.',
        ],
        'agents' => [
            'name' => 'Agent Runs',
            'category' => 'ai',
            'description' => 'Disables scheduled/event/manual AgentRunner execution; agent definitions and versions remain viewable.',
        ],
        'qa' => [
            'name' => 'AI Q&A',
            'category' => 'ai',
            'description' => 'Disables /api/v1/qa/ask and /qa/feedback execution.',
        ],
        'tools' => [
            'name' => 'Agent Tool Gateway',
            'category' => 'ai',
            'description' => 'ToolGateway rejects tool calls with structured FEATURE_DISABLED.',
        ],
        'dashboards' => [
            'name' => 'Dashboard Queries',
            'category' => 'data',
            'description' => 'Dashboard list/data APIs return 503 and DashboardQueryService rejects queries.',
        ],
        'import' => [
            'name' => 'CSV Import',
            'category' => 'data',
            'description' => 'Import template/preview/commit APIs and ImportService reject execution.',
        ],
        'data_requests' => [
            'name' => 'Data Requests B16',
            'category' => 'compliance',
            'description' => 'Data request create/process APIs return 503.',
        ],
        'retention' => [
            'name' => 'Retention Scan',
            'category' => 'compliance',
            'description' => 'retention:scan is skipped and the retention summary API returns 503.',
        ],
        'archive_export' => [
            'name' => 'Archive Export',
            'category' => 'data',
            'description' => 'Archive export package API and ArchiveExportService reject execution.',
        ],
        'archive' => [
            'name' => 'Archive Query & Cleanup',
            'category' => 'data',
            'description' => 'Archive read-only queries, archive status and pack:cleanup-archives reject execution.',
        ],
        'pack_upgrade' => [
            'name' => 'Pack Upgrade & Overrides',
            'category' => 'platform',
            'description' => 'Same-pack upgrade, rollback and override write APIs plus pack:upgrade/rollback/repair reject execution.',
        ],
        'pack_switch' => [
            'name' => 'Controlled Pack Switch',
            'category' => 'platform',
            'description' => 'Controlled switch SW1-SW10 APIs and pack:switch reject execution.',
        ],
        'tenant_init' => [
            'name' => 'Tenant Initialization',
            'category' => 'platform',
            'description' => 'Tenant creation, pack preview/install/params/activate APIs and install jobs reject execution; read-only catalog/reports remain.',
        ],
        'admin_panel' => [
            'name' => 'Filament Admin Panel',
            'category' => 'ui',
            'description' => '/admin returns a 503 maintenance response; APIs and CLI are unaffected.',
        ],
        'h5' => [
            'name' => 'H5/PWA Frontend',
            'category' => 'ui',
            'description' => '/h5 returns a 503 maintenance response; static assets remain.',
        ],
        'backup' => [
            'name' => 'Ops Backup Jobs',
            'category' => 'ops',
            'description' => 'Set BACKUP_ENABLED=0 to disable scripts/ops/backup.sh and the docker backup service.',
        ],
    ],

];
