<?php

namespace App\Domain\Pack;

use App\Models\PackRegistry;

final class PackPublishResult
{
    public const OUTCOME_PUBLISHED = 'published';

    public const OUTCOME_IDEMPOTENT = 'idempotent';

    public function __construct(
        public readonly PackRegistry $registry,
        public readonly string $outcome,
    ) {}
}
