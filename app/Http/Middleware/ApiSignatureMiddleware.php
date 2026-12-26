<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies HMAC-SHA256 request signatures and rejects replayed nonces.
 *
 * Canonical string (newline-joined, no trailing newline):
 *   METHOD\nREQUEST_URI\nTIMESTAMP\nNONCE\nSHA256_HEX_OF_RAW_BODY
 * where REQUEST_URI is $request->getRequestUri() (path plus query string) and
 * the raw body is hashed with sha256. The expected signature is
 * hash_hmac('sha256', canonical, secret) as 64 lowercase hex characters.
 *
 * Invalid signatures never consume the nonce; replay records are only written
 * after the HMAC comparison succeeds.
 */
class ApiSignatureMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('api_security.signature.enabled', false)) {
            return $next($request);
        }

        $secret = config('api_security.signature.secret', '');
        if (! is_string($secret) || strlen($secret) < 16) {
            return $this->error($request, 'SIGNATURE_MISCONFIGURED', 'API signature is misconfigured.', 500);
        }

        $timestamp = $request->headers->get((string) config('api_security.signature.timestamp_header', 'X-Timestamp'));
        $nonce = $request->headers->get((string) config('api_security.signature.nonce_header', 'X-Nonce'));
        $signature = $request->headers->get((string) config('api_security.signature.signature_header', 'X-Signature'));

        if (! is_string($timestamp) || $timestamp === ''
            || ! is_string($nonce) || $nonce === ''
            || ! is_string($signature) || $signature === '') {
            return $this->error($request, 'SIGNATURE_MISSING', 'Signature headers are required.', 401);
        }

        if (preg_match('/^\d+$/D', $timestamp) !== 1) {
            return $this->error($request, 'SIGNATURE_INVALID', 'Signature header format is invalid.', 401);
        }

        $tolerance = max(0, (int) config('api_security.signature.tolerance_seconds', 300));
        if (abs(now()->timestamp - (int) $timestamp) > $tolerance) {
            return $this->error($request, 'SIGNATURE_EXPIRED', 'Signature timestamp is outside the allowed window.', 401);
        }

        if (preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $nonce) !== 1
            || preg_match('/^[0-9a-fA-F]{64}$/D', $signature) !== 1) {
            return $this->error($request, 'SIGNATURE_INVALID', 'Signature header format is invalid.', 401);
        }

        $canonical = strtoupper($request->method())."\n"
            .$request->getRequestUri()."\n"
            .$timestamp."\n"
            .$nonce."\n"
            .hash('sha256', $request->getContent());

        $expected = hash_hmac('sha256', $canonical, $secret);
        if (! hash_equals($expected, strtolower($signature))) {
            return $this->error($request, 'SIGNATURE_INVALID', 'Signature verification failed.', 401);
        }

        $prefix = (string) config('api_security.signature.nonce_prefix', 'api:nonce:');
        $ttl = max(1, (int) config('api_security.signature.nonce_ttl_seconds', 600));
        if (! Cache::add($prefix.hash('sha256', $nonce), now()->timestamp, $ttl)) {
            return $this->error($request, 'REPLAY_DETECTED', 'Request replay detected.', 409);
        }

        return $next($request);
    }

    private function error(Request $request, string $code, string $message, int $status): Response
    {
        $response = ApiResponse::error($request, $code, $message, $status);

        return ApiPayloadEncryptionMiddleware::maybeEncryptResponse($request, $response);
    }
}
