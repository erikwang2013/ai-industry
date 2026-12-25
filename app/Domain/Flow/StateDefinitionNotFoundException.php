<?php

namespace App\Domain\Flow;

use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Raised when core.pack_installed_definition has no state definition
 * (def_type=state, code=entity key) for the tenant.
 */
class StateDefinitionNotFoundException extends RuntimeException
{
    public readonly string $errorCode;

    public readonly int $httpStatus;

    public function __construct(
        public readonly int $tenantId,
        public readonly string $entityKey,
    ) {
        parent::__construct("State definition [{$entityKey}] was not found for tenant [{$tenantId}].");

        $this->errorCode = 'STATE_DEFINITION_NOT_FOUND';
        $this->httpStatus = 404;
    }

    public function render(Request $request): JsonResponse
    {
        return ApiResponse::error(
            $request,
            $this->errorCode,
            $this->getMessage(),
            $this->httpStatus,
            ['entity' => $this->entityKey, 'reason' => 'state_definition_not_found'],
        );
    }
}
