<?php

namespace App\Domain\Dashboard;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Dashboard API failure rendered into the unified API envelope (403 forbidden,
 * 404 unknown dashboard, 500 invalid stored definition, 422 invalid params).
 */
class DashboardException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function forbidden(?string $message = null): self
    {
        return new self('FORBIDDEN', 403, $message ?? __('Permission denied'));
    }

    public static function notFound(string $message = 'Dashboard was not found.'): self
    {
        return new self('NOT_FOUND', 404, $message);
    }

    public static function invalid(string $message): self
    {
        return new self('DASHBOARD_INVALID', 500, $message);
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }
}
