<?php

namespace Tests\Feature;

use App\Domain\Audit\AuditContext;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\PackPublishException;
use App\Domain\Pack\PackPublishResult;
use App\Domain\Pack\PackValidationException;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use FilesystemIterator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class PackPublishTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }

        $this->tempDirs = [];

        parent::tearDown();
    }

    public function test_publish_cli_writes_b4_row_and_platform_audit(): void
    {
        $this->app->make(AuditContext::class)->setTenantId(5)->setPack('OTHER', '9.9.9');

        $exit = Artisan::call('pack:publish', ['path' => $this->fixturePath(), '--pack-version' => '1.0.0']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Pack MOLD v1.0.0 published.', $output);
        $this->assertStringContainsString('Status: published', $output);
        $this->assertStringContainsString('Checksum: ', $output);

        $manifest = $this->app->make(PackManifestValidator::class)
            ->validate($this->fixturePath())
            ->requireManifest();

        $row = PackRegistry::query()->where('pack_id', 'MOLD')->where('version', '1.0.0')->firstOrFail();
        $this->assertSame('模具行业包', $row->name);
        $this->assertSame('>=1.0.0 <2.0.0', $row->core_version_range);
        $this->assertSame($manifest->manifestChecksum, $row->manifest_checksum);
        $this->assertSame('published', $row->status);
        $this->assertNull($row->signature);
        $this->assertNotNull($row->published_at);
        $this->assertEquals(
            ['tables' => 1, 'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1, 'dashboards' => 1],
            $row->counts,
        );
        $this->assertEquals($manifest->document(), $row->manifest);
        $this->assertArrayNotHasKey('signature', $row->manifest);
        $this->assertSame('mold_no', $row->manifest['main_object']['key']);

        $logs = OperationLog::query()
            ->where('action', 'publish')
            ->where('object_type', 'pack_registry')
            ->get();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertSame(0, $log->tenant_id);
        $this->assertSame('system', $log->actor_type);
        $this->assertNull($log->actor_id);
        $this->assertSame('service', $log->terminal);
        $this->assertSame('success', $log->result);
        $this->assertSame((string) $row->id, $log->object_id);
        $this->assertNull($log->before_json);
        $this->assertSame('MOLD', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertSame('published', $log->after_json['status']);
        $this->assertSame($manifest->manifestChecksum, $log->after_json['manifest_checksum']);
        $this->assertSame($row->id, $log->after_json['id']);
    }

    public function test_publish_json_output_idempotence_and_pack_id_resolution(): void
    {
        config(['pack.packs_path' => base_path('tests/Fixtures/packs')]);

        $exit = Artisan::call('pack:publish', ['path' => 'MOLD', '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertTrue($payload['published']);
        $this->assertTrue($payload['valid']);
        $this->assertSame(PackPublishResult::OUTCOME_PUBLISHED, $payload['outcome']);
        $this->assertSame('MOLD', $payload['pack_id']);
        $this->assertSame('1.0.0', $payload['version']);
        $this->assertSame('published', $payload['status']);
        $this->assertNull($payload['signature']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $payload['manifest_checksum']);
        $this->assertIsInt($payload['registry_id']);
        $this->assertIsString($payload['published_at']);
        $this->assertSame(1, $payload['counts']['tables']);

        $exit = Artisan::call('pack:publish', ['path' => 'MOLD', '--json' => true]);
        $again = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertTrue($again['published']);
        $this->assertSame(PackPublishResult::OUTCOME_IDEMPOTENT, $again['outcome']);
        $this->assertSame($payload['registry_id'], $again['registry_id']);
        $this->assertSame($payload['manifest_checksum'], $again['manifest_checksum']);
        $this->assertSame(1, PackRegistry::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'publish')->count());
    }

    public function test_republishing_same_version_with_different_checksum_is_rejected(): void
    {
        Artisan::call('pack:publish', ['path' => $this->fixturePath(), '--pack-version' => '1.0.0']);
        $original = PackRegistry::query()->firstOrFail();

        $copy = $this->copyPack();
        $this->updateYaml($copy, 'manifest.yaml', static function (array $manifest): array {
            $manifest['name'] = '模具行业包改名';

            return $manifest;
        });

        $exit = Artisan::call('pack:publish', ['path' => $copy, '--pack-version' => '1.0.0', '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertFalse($payload['published']);
        $this->assertSame('PACK_CHECKSUM_MISMATCH', $payload['error_code']);

        $exit = Artisan::call('pack:publish', ['path' => $copy, '--pack-version' => '1.0.0']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('PACK_CHECKSUM_MISMATCH', Artisan::output());

        $this->assertSame(1, PackRegistry::query()->count());
        $row = PackRegistry::query()->firstOrFail();
        $this->assertSame($original->manifest_checksum, $row->manifest_checksum);
        $this->assertSame('模具行业包', $row->name);
        $this->assertSame(1, OperationLog::query()->where('action', 'publish')->count());

        $caught = null;

        try {
            $this->app->make(PackPublisher::class)->publish($copy, '1.0.0');
        } catch (PackPublishException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PackPublishException::class, $caught);
        $this->assertSame('PACK_CHECKSUM_MISMATCH', $caught->errorCode);
    }

    public function test_publish_version_option_must_match_manifest_version(): void
    {
        $exit = Artisan::call('pack:publish', ['path' => $this->fixturePath(), '--pack-version' => '2.0.0', '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertFalse($payload['published']);
        $this->assertSame('PACK_VERSION_MISMATCH', $payload['error_code']);
        $this->assertSame(0, PackRegistry::query()->count());
        $this->assertSame(0, OperationLog::query()->count());
    }

    public function test_invalid_pack_is_not_published(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', static function (array $manifest): array {
            $manifest['pack_id'] = 'bad';

            return $manifest;
        });

        $exit = Artisan::call('pack:publish', ['path' => $dir, '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertFalse($payload['published']);
        $this->assertFalse($payload['valid']);
        $this->assertContains('PK-001', array_column($payload['errors'], 'code'));
        $this->assertSame(0, PackRegistry::query()->count());
        $this->assertSame(0, OperationLog::query()->count());

        $exit = Artisan::call('pack:publish', ['path' => $dir]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Pack validation failed; nothing was published.', $output);
        $this->assertStringContainsString('[PK-001] manifest.pack_id:', $output);

        $caught = null;

        try {
            $this->app->make(PackPublisher::class)->publish($dir);
        } catch (PackValidationException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PackValidationException::class, $caught);
        $this->assertContains('PK-001', $caught->result->errorCodes());
    }

    public function test_non_published_row_with_same_checksum_is_promoted_and_audited(): void
    {
        $manifest = $this->app->make(PackManifestValidator::class)
            ->validate($this->fixturePath())
            ->requireManifest();

        $row = PackRegistry::create([
            'pack_id' => $manifest->packId,
            'version' => $manifest->version,
            'name' => $manifest->name,
            'core_version_range' => $manifest->coreVersionRange,
            'manifest' => $manifest->document(),
            'manifest_checksum' => $manifest->manifestChecksum,
            'signature' => null,
            'status' => 'validated',
            'counts' => $manifest->counts,
            'published_at' => null,
        ]);

        $result = $this->app->make(PackPublisher::class)->publishManifest($manifest);

        $this->assertSame(PackPublishResult::OUTCOME_PUBLISHED, $result->outcome);
        $this->assertSame($row->id, $result->registry->id);

        $row->refresh();
        $this->assertSame('published', $row->status);
        $this->assertNotNull($row->published_at);
        $this->assertSame(1, PackRegistry::query()->count());

        $log = OperationLog::query()->where('action', 'publish')->firstOrFail();
        $this->assertSame('validated', $log->before_json['status']);
        $this->assertSame('published', $log->after_json['status']);
        $this->assertSame('validated', $log->before_json['status']);
        $this->assertSame((string) $row->id, $log->object_id);
    }

    public function test_signature_is_persisted_on_b4_but_excluded_from_manifest_json_and_checksum(): void
    {
        $unsigned = $this->app->make(PackManifestValidator::class)
            ->validate($this->fixturePath())
            ->requireManifest();

        $signedCopy = $this->copyPack();
        $this->updateYaml($signedCopy, 'manifest.yaml', static function (array $manifest): array {
            $manifest['signature'] = 'sig-abc';

            return $manifest;
        });

        $exit = Artisan::call('pack:publish', ['path' => $signedCopy, '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertSame('sig-abc', $payload['signature']);
        $this->assertSame($unsigned->manifestChecksum, $payload['manifest_checksum']);

        $row = PackRegistry::query()->firstOrFail();
        $this->assertSame('sig-abc', $row->signature);
        $this->assertArrayNotHasKey('signature', $row->manifest);
        $this->assertSame($unsigned->manifestChecksum, $row->manifest_checksum);
    }

    public function test_publishing_deprecated_version_is_rejected_without_audit(): void
    {
        $manifest = $this->app->make(PackManifestValidator::class)
            ->validate($this->fixturePath())
            ->requireManifest();

        $row = PackRegistry::create([
            'pack_id' => $manifest->packId,
            'version' => $manifest->version,
            'name' => $manifest->name,
            'core_version_range' => $manifest->coreVersionRange,
            'manifest' => $manifest->document(),
            'manifest_checksum' => $manifest->manifestChecksum,
            'signature' => null,
            'status' => 'deprecated',
            'counts' => $manifest->counts,
            'published_at' => now()->subDay(),
        ]);
        $publishedAt = $row->published_at?->toIso8601String();

        $caught = null;

        try {
            $this->app->make(PackPublisher::class)->publishManifest($manifest);
        } catch (PackPublishException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(PackPublishException::class, $caught);
        $this->assertSame('PACK_VERSION_DEPRECATED', $caught->errorCode);

        $exit = Artisan::call('pack:publish', ['path' => $this->fixturePath(), '--json' => true]);
        $payload = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $exit);
        $this->assertFalse($payload['published']);
        $this->assertSame('PACK_VERSION_DEPRECATED', $payload['error_code']);

        $row->refresh();
        $this->assertSame('deprecated', $row->status);
        $this->assertSame($publishedAt, $row->published_at?->toIso8601String());
        $this->assertSame(1, PackRegistry::query()->count());
        $this->assertSame(0, OperationLog::query()->count());
    }

    public function test_publish_output_preserves_formatter_tags_in_pack_values(): void
    {
        $dir = $this->copyPack();
        $this->updateYaml($dir, 'manifest.yaml', static function (array $manifest): array {
            $manifest['name'] = '<info>MOLD</info> Pack';

            return $manifest;
        });

        $exit = Artisan::call('pack:publish', ['path' => $dir, '--json' => true]);
        $output = Artisan::output();
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exit);
        $this->assertTrue($payload['published']);
        $this->assertSame('<info>MOLD</info> Pack', $payload['name']);
        $this->assertStringContainsString('<info>MOLD</info> Pack', $output);

        $invalid = $this->copyPack();
        $this->updateYaml($invalid, 'manifest.yaml', static function (array $manifest): array {
            $manifest['<info>bad</info>'] = true;

            return $manifest;
        });

        $exit = Artisan::call('pack:publish', ['path' => $invalid]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('manifest.<info>bad</info>', $output);

        $exit = Artisan::call('pack:publish', ['path' => $invalid, '--json' => true]);
        $output = Artisan::output();
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $exit);
        $this->assertFalse($payload['published']);
        $this->assertStringContainsString('<info>bad</info>', $output);
    }

    private function fixturePath(): string
    {
        return base_path('tests/Fixtures/packs/MOLD');
    }

    private function copyPack(): string
    {
        $source = $this->fixturePath();
        $target = sys_get_temp_dir().'/ai-pack-'.bin2hex(random_bytes(6));
        $this->tempDirs[] = $target;
        mkdir($target, 0777, true);

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $dest = $target.'/'.$relative;

            if ($item->isDir()) {
                mkdir($dest, 0777, true);
            } else {
                copy($item->getPathname(), $dest);
            }
        }

        return $target;
    }

    private function updateYaml(string $dir, string $file, callable $mutate): void
    {
        $path = $dir.'/'.$file;
        $doc = Yaml::parseFile($path);
        $doc = $mutate($doc);
        file_put_contents($path, Yaml::dump($doc, 8, 2));
    }

    private function removeDirectory(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);

            return;
        }

        if (! is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir.'/'.$entry;

            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($dir);
    }
}
