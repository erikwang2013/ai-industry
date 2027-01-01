<?php

namespace App\Domain\Auth\Rbac;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * 403 FORBIDDEN response contract (design 02 §1.1 / design 03 §3.1).
 */
class RbacAccessDeniedException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    /**
     * @param  array<mixed>  $errors
     */
    public function __construct(
        public readonly string $reason = 'permission_missing',
        ?string $message = null,
        public readonly array $errors = [],
    ) {
        parent::__construct($message ?? __('Permission denied'));

        $this->errorCode = 'FORBIDDEN';
        $this->httpStatus = 403;
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }
}
