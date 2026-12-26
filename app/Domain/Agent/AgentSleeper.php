<?php

namespace App\Domain\Agent;

/**
 * Injectable sleep boundary for LLM retry backoff (tests swap a recorder).
 */
interface AgentSleeper
{
    public function sleepMicroseconds(int $microseconds): void;
}
