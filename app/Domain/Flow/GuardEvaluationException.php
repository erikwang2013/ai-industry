<?php

namespace App\Domain\Flow;

use RuntimeException;

/**
 * Internal fail-closed signal from the guard parser/evaluator. GuardEvaluator
 * converts it into a denied GuardResult; it never escapes to callers.
 */
final class GuardEvaluationException extends RuntimeException {}
