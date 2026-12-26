<?php

namespace App\Http\Middleware;

use App\Domain\Api\ApiPayloadCipher;
use App\Http\Responses\ApiResponse;
use Closure;
use Erikwang2013\Encryption\Exception\EncryptionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decrypts encrypted request bodies and encrypts JSON responses.
 *
 * Requests are encrypted when the configured header is "1"/"true" or when
 * force mode is on. Request bodies are base64-encoded ciphertext of a JSON
 * object or array; decrypted fields replace the request input so validation
 * and controllers read plaintext. Responses are encrypted as base64 with the
 * marker header set to "1" and Content-Type text/plain; charset=UTF-8.
 *
 * maybeEncryptResponse() is also used for exception and signature-error
 * responses, which bypass this middleware's post-processing.
 */
class ApiPayloadEncryptionMiddleware
{
    private const DEFAULT_HEADER = 'X-Payload-Encrypted';

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::isEncryptedRequest($request)) {
            return $next($request);
        }

        try {
            $cipher = ApiPayloadCipher::fromConfig();
        } catch (EncryptionException) {
            return ApiResponse::error($request, 'PAYLOAD_ENCRYPTION_MISCONFIGURED', 'Payload encryption is misconfigured.', 500);
        }

        $raw = $request->getContent();
        if (trim($raw) !== '') {
            try {
                $plaintext = $cipher->decrypt($raw);
            } catch (EncryptionException) {
                return ApiResponse::error($request, 'PAYLOAD_DECRYPT_FAILED', 'Payload decryption failed.', 400);
            }

            $decoded = json_decode($plaintext, true);
            if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                return ApiResponse::error($request, 'PAYLOAD_INVALID', 'Decrypted payload must be a JSON object or array.', 400);
            }

            $request->replace($decoded);
        }

        $response = $next($request);

        try {
            return self::encryptResponse($response, $cipher);
        } catch (EncryptionException) {
            return ApiResponse::error($request, 'PAYLOAD_ENCRYPTION_MISCONFIGURED', 'Payload encryption is misconfigured.', 500);
        }
    }

    public static function isEncryptedRequest(Request $request): bool
    {
        if (! (bool) config('api_security.encryption.enabled', false)) {
            return false;
        }

        if ((bool) config('api_security.encryption.force', false)) {
            return true;
        }

        $header = (string) config('api_security.encryption.header', self::DEFAULT_HEADER);
        $value = $request->headers->get($header);

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true'], true);
    }

    public static function maybeEncryptResponse(Request $request, Response $response): Response
    {
        if (! self::isEncryptedRequest($request)) {
            return $response;
        }

        try {
            return self::encryptResponse($response, ApiPayloadCipher::fromConfig());
        } catch (EncryptionException) {
            // Config/crypto failures keep the original error response readable.
            return $response;
        }
    }

    private static function encryptResponse(Response $response, ApiPayloadCipher $cipher): Response
    {
        $header = (string) config('api_security.encryption.header', self::DEFAULT_HEADER);
        if ($response->headers->get($header) === '1' || ! self::isJsonResponse($response)) {
            return $response;
        }

        $content = $response->getContent();
        if (! is_string($content) || $content === '') {
            return $response;
        }

        $response->setContent($cipher->encrypt($content));
        $response->headers->set($header, '1');
        $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->headers->remove('Content-Length');

        return $response;
    }

    private static function isJsonResponse(Response $response): bool
    {
        if ($response instanceof JsonResponse) {
            return true;
        }

        $contentType = $response->headers->get('Content-Type');

        return is_string($contentType) && str_contains(strtolower($contentType), 'json');
    }
}
