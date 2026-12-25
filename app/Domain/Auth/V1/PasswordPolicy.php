<?php

namespace App\Domain\Auth\V1;

/**
 * Password strength rules: minimum length and at least N of four character
 * categories (uppercase, lowercase, digits, symbols). Thresholds come from
 * config/auth.php and can be overridden per environment.
 */
class PasswordPolicy
{
    public const ERROR_CODE = 'PASSWORD_POLICY_VIOLATION';

    public function minLength(): int
    {
        return max(1, (int) config('auth.password.min_length', 10));
    }

    public function minCategories(): int
    {
        return min(4, max(1, (int) config('auth.password.min_categories', 3)));
    }

    public function historySize(): int
    {
        return max(0, (int) config('auth.password.history', 3));
    }

    /**
     * @throws AuthException
     */
    public function assertAcceptable(string $password): void
    {
        $reason = $this->violation($password);

        if ($reason !== null) {
            throw new AuthException(self::ERROR_CODE, $reason, 422, ['new_password' => [$reason]]);
        }
    }

    public function violation(string $password): ?string
    {
        $minLength = $this->minLength();

        if (mb_strlen($password, 'UTF-8') < $minLength) {
            return "Password must be at least {$minLength} characters long.";
        }

        $categories = 0;
        $categories += preg_match('/[A-Z]/', $password) === 1 ? 1 : 0;
        $categories += preg_match('/[a-z]/', $password) === 1 ? 1 : 0;
        $categories += preg_match('/[0-9]/', $password) === 1 ? 1 : 0;
        $categories += preg_match('/[^A-Za-z0-9]/', $password) === 1 ? 1 : 0;

        $minCategories = $this->minCategories();

        if ($categories < $minCategories) {
            return "Password must contain at least {$minCategories} of: uppercase letters, lowercase letters, digits, symbols.";
        }

        return null;
    }
}
