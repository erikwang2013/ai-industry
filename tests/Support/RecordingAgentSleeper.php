<?php

namespace Tests\Support;

use App\Domain\Agent\AgentSleeper;

final class RecordingAgentSleeper implements AgentSleeper
{
    /** @var list<int> */
    public array $sleeps = [];

    public function sleepMicroseconds(int $microseconds): void
    {
        $this->sleeps[] = $microseconds;
    }
}
