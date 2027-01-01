<?php

namespace Tests\Feature;

use App\Domain\Pack\PackManifestValidator;
use Illuminate\Filesystem\Filesystem;
use Tests\TestCase;

class PackScanValidationTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            (new Filesystem)->deleteDirectory($dir);
        }

        $this->dirs = [];
        parent::tearDown();
    }

    public function test_every_pack_schedule_scan_resolves_against_a_pack_entity(): void
    {
        $result = $this->app->make(PackManifestValidator::class)->validate(base_path('packs/text'));
        $this->assertTrue($result->isValid(), json_encode($result->toArray()['errors'], JSON_UNESCAPED_UNICODE));
    }

    public function test_unknown_builtin_and_inline_schedule_scans_are_validated(): void
    {
        $this->assertPackError('scan: sample_pending', 'Unknown scan [sample_pending]');
        $this->assertPackError('scan: purchase_due', 'targets entity [purchase_order]');
        $this->assertPackError(
            "scan:\n        entity: mold_project\n        time_field: missing_field",
            'time_field',
        );
        $this->assertPackError(
            "scan:\n        entity: ghost_entity\n        time_field: due_date",
            'scan entity',
        );
        $this->assertPackError(
            "scan:\n        entity: mold_project\n        time_field: due_date\n        filters:\n          ghost_field: x",
            'unknown field [ghost_field]',
        );
    }

    private function assertPackError(string $rule, string $needle): void
    {
        $dir = $this->copyFixture();
        $manifest = (string) file_get_contents($dir.'/manifest.yaml');
        file_put_contents($dir.'/manifest.yaml', str_replace('  automations: 2', '  automations: 3', $manifest));

        $automations = rtrim((string) file_get_contents($dir.'/automations.yaml'))."\n";
        $automations .= "  - code: A3\n    name: 扫描校验\n    trigger:\n      type: schedule\n      cron: \"0 9 * * *\"\n      {$rule}\n    actions:\n      - type: notify\n        recipients: [R1]\n";
        file_put_contents($dir.'/automations.yaml', $automations);

        $result = $this->app->make(PackManifestValidator::class)->validate($dir);
        $messages = array_map(static fn (array $error): string => (string) ($error['message'] ?? ''), $result->toArray()['errors']);

        $this->assertFalse($result->isValid(), "Expected scan validation failure for: {$rule}");
        $this->assertTrue(
            array_filter($messages, static fn (string $message): bool => str_contains($message, $needle)) !== [],
            "Expected error containing [{$needle}], got: ".json_encode($messages, JSON_UNESCAPED_UNICODE),
        );
    }

    private function copyFixture(): string
    {
        $dir = sys_get_temp_dir().'/ai-scan-pack-'.bin2hex(random_bytes(6));
        (new Filesystem)->copyDirectory(base_path('tests/Fixtures/packs/mold'), $dir);
        $this->dirs[] = $dir;

        return $dir;
    }
}
