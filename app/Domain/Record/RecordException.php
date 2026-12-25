<?php

namespace App\Domain\Record;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * RecordService failure mapped to the common API error envelope.
 */
class RecordException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message,
        public readonly array $errors = [],
        public readonly ?int $currentVersion = null,
    ) {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }

    public static function conflict(int $currentVersion, string $message = 'Version conflict.'): self
    {
        return new self(
            'CONFLICT',
            409,
            $message,
            ['version' => ["{$message} Current version is {$currentVersion}."]],
            $currentVersion,
        );
    }
}
