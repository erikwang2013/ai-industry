<?php

namespace App\Domain\Agent;

final class SystemAgentSleeper implements AgentSleeper
{
    public function sleepMicroseconds(int $microseconds): void
    {
        if ($microseconds > 0) {
            usleep($microseconds);
        }
    }
}
