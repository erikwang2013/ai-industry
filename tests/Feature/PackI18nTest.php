<?php

namespace Tests\Feature;

use App\Domain\Agent\PromptRegistry;
use App\Domain\Pack\PackI18n;
use App\Models\PackInstalledDefinition;
use App\Models\SysUser;
use Tests\Support\FormTestKit;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/FormTestKit.php';
require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class PackI18nTest extends RecordServiceTestCase
{
    private string $tempBase;

    private string $originalPacksPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalPacksPath = (string) config('pack.packs_path', base_path('packs'));
        $this->tempBase = sys_get_temp_dir().'/pack-i18n-'.bin2hex(random_bytes(5));
        mkdir($this->tempBase, 0777, true);
        config(['pack.packs_path' => $this->tempBase]);
        PackI18n::reset();
    }

    protected function tearDown(): void
    {
        app()->setLocale('zh_CN');
        PackI18n::reset();
        config(['pack.packs_path' => $this->originalPacksPath]);
        $this->removeDirectory($this->tempBase);
        parent::tearDown();
    }

    public function test_english_locale_translates_pack_metadata_and_zh_cn_passthrough(): void
    {
        $this->writePackDictionary('alpha', [
            '状态' => 'Status',
            '表单名称' => 'Form Name',
            '字段说明' => 'Field Help',
        ]);
        $this->writePackDictionary('beta', [
            '状态' => 'State',
            '仅乙包' => 'Beta Only',
        ]);
        mkdir($this->tempBase.'/broken/i18n', 0777, true);
        file_put_contents($this->tempBase.'/broken/i18n/en.json', '{invalid');
        PackI18n::reset();

        app()->setLocale('en');
        $this->assertTrue(PackI18n::isEnglish());
        $this->assertSame('Status', PackI18n::t('状态'));
        $this->assertSame('Form Name', PackI18n::t('表单名称'));
        $this->assertSame('Beta Only', PackI18n::t('仅乙包'));
        $this->assertSame('未翻译', PackI18n::t('未翻译'));
        $this->assertSame(42, PackI18n::t(42));
        $this->assertSame('', PackI18n::t(''));

        $this->assertSame(
            ['label' => 'Status', 'help' => 'Field Help', 'name' => '未知', 'code' => 'code'],
            PackI18n::apply(['label' => '状态', 'help' => '字段说明', 'name' => '未知', 'code' => 'code']),
        );

        $this->writePackDictionary('gamma', ['状态' => 'State']);
        PackI18n::reset();
        $this->assertSame('Status', PackI18n::t('状态'), 'sorted first pack wins on collisions');

        app()->setLocale('zh_CN');
        $this->assertFalse(PackI18n::isEnglish());
        $this->assertSame('状态', PackI18n::t('状态'));
        $this->assertSame(['label' => '状态', 'name' => '未知'], PackI18n::apply(['label' => '状态', 'name' => '未知']));
    }

    public function test_prompt_registry_selects_english_prompt_and_falls_back(): void
    {
        $prompts = $this->tempBase.'/demo/prompts';
        mkdir($prompts.'/en', 0777, true);
        file_put_contents($prompts.'/G1.md', '中文提示词');
        file_put_contents($prompts.'/en/G1.md', 'English prompt');
        file_put_contents($prompts.'/G2.md', '仅有中文提示词');

        $registry = $this->app->make(PromptRegistry::class);
        $body = static fn (string $file): array => [
            'prompt_file' => $file,
            'output_schema' => ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']]],
        ];

        app()->setLocale('en');
        $english = $registry->resolve($this->tenant->id, 'G1', $body('prompts/G1.md'), 'DEMO', '1.0.0');
        $this->assertSame('English prompt', $english['prompt']);

        $fallback = $registry->resolve($this->tenant->id, 'G2', $body('prompts/G2.md'), 'DEMO', '1.0.0');
        $this->assertSame('仅有中文提示词', $fallback['prompt']);

        app()->setLocale('zh_CN');
        $chinese = $registry->resolve($this->tenant->id, 'G1', $body('prompts/G1.md'), 'DEMO', '1.0.0');
        $this->assertSame('中文提示词', $chinese['prompt']);
    }

    public function test_meta_and_form_endpoints_localize_pack_metadata_for_english_requests(): void
    {
        $this->writePackDictionary('alpha', [
            '草稿' => 'Draft',
            '标题' => 'Title',
            '选择状态' => 'Select status',
            '原因' => 'Reason',
            '提交' => 'Submit',
            '基本信息' => 'Basic Info',
            '高级' => 'Advanced',
            'Demo Form' => 'Localized Demo Form',
            'Demo Pack' => 'Localized Demo Pack',
        ]);
        PackI18n::reset();

        $body = FormTestKit::demoForm();
        PackInstalledDefinition::create([
            'tenant_id' => $this->tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => 'F1',
            'body_json' => $body,
            'checksum' => hash('sha256', (string) json_encode($body)),
        ]);
        [$user] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R1',
            'permissions' => [
                'archetype_defaults' => false,
                'entities' => ['demo_item' => ['*']],
                'forms' => ['F1' => ['submit', 'save_draft', 'approve']],
            ],
        ]);

        $form = $this->asUser($user, 'en')->getJson('/api/v1/meta/forms/F1')->assertOk()->json('data');
        $this->assertIsArray($form);
        $this->assertSame('Localized Demo Form', $form['name']);
        $this->assertSame('Select status', $form['fields']['status']['help']);
        $this->assertSame('Reason', $form['fields']['reason']['label']);
        $this->assertSame('Draft', $form['fields']['status']['options'][0]['label']);
        $sections = array_column($form['sections'], 'title', 'key');
        $this->assertSame('Basic Info', $sections['base']);
        $this->assertSame('Advanced', $sections['advanced']);
        $this->assertSame(['submit', 'save_draft', 'approve'], array_column($form['actions'], 'code'));
        $this->assertSame('Submit', $form['actions'][0]['label']);

        $manifest = $this->asUser($user, 'en')->getJson('/api/v1/meta/manifest')->assertOk()->json('data');
        $this->assertSame('Localized Demo Pack', $manifest['pack']['name']);
        $this->assertSame('Localized Demo Form', $manifest['forms'][0]['name']);

        $dictionary = $this->asUser($user, 'en')->getJson('/api/v1/meta/dictionaries/DEMO.status')->assertOk()->json('data');
        $this->assertSame(['Draft', 'Draft'], [$dictionary['items'][0]['label'], $dictionary['items'][0]['item_label']]);

        $chinese = $this->asUser($user, 'zh_CN')->getJson('/api/v1/meta/forms/F1')->assertOk()->json('data');
        $this->assertSame('Demo Form', $chinese['name']);
        $this->assertSame('原因', $chinese['fields']['reason']['label']);
        $this->assertSame('草稿', $chinese['fields']['status']['options'][0]['label']);
    }

    /**
     * @return $this
     */
    private function asUser(SysUser $user, string $locale): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('pack-i18n-test')->plainTextToken)->withHeader('X-Locale', $locale);
    }

    public function test_every_industry_pack_ships_valid_english_metadata_and_prompts(): void
    {
        $packs = glob(base_path('packs/*'), GLOB_ONLYDIR);
        $this->assertIsArray($packs);
        $this->assertCount(14, $packs);
        $promptCount = 0;

        foreach ($packs as $pack) {
            $name = basename($pack);
            $file = $pack.'/i18n/en.json';
            $this->assertFileExists($file, "{$name} missing i18n/en.json");
            $raw = (string) file_get_contents($file);
            $entries = json_decode($raw, true);
            $this->assertIsArray($entries, "{$name} i18n/en.json is invalid JSON");
            $this->assertNotEmpty($entries, "{$name} i18n/en.json is empty");
            foreach ($entries as $source => $translated) {
                $this->assertIsString($source);
                $this->assertIsString($translated);
                $this->assertNotSame('', trim($source));
                $this->assertNotSame('', trim($translated), "empty translation for [{$source}] in {$name}");
                $this->assertDoesNotMatchRegularExpression('/[\x{4e00}-\x{9fff}]/u', $translated, "Chinese left in [{$source}] for {$name}");
            }

            $prompts = glob($pack.'/prompts/*.md');
            $this->assertIsArray($prompts);
            $this->assertNotEmpty($prompts, "{$name} has no prompts");
            foreach ($prompts as $prompt) {
                $english = $pack.'/prompts/en/'.basename($prompt);
                $this->assertFileExists($english, "{$name} missing English prompt ".basename($prompt));
                $this->assertNotSame('', trim((string) file_get_contents($english)));
                $promptCount++;
            }
        }

        $this->assertSame(103, $promptCount);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function writePackDictionary(string $pack, array $entries): void
    {
        mkdir($this->tempBase.'/'.$pack.'/i18n', 0777, true);
        file_put_contents(
            $this->tempBase.'/'.$pack.'/i18n/en.json',
            json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
    }

    private function removeDirectory(string $path): void
    {
        if ($path === '' || ! is_dir($path)) {
            return;
        }
        $items = scandir($path);
        foreach (is_array($items) ? $items : [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path.'/'.$item;
            is_dir($child) ? $this->removeDirectory($child) : @unlink($child);
        }
        @rmdir($path);
    }
}
