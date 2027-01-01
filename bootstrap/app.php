<?php

use App\Domain\Agent\AgentException;
use App\Domain\Auth\V1\AuthException;
use App\Domain\Feature\FeatureDisabledException;
use App\Domain\Llm\LlmException;
use App\Domain\Pack\PackInstallException;
use App\Domain\Tenancy\TenantContextMiddleware;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\OpsMetricsController;
use App\Http\Middleware\ApiPayloadEncryptionMiddleware;
use App\Http\Middleware\ApiSignatureMiddleware;
use App\Http\Middleware\AuditContextMiddleware;
use App\Http\Middleware\AuditIdentityMiddleware;
use App\Http\Middleware\DenialAuditMiddleware;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureMfaCompliance;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\SetLocale;
use App\Http\Responses\ApiResponse;
use Erikwang2013\Security\Middleware\Laravel\SecurityMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // Stateless on purpose: no session middleware, so it still answers when PostgreSQL is down.
            Route::get('/healthz', HealthController::class);
            Route::get('/metrics', OpsMetricsController::class)->middleware('throttle:api');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Security runs before routing/auth/audit so blocked requests never touch the database; RequestId stays outermost for trace headers.
        $middleware->prepend([RequestId::class, SecurityMiddleware::class]);
        $middleware->append([AuditContextMiddleware::class, DenialAuditMiddleware::class]);
        $middleware->web(append: [AuditIdentityMiddleware::class, SetLocale::class]);
        $middleware->api(append: [AuditIdentityMiddleware::class, EnsureMfaCompliance::class, EnsurePasswordChanged::class, SetLocale::class]);
        // Throttle runs before signature and signature before payload encryption; auth sorts after encryption
        // so signed/encrypted requests are validated before authentication. AuditIdentity stays after auth.
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            ApiSignatureMiddleware::class,
            ApiPayloadEncryptionMiddleware::class,
            AuthenticatesRequests::class,
            AuditIdentityMiddleware::class,
            EnsureMfaCompliance::class,
            EnsurePasswordChanged::class,
            SetLocale::class,
            AuthenticatesSessions::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);
        // Tenant-scoped routes opt in with the "tenant" alias so anonymous/public API routes stay DB-free.
        // No priority entry: auth middleware still sorts ahead of it via AuthenticatesRequests, while
        // upstream route middleware listed before "tenant" (e.g. platform-admin gate) keeps its order.
        $middleware->alias([
            'tenant' => TenantContextMiddleware::class,
            'api-signature' => ApiSignatureMiddleware::class,
            'api-encrypt' => ApiPayloadEncryptionMiddleware::class,
            'feature' => EnsureFeatureEnabled::class,
        ]);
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

        $exceptions->render(function (FeatureDisabledException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return ApiResponse::error(
                $request,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                ['feature' => $exception->feature],
            );
        });

        $exceptions->render(function (AgentException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                $exception->errors,
            );
        });

        $exceptions->render(function (LlmException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                $exception->errors,
            );
        });

        $exceptions->render(function (PackInstallException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return ApiResponse::error(
                $request,
                $exception->errorCode,
                $exception->getMessage(),
                $exception->httpStatus,
                $exception->issues === [] ? [] : ['issues' => $exception->issues],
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

        $exceptions->render(function (TooManyRequestsHttpException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $response = ApiResponse::error($request, 'RATE_LIMITED', 'Too Many Requests.', 429);
            $response->headers->add($exception->getHeaders());

            return $response;
        });

        // Exception responses bypass middleware post-processing; attach the request ID and encrypt
        // them for encrypted API requests. The encryption marker header prevents double encryption.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request): Response {
            $requestId = Context::get(RequestId::ATTRIBUTE);

            if (is_string($requestId) && ! $response->headers->has(RequestId::HEADER)) {
                $response->headers->set(RequestId::HEADER, $requestId);
            }

            if ($request->is('api/*')) {
                return ApiPayloadEncryptionMiddleware::maybeEncryptResponse($request, $response);
            }

            return $response;
        });
    })->create();
