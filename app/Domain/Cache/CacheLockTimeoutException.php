<?php

namespace App\Domain\Cache;

use RuntimeException;

/**
 * Raised when a SafeCache rebuild lock could not be acquired within
 * lock_wait_seconds, no stale copy is available and fail_open is disabled.
 */
final class CacheLockTimeoutException extends RuntimeException {}
