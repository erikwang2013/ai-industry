<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Pack Source Directory
    |--------------------------------------------------------------------------
    |
    | Base directory used when a command or loader receives a pack id instead
    | of a filesystem path (e.g. "MOLD" -> packs/mold).
    |
    */

    'packs_path' => env('PACKS_PATH', base_path('packs')),

    /*
    |--------------------------------------------------------------------------
    | Validation Whitelists and Limits
    |--------------------------------------------------------------------------
    */

    'schema_compat' => ['postgres16'],

    'limits' => [
        'tables' => (int) env('PACK_LIMIT_TABLES', 80),
        'forms' => (int) env('PACK_LIMIT_FORMS', 200),
        'automations' => (int) env('PACK_LIMIT_AUTOMATIONS', 200),
        'agents' => (int) env('PACK_LIMIT_AGENTS', 20),
        'dashboards' => (int) env('PACK_LIMIT_DASHBOARDS', 50),
    ],

    'capabilities' => [
        'approval',
        'notification',
        'attachment',
        'dashboard',
        'agent',
        'import',
        'schedule',
        'archive',
        'audit',
        'dictionary',
        'coding_rule',
        'work_calendar',
        'partner_master',
        'data_request',
        'state_machine',
    ],

    'archetypes' => ['executive', 'domain_admin', 'operator', 'observer', 'system_admin'],

    'entries' => ['pc', 'h5'],

    'field_types' => [
        'string', 'text', 'integer', 'bigint', 'decimal', 'boolean',
        'date', 'datetime', 'enum', 'reference', 'attachment', 'json', 'computed',
    ],

    'automation_triggers' => ['event', 'schedule', 'manual'],

    'automation_actions' => [
        'create_record', 'update_record', 'transition', 'notify', 'create_approval',
        'create_task', 'invoke_agent', 'update_ai_field', 'call_webhook',
    ],

    'allow_webhook_automation' => false,

    'dashboard_query_keys' => [
        'entity', 'group_by', 'aggregate', 'filter', 'order', 'order_by', 'limit', 'count', 'field',
        'aggregates', 'filters', 'time_field', 'date_from', 'date_to',
    ],

    'migration_steps' => [
        'add_column', 'add_index', 'create_index', 'alter_column_nullable', 'add_dictionary_item', 'data_map',
    ],

    'agent_write_tools' => [
        'update_ai_field',
        'update_ai_impact_summary',
        'create_outbox_notification',
        'update_project_ai_summary',
        'create_ai_summary',
        'create_ai_report',
        'create_ai_suggestion',
        'create_ai_draft',
        'create_ai_risk',
    ],

    'builtin_validations' => [
        'all_children_completed',
        'has_attachment',
        'attachment_required',
        'date_order',
        'plan_finish_gte_plan_start',
        'quantity_within_parent',
        'unique_per_parent',
        'required_fields',
    ],

    'builtin_guards' => ['all_children_completed', 'has_attachment', 'not_frozen'],

];
