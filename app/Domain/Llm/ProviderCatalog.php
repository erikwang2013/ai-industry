<?php

namespace App\Domain\Llm;

/**
 * Built-in catalogue of mainstream international and domestic LLM providers.
 *
 * Each definition describes the provider metadata and the wire protocol used
 * by the protocol clients: openai (OpenAI-compatible chat completions),
 * anthropic (Anthropic Messages API) and gemini (Google generateContent).
 *
 * @phpstan-type Provider array{
 *     id: string,
 *     name: string,
 *     name_en: string,
 *     category: string,
 *     protocol: string,
 *     default_base_url: string,
 *     models: list<string>,
 *     default_model: string,
 *     docs_url: string,
 *     requires_api_key: bool
 * }
 */
final class ProviderCatalog
{
    public const PROTOCOL_OPENAI = 'openai';

    public const PROTOCOL_ANTHROPIC = 'anthropic';

    public const PROTOCOL_GEMINI = 'gemini';

    private const ID_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var list<string> */
    private const PROTOCOLS = [
        self::PROTOCOL_OPENAI,
        self::PROTOCOL_ANTHROPIC,
        self::PROTOCOL_GEMINI,
    ];

    /** @var array<string, Provider>|null */
    private static ?array $providers = null;

    /**
     * @return list<Provider>
     */
    public static function all(): array
    {
        return array_values(self::providers());
    }

    /**
     * @return Provider|null
     */
    public static function get(string $id): ?array
    {
        return self::providers()[$id] ?? null;
    }

