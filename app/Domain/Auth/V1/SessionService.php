<?php

namespace App\Domain\Auth\V1;

use App\Domain\Audit\OperationLogger;
use App\Models\SysUser;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Lists and revokes Sanctum API sessions (personal access tokens) for a user
 * or on behalf of an administrator. Never exposes token hashes or plaintext.
 */
final class SessionService
{
    public function __construct(private readonly OperationLogger $logger) {}

    /**
     * @return list<array{id: int, name: string, created_at: string|null, last_used_at: string|null, expires_at: string|null, is_current: bool}>
     */
    public function list(SysUser $user, ?int $currentTokenId = null): array
    {
        $tokens = $user->tokens()
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();

        $items = [];

        foreach ($tokens as $token) {
            $items[] = [
                'id' => (int) $token->id,
                'name' => (string) $token->name,
                'created_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'is_current' => $currentTokenId !== null && (int) $token->id === $currentTokenId,
            ];
        }

        return $items;
    }

    /**
     * @return array{id: int, name: string, revoked: bool}
     */
    public function revoke(
        SysUser $user,
        int $tokenId,
        ?int $currentTokenId = null,
        ?SysUser $actor = null,
        ?string $ip = null,
        string $terminal = 'api',
    ): array {
        $token = $user->tokens()->whereKey($tokenId)->first();

        if (! $token instanceof PersonalAccessToken) {
            throw new AuthException('SESSION_NOT_FOUND', 'Session not found.', 404);
        }

        if ($currentTokenId !== null && (int) $token->id === $currentTokenId) {
            throw new AuthException('SESSION_CURRENT', 'Cannot revoke the current session; use logout instead.', 422);
        }

        $name = (string) $token->name;
        $token->delete();

        $this->logger->log(
            action: 'session.revoke',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            after: ['session_id' => $tokenId, 'name' => $name],
            overrides: $this->auditOverrides($user, $actor, $ip, $terminal),
        );

        return ['id' => $tokenId, 'name' => $name, 'revoked' => true];
    }

    public function revokeOthers(
        SysUser $user,
        ?int $currentTokenId = null,
        ?SysUser $actor = null,
        ?string $ip = null,
        string $terminal = 'api',
    ): int {
        $query = $user->tokens();

        if ($currentTokenId !== null) {
            $query->where('id', '!=', $currentTokenId);
        }

        $count = (int) $query->delete();

        $this->logger->log(
            action: 'session.revoke_others',
            objectType: 'sys_user',
            objectId: (string) $user->id,
            after: ['revoked_count' => $count],
            overrides: $this->auditOverrides($user, $actor, $ip, $terminal),
        );

        return $count;
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int, terminal: string, ip?: string}
     */
    private function auditOverrides(SysUser $user, ?SysUser $actor, ?string $ip, string $terminal): array
    {
        /** @var array{tenant_id: int, actor_type: string, actor_id: int, terminal: string, ip?: string} $overrides */
        $overrides = [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => $actor !== null ? (int) $actor->id : (int) $user->id,
            'terminal' => $terminal,
        ];

        if ($ip !== null) {
            $overrides['ip'] = $ip;
        }

        return $overrides;
    }
}
