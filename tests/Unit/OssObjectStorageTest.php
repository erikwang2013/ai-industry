<?php

namespace Tests\Unit;

use App\Domain\Storage\ObjectStorage;
use App\Domain\Storage\OssObjectStorage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class OssObjectStorageTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/ai-industry-storage-'.Str::uuid();
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_it_puts_reads_checks_and_deletes_objects(): void
    {
        $disk = Storage::build(['driver' => 'local', 'root' => $this->root, 'throw' => false]);

        if (! $disk instanceof FilesystemAdapter) {
            $this->fail('Expected a FilesystemAdapter instance.');
        }

        $storage = new OssObjectStorage($disk);

        $this->assertFalse($storage->exists('attachments/a.txt'));
        $this->assertNull($storage->get('attachments/a.txt'));

        $this->assertTrue($storage->put('attachments/a.txt', 'hello'));
        $this->assertTrue($storage->exists('attachments/a.txt'));
        $this->assertSame('hello', $storage->get('attachments/a.txt'));

        $this->assertTrue($storage->delete('attachments/a.txt'));
        $this->assertFalse($storage->exists('attachments/a.txt'));
    }

    public function test_container_binding_uses_configured_object_storage_disk(): void
    {
        config([
            'filesystems.object_storage_disk' => 'minio',
            'filesystems.disks.minio' => ['driver' => 'local', 'root' => $this->root, 'throw' => false],
        ]);
        $this->app->forgetInstance(ObjectStorage::class);

        $storage = $this->app->make(ObjectStorage::class);

        $this->assertTrue($storage->put('attachments/minio.txt', 'minio-ok'));
        $this->assertSame('minio-ok', $storage->get('attachments/minio.txt'));
    }

    public function test_it_resolves_and_generates_signed_temporary_urls_without_network(): void
    {
        $storage = $this->app->make(ObjectStorage::class);
        $this->assertInstanceOf(OssObjectStorage::class, $storage);

        $url = $storage->temporaryUrl('attachments/report.pdf', now()->addMinutes(5));

        $this->assertSame('http', parse_url($url, PHP_URL_SCHEME));
        $this->assertSame('oss.test', parse_url($url, PHP_URL_HOST));
        $this->assertSame(9000, parse_url($url, PHP_URL_PORT));
        $this->assertSame('/ai-industry-test/attachments/report.pdf', parse_url($url, PHP_URL_PATH));

        // The SDK derives X-Amz-Expires from expiration - time(), so the
        // signed value can be a few seconds short of 300 across a second tick.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $expires = (int) ($query['X-Amz-Expires'] ?? 0);
        $this->assertGreaterThanOrEqual(290, $expires);
        $this->assertLessThanOrEqual(300, $expires);

        $this->assertStringContainsString('X-Amz-Credential=AKIATESTEXAMPLE', $url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
    }
}
