<?php

namespace Tests\Feature;

use App\Support\Copyright;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class ReleaseObfuscationTest extends TestCase
{
    private string $output = '';

    protected function tearDown(): void
    {
        if ($this->output !== '' && is_dir($this->output)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->output, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->output);
        }

        parent::tearDown();
    }

    public function test_release_obfuscation_strips_comments_and_writes_encrypted_watermark_manifest(): void
    {
        $this->output = sys_get_temp_dir().'/ai-industry-obfuscated-'.bin2hex(random_bytes(4));
        $script = base_path('scripts/obfuscate-release.php');

        $lines = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '.escapeshellarg($this->output).' 2>&1', $lines, $status);

        $this->assertSame(0, $status, implode("\n", $lines));
        $this->assertFileExists($this->output.'/build-manifest.json');
        $this->assertFileExists($this->output.'/app/Support/Copyright.php');

        $manifest = json_decode((string) file_get_contents($this->output.'/build-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(Copyright::watermark(), $manifest['watermark']);
        $this->assertSame(Copyright::sealed(), $manifest['sealed_copyright']);
        $this->assertSame(hash('sha256', Copyright::url()), $manifest['copyright_sha256']);
        $this->assertGreaterThan(0, $manifest['obfuscated_php_files']);

        $obfuscated = (string) file_get_contents($this->output.'/app/Support/Copyright.php');
        $this->assertStringNotContainsString('https://', $obfuscated);

        foreach (token_get_all($obfuscated) as $token) {
            if (is_array($token)) {
                $this->assertNotContains($token[0], [T_COMMENT, T_DOC_COMMENT]);
            }
        }
    }
}