    public static function has(string $id): bool
    {
        return isset(self::providers()[$id]);
    }

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return array_keys(self::providers());
    }

    /**
     * @return list<string>
     */
    public static function protocols(): array
    {
        return self::PROTOCOLS;
    }

    public static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * @return array<string, Provider>
     */
    private static function providers(): array
    {
        return self::$providers ??= self::definitions();
    }

    /**
     * @return array<string, Provider>
     */
    private static function definitions(): array
    {
        $list = [
            [
                'id' => 'openai',
                'name' => 'OpenAI',
                'name_en' => 'OpenAI',
                'category' => 'international',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.openai.com/v1',
                'models' => ['gpt-4o', 'gpt-4o-mini', 'gpt-4.1'],
                'default_model' => 'gpt-4o',
                'docs_url' => 'https://platform.openai.com/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'anthropic',
                'name' => 'Anthropic Claude',
                'name_en' => 'Anthropic',
                'category' => 'international',
                'protocol' => self::PROTOCOL_ANTHROPIC,
                'default_base_url' => 'https://api.anthropic.com',
                'models' => ['claude-sonnet-5', 'claude-opus-5', 'claude-haiku-4-5-20251001'],
                'default_model' => 'claude-sonnet-5',
                'docs_url' => 'https://docs.anthropic.com',
                'requires_api_key' => true,
            ],
            [
                'id' => 'gemini',
                'name' => 'Google Gemini',
                'name_en' => 'Google Gemini',
                'category' => 'international',
                'protocol' => self::PROTOCOL_GEMINI,
                'default_base_url' => 'https://generativelanguage.googleapis.com',
                'models' => ['gemini-2.5-pro', 'gemini-2.5-flash'],
                'default_model' => 'gemini-2.5-flash',
                'docs_url' => 'https://ai.google.dev/gemini-api/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'openrouter',
                'name' => 'OpenRouter',
                'name_en' => 'OpenRouter',
                'category' => 'international',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://openrouter.ai/api/v1',
                'models' => ['openai/gpt-4o', 'anthropic/claude-sonnet-5', 'deepseek/deepseek-chat'],
                'default_model' => 'openai/gpt-4o',
                'docs_url' => 'https://openrouter.ai/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'xai',
                'name' => 'xAI Grok',
                'name_en' => 'xAI',
                'category' => 'international',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.x.ai/v1',
                'models' => ['grok-4', 'grok-3-mini'],
                'default_model' => 'grok-4',
                'docs_url' => 'https://docs.x.ai/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'mistral',
                'name' => 'Mistral AI',
                'name_en' => 'Mistral AI',
                'category' => 'international',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.mistral.ai/v1',
                'models' => ['mistral-large-latest', 'mistral-small-latest'],
                'default_model' => 'mistral-large-latest',
                'docs_url' => 'https://docs.mistral.ai',
                'requires_api_key' => true,
            ],
            [
                'id' => 'ollama',
                'name' => __('Ollama Local Model'),
                'name_en' => 'Ollama',
                'category' => 'local',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'http://localhost:11434/v1',
                'models' => ['llama3.1', 'qwen2.5', 'deepseek-r1'],
                'default_model' => 'llama3.1',
                'docs_url' => 'https://docs.ollama.com',
                'requires_api_key' => false,
            ],
            [
                'id' => 'deepseek',
                'name' => __('DeepSeek'),
                'name_en' => 'DeepSeek',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.deepseek.com/v1',
                'models' => ['deepseek-chat', 'deepseek-reasoner'],
                'default_model' => 'deepseek-chat',
                'docs_url' => 'https://api-docs.deepseek.com',
                'requires_api_key' => true,
            ],
            [
                'id' => 'qwen',
                'name' => __('Qwen (Alibaba Cloud)'),
                'name_en' => 'Qwen (Aliyun Bailian)',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
                'models' => ['qwen-max', 'qwen-plus', 'qwen-turbo'],
                'default_model' => 'qwen-plus',
                'docs_url' => 'https://help.aliyun.com/zh/model-studio/',
                'requires_api_key' => true,
            ],
            [
                'id' => 'zhipu',
                'name' => __('Zhipu GLM'),
                'name_en' => 'Zhipu AI',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://open.bigmodel.cn/api/paas/v4',
                'models' => ['glm-4-plus', 'glm-4-air', 'glm-4-flash'],
                'default_model' => 'glm-4-plus',
                'docs_url' => 'https://open.bigmodel.cn/dev/api',
                'requires_api_key' => true,
            ],
            [
                'id' => 'moonshot',
                'name' => __('Moonshot Kimi'),
                'name_en' => 'Moonshot AI',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.moonshot.cn/v1',
                'models' => ['moonshot-v1-8k', 'moonshot-v1-32k', 'kimi-k2-0711-preview'],
                'default_model' => 'moonshot-v1-8k',
                'docs_url' => 'https://platform.moonshot.cn/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'doubao',
                'name' => __('Volcengine Doubao'),
                'name_en' => 'Doubao (Volcengine Ark)',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://ark.cn-beijing.volces.com/api/v3',
                'models' => ['doubao-pro-32k', 'doubao-lite-128k', 'doubao-seed-1-6'],
                'default_model' => 'doubao-pro-32k',
                'docs_url' => 'https://www.volcengine.com/docs/82379',
                'requires_api_key' => true,
            ],
            [
                'id' => 'hunyuan',
                'name' => __('Tencent Hunyuan'),
                'name_en' => 'Tencent Hunyuan',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.hunyuan.cloud.tencent.com/v1',
                'models' => ['hunyuan-turbos-latest', 'hunyuan-large', 'hunyuan-standard'],
                'default_model' => 'hunyuan-turbos-latest',
                'docs_url' => 'https://cloud.tencent.com/document/product/1729',
                'requires_api_key' => true,
            ],
            [
                'id' => 'baidu_qianfan',
                'name' => __('Baidu ERNIE (Qianfan)'),
                'name_en' => 'Baidu Qianfan',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://qianfan.baidubce.com/v2',
                'models' => ['ernie-4.5-turbo-128k', 'ernie-4.0-8k', 'ernie-speed-128k'],
                'default_model' => 'ernie-4.5-turbo-128k',
                'docs_url' => 'https://cloud.baidu.com/doc/qianfan-api/index.html',
                'requires_api_key' => true,
            ],
            [
                'id' => 'minimax',
                'name' => __('MiniMax'),
                'name_en' => 'MiniMax',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.minimaxi.com/v1',
                'models' => ['MiniMax-M1', 'MiniMax-Text-01'],
                'default_model' => 'MiniMax-Text-01',
                'docs_url' => 'https://platform.minimaxi.com/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'siliconflow',
                'name' => __('SiliconFlow'),
                'name_en' => 'SiliconFlow',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.siliconflow.cn/v1',
                'models' => ['deepseek-ai/DeepSeek-V3', 'Qwen/Qwen3-32B', 'THUDM/GLM-4-9B-0414'],
                'default_model' => 'deepseek-ai/DeepSeek-V3',
                'docs_url' => 'https://docs.siliconflow.cn',
                'requires_api_key' => true,
            ],
            [
                'id' => 'spark',
                'name' => __('iFlytek Spark'),
                'name_en' => 'iFlytek Spark',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://spark-api-open.xf-yun.com/v1',
                'models' => ['4.0Ultra', 'generalv3.5', 'lite'],
                'default_model' => '4.0Ultra',
                'docs_url' => 'https://www.xfyun.cn/doc/spark/Web.html',
                'requires_api_key' => true,
            ],
            [
                'id' => 'baichuan',
                'name' => __('Baichuan AI'),
                'name_en' => 'Baichuan AI',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.baichuan-ai.com/v1',
                'models' => ['Baichuan4', 'Baichuan3-Turbo'],
                'default_model' => 'Baichuan4',
                'docs_url' => 'https://platform.baichuan-ai.com/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'stepfun',
                'name' => __('StepFun'),
                'name_en' => 'StepFun',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.stepfun.com/v1',
                'models' => ['step-2-16k', 'step-1-8k', 'step-1-flash'],
                'default_model' => 'step-2-16k',
                'docs_url' => 'https://platform.stepfun.com/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'lingyiwanwu',
                'name' => __('01.AI'),
                'name_en' => '01.AI',
                'category' => 'domestic',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => 'https://api.lingyiwanwu.com/v1',
                'models' => ['yi-large', 'yi-lightning', 'yi-medium'],
                'default_model' => 'yi-large',
                'docs_url' => 'https://platform.lingyiwanwu.com/docs',
                'requires_api_key' => true,
            ],
            [
                'id' => 'custom',
                'name' => __('Custom Model Service'),
                'name_en' => 'Custom Provider',
                'category' => 'custom',
                'protocol' => self::PROTOCOL_OPENAI,
                'default_base_url' => '',
                'models' => [],
                'default_model' => '',
                'docs_url' => '',
                'requires_api_key' => false,
            ],
        ];

        $providers = [];

        foreach ($list as $provider) {
            $providers[$provider['id']] = $provider;
        }

        return $providers;
    }
}
