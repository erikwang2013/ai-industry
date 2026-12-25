<?php

use App\Domain\Auth\V1\AuthException;
use App\Domain\Tenancy\TenantContextMiddleware;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuditContextMiddleware;
use App\Http\Middleware\AuditIdentityMiddleware;
use App\Http\Middleware\DenialAuditMiddleware;
use App\Http\Middleware\RequestId;
use App\Http\Responses\ApiResponse;
use Erikwang2013\Security\Middleware\Laravel\SecurityMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Stateless on purpose: no session middleware, so it still answers when PostgreSQL is down.
            Route::get('/healthz', HealthController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security runs before routing/auth/audit so blocked requests never touch the database; RequestId stays outermost for trace headers.
        $middleware->prepend([RequestId::class, SecurityMiddleware::class]);
        $middleware->append([AuditContextMiddleware::class, DenialAuditMiddleware::class]);
        $middleware->web(append: [AuditIdentityMiddleware::class]);
        $middleware->api(append: [AuditIdentityMiddleware::class]);
        $middleware->appendToPriorityList(AuthenticatesRequests::class, AuditIdentityMiddleware::class);
        // Tenant-scoped routes opt in with the "tenant" alias so anonymous/public API routes stay DB-free.
        // No priority entry: auth middleware still sorts ahead of it via AuthenticatesRequests, while
        // upstream route middleware listed before "tenant" (e.g. platform-admin gate) keeps its order.
        $middleware->alias(['tenant' => TenantContextMiddleware::class]);
        $middleware->trimStrings(['old_password', 'new_password']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('healthz') || $request->expectsJson(),
        );

        $exceptions->render(function (AuthException $exception, Request $request): JsonResponse {
            return ApiResponse::error(
                $request,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                $exception->errors,
            );
        });

        $exceptions->render(function (ValidationException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error($request, 'VALIDATION_FAILED', $exception->getMessage(), 422, $exception->errors());
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error($request, 'UNAUTHENTICATED', 'Unauthenticated.', 401);
        });

        // Exception responses bypass middleware post-processing; still attach the resolved request ID.
        $exceptions->respond(function (Response $response): Response {
            $requestId = Context::get(RequestId::ATTRIBUTE);

            if (is_string($requestId) && ! $response->headers->has(RequestId::HEADER)) {
                $response->headers->set(RequestId::HEADER, $requestId);
            }

            return $response;
        });
    })->create();
