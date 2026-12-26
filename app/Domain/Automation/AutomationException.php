<?php

namespace App\Domain\Automation;

use RuntimeException;

/**
 * Structured automation failure. denied=true marks policy rejections (webhook
 * disabled, AI-only field violation, status bypass) audited with result=denied.
 */
final class AutomationException extends RuntimeException
{
    public const INVALID_DEFINITION = 'AUTOMATION_INVALID_DEFINITION';

    public const INVALID_TEMPLATE = 'AUTOMATION_INVALID_TEMPLATE';

    public const ACTION_FAILED = 'AUTOMATION_ACTION_FAILED';

    public const INVALID_RECIPIENTS = 'AUTOMATION_INVALID_RECIPIENTS';

    public const WEBHOOK_DISABLED = 'AUTOMATION_WEBHOOK_DISABLED';

    public const AI_FIELD_FORBIDDEN = 'AUTOMATION_AI_FIELD_FORBIDDEN';

    public const STATUS_REQUIRES_TRANSITION = 'AUTOMATION_STATUS_REQUIRES_TRANSITION';

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly bool $denied = false,
    ) {
        parent::__construct($message);
    }

    public static function denied(string $errorCode, string $message): self
    {
        return new self($errorCode, $message, true);
    }

    public static function failed(string $errorCode, string $message): self
    {
        return new self($errorCode, $message);
    }
}
