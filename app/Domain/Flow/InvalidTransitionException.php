<?php

namespace App\Domain\Flow;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * 409 INVALID_TRANSITION response contract (design 02 §3 / design 03 §3.1).
 *
 * Carries current_status, allowed_actions and reason for both the API error
 * envelope and programmatic callers.
 */
class InvalidTransitionException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    public readonly ?string $currentStatus;

    /**
     * @var list<string>
     */
    public readonly array $allowedActions;

    public readonly string $reason;

    public readonly ?int $currentVersion;

    /**
     * @param  list<string>  $allowedActions
     */
    public function __construct(
        public readonly string $action,
        ?string $currentStatus = null,
        array $allowedActions = [],
        string $reason = 'invalid_transition',
        ?string $message = null,
        ?int $currentVersion = null,
    ) {
        parent::__construct($message ?? "Transition [{$action}] is not allowed: {$reason}.");

        $this->errorCode = 'INVALID_TRANSITION';
        $this->httpStatus = 409;
        $this->currentStatus = $currentStatus;
        $this->allowedActions = $allowedActions;
        $this->reason = $reason;
        $this->currentVersion = $currentVersion;
    }

    /**
     * @return array{current_status: string|null, allowed_actions: list<string>, reason: string}
     */
    public function context(): array
    {
        return [
            'current_status' => $this->currentStatus,
            'allowed_actions' => $this->allowedActions,
            'reason' => $this->reason,
        ];
    }

    /**
     * @return array{code: string, current_status: string|null, allowed_actions: list<string>, reason: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->errorCode, ...$this->context()];
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error(
            $request,
            $this->errorCode,
            $this->getMessage(),
            $this->httpStatus,
            $this->context(),
        );
    }
}
