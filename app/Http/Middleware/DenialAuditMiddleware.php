<?php

namespace App\Http\Middleware;

use App\Domain\Audit\OperationLogger;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Records result=denied B12 rows for HTTP 401/403/423 responses.
 *
 * Action is the lowercase HTTP method; object_type is the route name or request
 * path; object_id is the route "id" parameter when present; reason is the
 * HTTP exception message or "HTTP <status> <text>". Logging is best-effort:
 * failures are reported and never replace or alter the original response.
 */
class DenialAuditMiddleware
{
    public function __construct(private readonly OperationLogger $logger) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        if (in_array($status, [401, 403, 423], true) && ! $request->is('healthz', 'metrics')) {
            $this->record($request, $response);
        }

        return $response;
    }

    private function record(Request $request, Response $response): void
    {
        try {
            $route = $request->route();
            $routeName = $route instanceof Route ? $route->getName() : null;
            $path = $request->path();
            $objectType = is_string($routeName) && $routeName !== ''
                ? $routeName
                : ($path === '' ? '/' : $path);

            $objectId = null;
            if ($route instanceof Route) {
                $id = $route->parameter('id');

                if (is_string($id)) {
                    $objectId = $id;
                }
            }

            $this->logger->denied(
                action: Str::limit(strtolower($request->method()), 64, ''),
                objectType: Str::limit($objectType, 64, ''),
                reason: $this->reason($response),
                objectId: $objectId === null ? null : Str::limit($objectId, 64, ''),
            );
        } catch (Throwable $exception) {
            try {
                report($exception);
            } catch (Throwable) {
                // Reporting failure must never mask the original denial response.
            }
        }
    }

    private function reason(Response $response): string
    {
        $status = $response->getStatusCode();
        $exception = $response instanceof LaravelResponse || $response instanceof JsonResponse
            ? $response->exception
            : null;

        if ($exception instanceof HttpExceptionInterface && $exception->getMessage() !== '') {
            return Str::limit($exception->getMessage(), 255, '');
        }

        $text = Response::$statusTexts[$status] ?? '';

        return Str::limit(trim("HTTP {$status} {$text}"), 255, '');
    }
}
