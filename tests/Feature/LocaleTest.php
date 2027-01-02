<?php

namespace Tests\Feature;

use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    public function test_api_locale_header_chinese_and_english_messages(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['must_change_password' => false]);

        $english = $this->asUser($user)->withHeader('X-Locale', 'en')
            ->patchJson('/api/v1/me/locale', ['locale' => 'fr']);
        $english->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(
            ['Unsupported locale. Supported values: en, zh_CN.'],
            $english->json('errors.locale'),
        );

        $chinese = $this->asUser($user)->withHeader('X-Locale', 'zh-CN')
            ->patchJson('/api/v1/me/locale', ['locale' => 'fr']);
        $chinese->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(
            ['不支持的语言区域。可选值：en、zh_CN。'],
            $chinese->json('errors.locale'),
        );

        $confirmEn = $this->asUser($user)->withHeader('X-Locale', 'en')
            ->deleteJson('/api/v1/attachments/1');
        $confirmEn->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(
            ['Secondary confirmation is required (confirm=true).'],
            $confirmEn->json('errors.confirm'),
        );

        $confirmZh = $this->asUser($user)->withHeader('X-Locale', 'zh_CN')
            ->deleteJson('/api/v1/attachments/1');
        $confirmZh->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertSame(
            ['需要二次确认（confirm=true）。'],
            $confirmZh->json('errors.confirm'),
        );
    }

    public function test_rare_validation_rules_and_framework_messages_have_zh_cn_translations(): void
    {
        app()->setLocale('zh_CN');
        $validator = $this->app['validator']->make(
            ['amount' => 'abc', 'flag' => 'maybe', 'code' => 'x', 'tags' => 'abc', 'qty' => 'abc'],
            [
                'amount' => 'decimal:2',
                'flag' => 'prohibited_if:code,x',
                'code' => 'starts_with:A,B',
                'tags' => 'list',
                'qty' => 'accepted_if:code,x',
            ],
        );
        $messages = $validator->errors()->toArray();

        $this->assertSame(['amount 必须保留 2 位小数。'], $messages['amount']);
        $this->assertSame(['当 code 为 x 时 flag 禁止填写。'], $messages['flag']);
        $this->assertSame(['code 必须以以下任一项开头：A, B。'], $messages['code']);
        $this->assertSame(['tags 必须是列表。'], $messages['tags']);
        $this->assertSame(['当 code 为 x 时 qty 必须接受。'], $messages['qty']);
        $this->assertSame('用户名或密码不正确。', __('auth.failed'));
        $this->assertStringContainsString('下一页', __('pagination.next'));

        app()->setLocale('en');
        $english = $this->app['validator']->make(['amount' => 'abc'], ['amount' => 'decimal:2'])->errors()->toArray();
        $this->assertSame('The amount field must have 2 decimal places.', $english['amount'][0]);
        $this->assertSame('These credentials do not match our records.', __('auth.failed'));
    }

    public function test_user_locale_preference_update_and_default_resolution(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['must_change_password' => false]);

        $updated = $this->asUser($user)->patchJson('/api/v1/me/locale', ['locale' => 'en']);
        $updated->assertOk()->assertJsonPath('data.locale', 'en');
        $this->assertSame('en', $user->refresh()->locale);

        // Without an explicit header the stored user locale drives translations.
        $english = $this->asUser($user)->deleteJson('/api/v1/attachments/1');
        $english->assertStatus(422);
        $this->assertSame(
            ['Secondary confirmation is required (confirm=true).'],
            $english->json('errors.confirm'),
        );

        $back = $this->asUser($user)->withHeader('X-Locale', 'zh_CN')
            ->patchJson('/api/v1/me/locale', ['locale' => 'zh-CN']);
        $back->assertOk()->assertJsonPath('data.locale', 'zh_CN');
        $this->assertSame('zh_CN', $user->refresh()->locale);

        $chinese = $this->asUser($user)->deleteJson('/api/v1/attachments/1');
        $chinese->assertStatus(422);
        $this->assertSame(['需要二次确认（confirm=true）。'], $chinese->json('errors.confirm'));
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('locale-test')->plainTextToken);
    }
}
