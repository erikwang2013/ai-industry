<?php

namespace App\Domain\Approval;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Approval framework failure mapped to the common API error envelope
 * (design 02 §1.3 / §2, design 03 §3.6).
 *
 * Error codes:
 *  - APPROVAL_ROUTE_NOT_FOUND (422): approval.route.* config missing or no route matched
 *  - APPROVAL_NOT_FOUND (404): subject does not exist in the actor's tenant
 *  - SELF_APPROVAL_FORBIDDEN (422): submitter would be the approver
 *  - APPROVER_UNAVAILABLE (422): no active approver could be resolved
 *  - APPROVAL_NOT_PENDING (409): action requires a pending approval
 *  - APPROVAL_CONFLICT (409): duplicate submit or reused request_id
 *  - FORBIDDEN (403): actor lacks permission for the action
 *  - TRANSFER_NOT_ALLOWED / WITHDRAW_NOT_ALLOWED (403): disabled by route config
 *  - VALIDATION_FAILED (422): invalid input (comment, target user, request_id, ...)
 */
class ApprovalException extends RuntimeException
{
    public const ROUTE_NOT_FOUND = 'APPROVAL_ROUTE_NOT_FOUND';

    public const NOT_FOUND = 'APPROVAL_NOT_FOUND';

    public const SELF_APPROVAL_FORBIDDEN = 'SELF_APPROVAL_FORBIDDEN';

    public const APPROVER_UNAVAILABLE = 'APPROVER_UNAVAILABLE';

    public const NOT_PENDING = 'APPROVAL_NOT_PENDING';

    public const CONFLICT = 'APPROVAL_CONFLICT';

    public const FORBIDDEN = 'FORBIDDEN';

    public const TRANSFER_NOT_ALLOWED = 'TRANSFER_NOT_ALLOWED';

    public const WITHDRAW_NOT_ALLOWED = 'WITHDRAW_NOT_ALLOWED';

    public const VALIDATION_FAILED = 'VALIDATION_FAILED';

    /**
     * @param  array<string, mixed>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }

    public static function routeNotFound(string $businessType, string $reason = 'config_missing'): self
    {
        return new self(
            self::ROUTE_NOT_FOUND,
            422,
            "Approval route [{$businessType}] was not found ({$reason}).",
            ['business_type' => $businessType, 'reason' => $reason],
        );
    }

    public static function notFound(string $businessType, int $businessId): self
    {
        return new self(
            self::NOT_FOUND,
            404,
            "Approval subject [{$businessType}#{$businessId}] was not found.",
            ['business_type' => $businessType, 'business_id' => $businessId],
        );
    }

    public static function selfApprovalForbidden(): self
    {
        return new self(
            self::SELF_APPROVAL_FORBIDDEN,
            422,
            'Submitter cannot approve their own request.',
            ['reason' => 'self_approval'],
        );
    }

    public static function approverUnavailable(string $ref = ''): self
    {
        return new self(
            self::APPROVER_UNAVAILABLE,
            422,
            'No active approver is available for this route.',
            ['ref' => $ref, 'reason' => 'approver_unavailable'],
        );
    }

    public static function notPending(string $status): self
    {
        return new self(
            self::NOT_PENDING,
            409,
            "Approval is not pending (current status: {$status}).",
            ['current_status' => $status],
        );
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function conflict(string $message, array $errors = []): self
    {
        return new self(self::CONFLICT, 409, $message, $errors);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function forbidden(?string $message = null, array $errors = []): self
    {
        return new self(self::FORBIDDEN, 403, $message ?? __('Permission denied'), $errors);
    }

    public static function transferNotAllowed(): self
    {
        return new self(self::TRANSFER_NOT_ALLOWED, 403, 'Transfer is not allowed for this approval route.');
    }

    public static function withdrawNotAllowed(): self
    {
        return new self(self::WITHDRAW_NOT_ALLOWED, 403, 'Withdraw is not allowed for this approval route.');
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function validation(string $message, array $errors = []): self
    {
        return new self(self::VALIDATION_FAILED, 422, $message, $errors);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['code' => $this->errorCode, 'message' => $this->getMessage(), 'errors' => $this->errors];
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }
}
