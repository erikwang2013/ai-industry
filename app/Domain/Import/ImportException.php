<?php

namespace App\Domain\Import;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Import failure mapped to the common API error envelope.
 */
class ImportException extends RuntimeException
{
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

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error($request, $this->errorCode, $this->getMessage(), $this->httpStatus, $this->errors);
    }

    /**
     * @param  list<array{row: int, field: string, message: string}>  $rows
     */
    public static function validationFailed(
        string $entity,
        string $checksum,
        string $batchId,
        array $rows,
        int $totalRows,
        string $message = 'Import validation failed; no rows were written.',
    ): self {
        return new self('IMPORT_VALIDATION_FAILED', 422, $message, [
            'batch_id' => $batchId,
            'entity' => $entity,
            'checksum' => $checksum,
            'counts' => ['total' => $totalRows, 'imported' => 0, 'failed' => $totalRows],
            'rows' => $rows,
        ]);
    }
}
