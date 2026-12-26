<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Declarative Range Partitions
    |--------------------------------------------------------------------------
    |
    | Registry of PostgreSQL tables managed by PartitionManager. Each entry is
    | identified as schema.table and declares its partition key, monthly range
    | naming prefix, archive prefix and default partition name. Identifiers are
    | strictly validated before being quoted in DDL.
    |
    */

    'partitions' => [

        'tables' => [
            'core.operation_log' => [
                'strategy' => 'monthly',
                'key' => 'created_at',
                'prefix' => 'operation_log_',
                'archive_prefix' => 'operation_log_archive_',
                'default_partition' => 'operation_log_default',
            ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Partition Pre-creation Window
    |--------------------------------------------------------------------------
    |
    | Number of future months (in addition to the current month) created by
    | `maintenance:partitions --ensure`.
    |
    */

    'months_ahead' => (int) env('MAINTENANCE_PARTITION_MONTHS_AHEAD', 2),

    /*
    |--------------------------------------------------------------------------
    | Storage Capacity Report
    |--------------------------------------------------------------------------
    |
    | warn_table_mb: per-table total size (heap + toast + indexes) warning
    | threshold in MB. top_tables: number of largest tables listed.
    |
    */

    'storage' => [
        'warn_table_mb' => (int) env('MAINTENANCE_STORAGE_WARN_TABLE_MB', 1024),
        'top_tables' => (int) env('MAINTENANCE_STORAGE_TOP_TABLES', 15),
    ],

];
