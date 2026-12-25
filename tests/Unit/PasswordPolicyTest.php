<?php

namespace Tests\Unit;

use App\Domain\Auth\V1\AuthException;
use App\Domain\Auth\V1\PasswordPolicy;
use Tests\TestCase;

class PasswordPolicyTest extends TestCase
{
    public function test_enforces_minimum_length_and_three_of_four_categories(): void
    {
        $policy = new PasswordPolicy;

        $this->assertSame('Password must be at least 10 characters long.', $policy->violation('Ab1!short'));
        $this->assertSame(
            'Password must contain at least 3 of: uppercase letters, lowercase letters, digits, symbols.',
            $policy->violation('abcdefghij'),
        );
        $this->assertNull($policy->violation('Abcdefgh12'));
        $this->assertNull($policy->violation('abcde12345!'));
        $this->assertNull($policy->violation('ABCDE12345!'));

        try {
            $policy->assertAcceptable('short');
            $this->fail('Expected AuthException.');
        } catch (AuthException $exception) {
            $this->assertSame('PASSWORD_POLICY_VIOLATION', $exception->errorCode);
            $this->assertSame(422, $exception->httpStatus);
            $this->assertArrayHasKey('new_password', $exception->errors);
        }
    }

    public function test_thresholds_come_from_config(): void
    {
        config([
            'auth.password.min_length' => 12,
            'auth.password.min_categories' => 4,
        ]);

        $policy = new PasswordPolicy;

        $this->assertSame(12, $policy->minLength());
        $this->assertSame(4, $policy->minCategories());
        $this->assertSame(3, $policy->historySize());
        $this->assertNotNull($policy->violation('Abcdefgh1234'));
        $this->assertNull($policy->violation('Abcdefgh12!x'));
    }
}
