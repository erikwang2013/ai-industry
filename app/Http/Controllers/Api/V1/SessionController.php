<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Audit\AuditContext;
use App\Domain\Auth\V1\SessionService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SessionController extends Controller
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly AuditContext $auditContext,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();

        return ApiResponse::success($request, [
            'sessions' => $this->sessions->list($user, $this->currentTokenId($user)),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $result = $this->sessions->revoke(
            $user,
            (int) $id,
            $this->currentTokenId($user),
            null,
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, $result);
    }

    public function revokeOthers(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $count = $this->sessions->revokeOthers(
            $user,
            $this->currentTokenId($user),
            null,
            $request->ip(),
            $this->auditContext->terminal(),
        );

        return ApiResponse::success($request, ['revoked_count' => $count]);
    }

    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function currentTokenId(SysUser $user): int
    {
        $token = $user->currentAccessToken();

        return (int) $token->id;
    }
}
