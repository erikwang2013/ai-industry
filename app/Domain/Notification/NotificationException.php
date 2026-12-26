<?php

namespace App\Domain\Notification;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Notification template/preference failure mapped to the common API error
 * envelope (code, message, HTTP status, field errors).
 */
class NotificationException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }
}
