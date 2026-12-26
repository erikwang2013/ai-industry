<?php

namespace Tests\Unit;

use App\Domain\Llm\ProviderCatalog;
use Tests\TestCase;

class ProviderCatalogTest extends TestCase
{
    private const EXPECTED_IDS = [
        'openai', 'anthropic', 'gemini', 'openrouter', 'xai', 'mistral', 'ollama',
        'deepseek', 'qwen', 'zhipu', 'moonshot', 'doubao', 'hunyuan', 'baidu_qianfan',
        'minimax', 'siliconflow', 'spark', 'baichuan', 'stepfun', 'lingyiwanwu', 'custom',
    ];

    public function test_catalog_exposes_all_required_providers_and_protocols(): void
    {
        $this->assertSame(self::EXPECTED_IDS, ProviderCatalog::ids());
        $this->assertSame(self::EXPECTED_IDS, array_column(ProviderCatalog::all(), 'id'));
        $this->assertSame(['openai', 'anthropic', 'gemini'], ProviderCatalog::protocols());
        $this->assertSame(
            ProviderCatalog::protocols(),
            array_values(array_unique([
                'openai', 'anthropic', 'gemini',
            ])),
        );
    }

    public function test_every_provider_has_a_complete_shape(): void
    {
        $categories = ['international', 'domestic', 'local', 'custom'];
        $requiredKeys = [
            'id', 'name', 'name_en', 'category', 'protocol', 'default_base_url',
            'models', 'default_model', 'docs_url', 'requires_api_key',
        ];

        foreach (ProviderCatalog::all() as $provider) {
            $this->assertSame($requiredKeys, array_keys($provider), $provider['id']);
            $this->assertTrue(ProviderCatalog::has($provider['id']));
            $this->assertSame($provider, ProviderCatalog::get($provider['id']));
            $this->assertTrue(ProviderCatalog::isValidId($provider['id']), $provider['id']);
            $this->assertNotSame('', trim($provider['name']), $provider['id']);
            $this->assertNotSame('', trim($provider['name_en']), $provider['id']);
            $this->assertContains($provider['category'], $categories, $provider['id']);
            $this->assertContains($provider['protocol'], ProviderCatalog::protocols(), $provider['id']);
            $this->assertLessThanOrEqual(3, count($provider['models']), $provider['id']);

            if ($provider['id'] === 'custom') {
                continue;
            }

            $this->assertGreaterThanOrEqual(1, count($provider['models']), $provider['id']);
            $this->assertContains($provider['default_model'], $provider['models'], $provider['id']);
            $prefix = $provider['id'] === 'ollama' ? 'http://localhost' : 'https://';
            $this->assertStringStartsWith($prefix, $provider['default_base_url'], $provider['id']);
            $this->assertStringStartsWith('https://', $provider['docs_url'], $provider['id']);
        }
    }

    public function test_required_provider_metadata_and_base_urls_are_exact(): void
    {
        $expected = [
            'openai' => ['international', 'openai', 'https://api.openai.com/v1'],
            'anthropic' => ['international', 'anthropic', 'https://api.anthropic.com'],
            'gemini' => ['international', 'gemini', 'https://generativelanguage.googleapis.com'],
            'openrouter' => ['international', 'openai', 'https://openrouter.ai/api/v1'],
            'xai' => ['international', 'openai', 'https://api.x.ai/v1'],
            'mistral' => ['international', 'openai', 'https://api.mistral.ai/v1'],
            'ollama' => ['local', 'openai', 'http://localhost:11434/v1'],
            'deepseek' => ['domestic', 'openai', 'https://api.deepseek.com/v1'],
            'qwen' => ['domestic', 'openai', 'https://dashscope.aliyuncs.com/compatible-mode/v1'],
            'zhipu' => ['domestic', 'openai', 'https://open.bigmodel.cn/api/paas/v4'],
            'moonshot' => ['domestic', 'openai', 'https://api.moonshot.cn/v1'],
            'doubao' => ['domestic', 'openai', 'https://ark.cn-beijing.volces.com/api/v3'],
            'hunyuan' => ['domestic', 'openai', 'https://api.hunyuan.cloud.tencent.com/v1'],
            'baidu_qianfan' => ['domestic', 'openai', 'https://qianfan.baidubce.com/v2'],
            'minimax' => ['domestic', 'openai', 'https://api.minimaxi.com/v1'],
            'siliconflow' => ['domestic', 'openai', 'https://api.siliconflow.cn/v1'],
            'spark' => ['domestic', 'openai', 'https://spark-api-open.xf-yun.com/v1'],
            'baichuan' => ['domestic', 'openai', 'https://api.baichuan-ai.com/v1'],
            'stepfun' => ['domestic', 'openai', 'https://api.stepfun.com/v1'],
            'lingyiwanwu' => ['domestic', 'openai', 'https://api.lingyiwanwu.com/v1'],
        ];

        foreach ($expected as $id => [$category, $protocol, $baseUrl]) {
            $provider = ProviderCatalog::get($id);

            $this->assertIsArray($provider, $id);
            $this->assertSame($category, $provider['category'], $id);
            $this->assertSame($protocol, $provider['protocol'], $id);
            $this->assertSame($baseUrl, $provider['default_base_url'], $id);
        }

        $this->assertFalse(ProviderCatalog::get('ollama')['requires_api_key']);
        $this->assertTrue(ProviderCatalog::get('openai')['requires_api_key']);
        $this->assertTrue(ProviderCatalog::get('deepseek')['requires_api_key']);
        $this->assertTrue(ProviderCatalog::get('anthropic')['requires_api_key']);
    }

    public function test_custom_provider_defaults_and_lookup_helpers(): void
    {
        $custom = ProviderCatalog::get('custom');

        $this->assertIsArray($custom);
        $this->assertSame('custom', $custom['category']);
        $this->assertSame('openai', $custom['protocol']);
        $this->assertSame('', $custom['default_base_url']);
        $this->assertSame([], $custom['models']);
        $this->assertSame('', $custom['default_model']);
        $this->assertSame('', $custom['docs_url']);
        $this->assertFalse($custom['requires_api_key']);

        $this->assertNull(ProviderCatalog::get('unknown_provider'));
        $this->assertFalse(ProviderCatalog::has('unknown_provider'));
        $this->assertFalse(ProviderCatalog::has('OpenAI'));
        $this->assertFalse(ProviderCatalog::isValidId(''));
        $this->assertFalse(ProviderCatalog::isValidId('bad id'));
        $this->assertFalse(ProviderCatalog::isValidId('1provider'));
        $this->assertFalse(ProviderCatalog::isValidId(str_repeat('a', 33)));
        $this->assertTrue(ProviderCatalog::isValidId('my_gateway_2'));
        $this->assertTrue(ProviderCatalog::isValidId(str_repeat('a', 32)));
    }
}
