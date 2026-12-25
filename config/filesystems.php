<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    // Disk used by the ObjectStorage adapter; swap oss/minio freely.
    'object_storage_disk' => env('OBJECT_STORAGE_DISK', 'oss'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        // S3-compatible object storage: erikwang2013/oss (see docker/oss/oss.toml) or MinIO.
        'oss' => [
            'driver' => 's3',
            'key' => env('OSS_ACCESS_KEY_ID'),
            'secret' => env('OSS_SECRET_ACCESS_KEY'),
            'region' => env('OSS_REGION', 'us-east-1'),
            'bucket' => env('OSS_BUCKET'),
            'url' => env('OSS_URL'),
            'endpoint' => env('OSS_ENDPOINT'),
            'use_path_style_endpoint' => filter_var(env('OSS_USE_PATH_STYLE', true), FILTER_VALIDATE_BOOL),
            'throw' => false,
            'report' => false,
        ],

        // S3-compatible MinIO alternative; same contract as the oss disk.
        'minio' => [
            'driver' => 's3',
            'key' => env('MINIO_ACCESS_KEY_ID', env('OSS_ACCESS_KEY_ID')),
            'secret' => env('MINIO_SECRET_ACCESS_KEY', env('OSS_SECRET_ACCESS_KEY')),
            'region' => env('MINIO_REGION', env('OSS_REGION', 'us-east-1')),
            'bucket' => env('MINIO_BUCKET', env('OSS_BUCKET')),
            'url' => env('MINIO_URL', env('OSS_URL')),
            'endpoint' => env('MINIO_ENDPOINT', env('OSS_ENDPOINT')),
            'use_path_style_endpoint' => filter_var(env('MINIO_USE_PATH_STYLE', env('OSS_USE_PATH_STYLE', true)), FILTER_VALIDATE_BOOL),
            'throw' => false,
            'report' => false,
        ],

        // Form attachments stay on the local mounted volume; large design files use the object storage disk.
        'local_attachments' => [
            'driver' => 'local',
            'root' => storage_path('app/attachments'),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
