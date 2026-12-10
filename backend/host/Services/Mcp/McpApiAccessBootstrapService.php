<?php

// © 2026 Mark Kats. Все права защищены. Копирование и переработка запрещены.

namespace App\Services\Mcp;

use App\Models\Api\McpOauthToken;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use Illuminate\Http\Request;

class McpApiAccessBootstrapService
{
    public function __construct(
        private readonly AccessDecisionService $accessDecision
    ) {
    }

    /**
     * Build the Vue bootstrap payload for the /mcp/access surface.
     *
     * @param array<string, mixed>|null $accessPayload
     * @param array<string, mixed>|null $catalogError
     * @return array<string, mixed>
     */
    public function forMcpAccess(
        Request $request,
        ShdUser $user,
        ?array $accessPayload = null,
        ?array $catalogError = null
    ): array {
        $canManage = $this->canAccess($user, 'mcp.manage', $request);
        $canRunDiagnostics = $this->canAccess($user, 'auth-profile.transport.diagnostics', $request);
        $canApiRead = $this->canAccessApiDocs($user, $request);

        return [
            'mode' => 'mcp-access',
            'contract_version' => 'v1',
            'actor' => [
                'id' => (int) $user->id,
                'username' => (string) ($user->username ?? ''),
            ],
            'permissions' => [
                'mcp_read' => true,
                'mcp_manage' => $canManage,
                'create' => $canManage,
                'update' => $canManage,
                'revoke' => $canManage,
                'diagnostics' => $canRunDiagnostics,
                'api_read' => $canApiRead,
            ],
            'urls' => [
                'access' => route('mcp.access'),
                'runtime_config' => route('mcp.access.runtime_config'),
                'logo_download' => route('mcp.access.logo'),
                'token_create' => $canManage ? route('mcp.access.tokens.create') : null,
                'token_rename_template' => $canManage ? route('mcp.access.tokens.rename', ['token' => '__TOKEN__']) : null,
                'token_revoke_template' => $canManage ? route('mcp.access.tokens.revoke', ['token' => '__TOKEN__']) : null,
                'oauth_revoke_template' => $canManage ? route('mcp.access.oauth_connections.revoke', ['connection' => '__CONNECTION__']) : null,
                'diagnostics' => $canRunDiagnostics ? route('mcp.access.diagnostics') : null,
                'api_docs' => $canApiRead ? route('api.docs') : null,
                'api_schema' => $canApiRead ? route('api.docs.schema') : null,
                'plugin_repo' => 'https://github.com/bulava92/shd-mcp-plugin',
            ],
            'initial' => $accessPayload,
            'oauth_connections' => $this->oauthConnectionsForUser((int) $user->id),
            'catalog_error' => $catalogError,
        ];
    }

    /**
     * Build the Vue bootstrap payload for the /api/docs surface.
     *
     * @return array<string, mixed>
     */
    public function forApiDocs(
        Request $request,
        ShdUser $user,
        string $apiVersion,
        string $schemaUrl,
        string $introHtml
    ): array {
        $canMcpRead = $this->canAccess($user, 'mcp.read', $request);

        return [
            'mode' => 'api-docs',
            'contract_version' => 'v1',
            'actor' => [
                'id' => (int) $user->id,
                'username' => (string) ($user->username ?? ''),
            ],
            'permissions' => [
                'api_read' => true,
                'mcp_read' => $canMcpRead,
            ],
            'urls' => [
                'api_docs' => route('api.docs'),
                'api_schema' => $schemaUrl,
                'mcp_access' => $canMcpRead ? route('mcp.access') : null,
            ],
            'api_docs' => [
                'version' => $apiVersion,
                'oas_label' => 'OAS 3.0',
                'schema_url' => $schemaUrl,
                'intro_html' => $introHtml,
            ],
        ];
    }

    private function canAccess(ShdUser $user, string $operation, Request $request): bool
    {
        return $this->accessDecision->allows(
            $user,
            $operation,
            null,
            ['transport' => 'web', 'request' => $request],
        );
    }

    private function canAccessApiDocs(ShdUser $user, Request $request): bool
    {
        return $this->canAccess($user, 'api.read', $request)
            || $this->canAccess($user, 'admin-settings.diagnostics', $request);
    }

    /**
     * Return redacted OAuth connection metadata (never secrets or token hashes).
     *
     * @return list<array{key: string, name: string, resource: string, last_used_at: string|null, status: string}>
     */
    private function oauthConnectionsForUser(int $userId): array
    {
        if ($userId < 1 || ! McpOauthToken::tableAvailable()) {
            return [];
        }

        $now = now();
        $tokens = McpOauthToken::query()
            ->where('user_id', $userId)
            ->where(function ($query) use ($now): void {
                $query->whereNotNull('revoked_at')
                    ->orWhere(function ($query) use ($now): void {
                        $query->whereNull('revoked_at')
                            ->where(function ($query) use ($now): void {
                                $query->where('access_token_expires_at', '>', $now)
                                    ->orWhere('refresh_token_expires_at', '>', $now);
                            });
                    });
            })
            ->orderBy('created_at')
            ->get(['client_id', 'resource', 'last_used_at', 'revoked_at']);

        return $tokens
            ->groupBy(static fn (McpOauthToken $token): string => McpOauthToken::connectionKey(
                (string) $token->client_id,
                (string) $token->resource,
            ))
            ->map(static function ($connectionTokens, string $connectionKey): array {
                /** @var McpOauthToken $token */
                $token = $connectionTokens->first();
                $clientId = (string) $token->client_id;
                $clientParts = parse_url($clientId);
                $clientHost = is_array($clientParts) ? trim((string) ($clientParts['host'] ?? '')) : '';
                $clientName = preg_match('/\Amcp_[A-Za-z0-9_-]{16,128}\z/D', $clientId) === 1
                    ? tr('Profile_McpOauth_ChatGPT')
                    : ($clientHost !== '' ? $clientHost : tr('Profile_McpOauth_UnknownClient'));

                $resource = (string) $token->resource;
                $resourceParts = parse_url($resource);
                $resourceHost = is_array($resourceParts) ? trim((string) ($resourceParts['host'] ?? '')) : '';
                $resourcePort = is_array($resourceParts) && isset($resourceParts['port']) ? ':'.(int) $resourceParts['port'] : '';
                $resourcePath = is_array($resourceParts) ? trim((string) ($resourceParts['path'] ?? ''), '/') : '';
                $resourceLabel = $resourceHost.$resourcePort.($resourcePath !== '' ? '/'.$resourcePath : '');
                $lastUsedAt = $connectionTokens
                    ->pluck('last_used_at')
                    ->filter()
                    ->sortBy(static fn ($date): int => $date->getTimestamp())
                    ->last();

                return [
                    'key' => $connectionKey,
                    'name' => $clientName,
                    'resource' => $resourceLabel,
                    'last_used_at' => $lastUsedAt?->toIso8601String(),
                    'status' => $connectionTokens->contains(static fn (McpOauthToken $connectionToken): bool => $connectionToken->revoked_at === null)
                        ? 'active'
                        : 'revoked',
                ];
            })
            ->values()
            ->all();
    }
}
