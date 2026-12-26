<?php

namespace App\Http\Responses;

use App\Http\Middleware\RequestId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * Wraps API v1 responses in the design 03 envelope:
 * success {code:0,message:"ok",data,request_id}; error {code,message,errors?,request_id}.
 */
final class ApiResponse
{
    public static function success(Request $request, mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json([
            'code' => 0,
            'message' => 'ok',
            'data' => $data,
            'request_id' => self::requestId($request),
        ], $status);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    public static function error(Request $request, string $code, string $message, int $status, array $errors = []): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = [
            'code' => $code,
            'message' => $message,
        ];

        if ($errors !== []) {
            $payload['errors'] = $errors;
        }

        $payload['request_id'] = self::requestId($request);

        return response()->json($payload, $status);
    }

    private static function requestId(Request $request): ?string
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return is_string($requestId) ? $requestId : null;
    }
}
