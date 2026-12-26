<?php

namespace Tests\Unit;

use App\Support\Copyright;
use Tests\TestCase;

class CopyrightTest extends TestCase
{
    public function test_hidden_watermark_decodes_to_expected_url(): void
    {
        $expected = base64_decode('aHR0cHM6Ly9lcmlrLnh5eg==', true);

        $this->assertSame($expected, Copyright::url());
        $this->assertTrue(Copyright::verify((string) $expected));
        $this->assertFalse(Copyright::verify('https://example.com'));
        $this->assertNotSame('', Copyright::sealed());
        $this->assertMatchesRegularExpression('/^ai-industry-copyright:[0-9a-f]{16}$/', Copyright::watermark());
        $this->assertSame(Copyright::watermark(), Copyright::watermark());
    }

    public function test_copyright_source_contains_no_plaintext_url_or_comment_marker(): void
    {
        $source = file_get_contents(app_path('Support/Copyright.php'));
        $this->assertIsString($source);
        $this->assertStringNotContainsString('https://', $source);
        $this->assertStringNotContainsString('erik.xyz', $source);
        $this->assertStringNotContainsString('Copyright (c)', $source);
        $this->assertStringNotContainsString('Invalid copyright', strtolower($source));
    }
}
