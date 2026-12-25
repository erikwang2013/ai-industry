<?php

namespace Tests\Unit;

use Tests\TestCase;

class FilesystemConfigTest extends TestCase
{
    public function test_oss_disk_is_configured_as_s3_compatible_object_storage(): void
    {
        $disk = config('filesystems.disks.oss');

        $this->assertIsArray($disk);
        $this->assertSame('s3', $disk['driver']);
        $this->assertSame('http://oss.test:9000', $disk['endpoint']);
        $this->assertSame('AKIATESTEXAMPLE', $disk['key']);
        $this->assertSame('test-secret-key', $disk['secret']);
        $this->assertSame('ai-industry-test', $disk['bucket']);
        $this->assertSame('us-east-1', $disk['region']);
        $this->assertTrue($disk['use_path_style_endpoint']);
    }

    public function test_minio_disk_is_configured_as_s3_compatible_object_storage(): void
    {
        $disk = config('filesystems.disks.minio');

        $this->assertIsArray($disk);
        $this->assertSame('s3', $disk['driver']);
        $this->assertSame('http://oss.test:9000', $disk['endpoint']);
        $this->assertSame('AKIATESTEXAMPLE', $disk['key']);
        $this->assertSame('test-secret-key', $disk['secret']);
        $this->assertSame('ai-industry-test', $disk['bucket']);
        $this->assertSame('us-east-1', $disk['region']);
        $this->assertTrue($disk['use_path_style_endpoint']);
        $this->assertSame('oss', config('filesystems.object_storage_disk'));
    }

    public function test_local_attachments_disk_uses_storage_app_attachments(): void
    {
        $disk = config('filesystems.disks.local_attachments');

        $this->assertIsArray($disk);
        $this->assertSame('local', $disk['driver']);
        $this->assertSame(storage_path('app/attachments'), $disk['root']);
        $this->assertDirectoryExists(storage_path('app/attachments'));
    }

    public function test_env_example_documents_oss_variables(): void
    {
        $env = file_get_contents(base_path('.env.example'));
        $this->assertIsString($env);

        foreach ([
            'OSS_ENDPOINT=',
            'OSS_ACCESS_KEY_ID=',
            'OSS_SECRET_ACCESS_KEY=',
            'OSS_BUCKET=',
            'OSS_REGION=',
            'OSS_USE_PATH_STYLE=',
            'OBJECT_STORAGE_DISK=',
            'MINIO_ENDPOINT=',
            'MINIO_ACCESS_KEY_ID=',
            'MINIO_SECRET_ACCESS_KEY=',
            'MINIO_BUCKET=',
            'MINIO_REGION=',
            'MINIO_USE_PATH_STYLE=',
        ] as $line) {
            $this->assertStringContainsString($line, $env);
        }
    }
}
