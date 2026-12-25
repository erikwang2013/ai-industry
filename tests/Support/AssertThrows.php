<?php

namespace Tests\Support;

use Throwable;

trait AssertThrows
{
    /**
     * @param  class-string<Throwable>  $expected
     */
    protected function assertThrowsAndReturn(string $expected, callable $callback): Throwable
    {
        try {
            $callback();
        } catch (Throwable $exception) {
            if ($exception instanceof $expected) {
                $this->addToAssertionCount(1);

                return $exception;
            }

            throw $exception;
        }

        $this->fail("Expected {$expected} to be thrown.");
    }
}
