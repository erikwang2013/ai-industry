<?php

namespace App\Domain\Flow;

/**
 * Result of evaluating one guard expression: allowed plus an explicit reason
 * when denied (design 02 §3 guard/transition failure diagnostics).
 */
final class GuardResult
{
    private function __construct(
        public readonly bool $allowed,
        public readonly ?string $reason = null,
    ) {}

    public static function allow(): self
    {
        return new self(true);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }

    /**
     * @return array{allowed: bool, reason: string|null}
     */
    public function toArray(): array
    {
        return ['allowed' => $this->allowed, 'reason' => $this->reason];
    }
}
