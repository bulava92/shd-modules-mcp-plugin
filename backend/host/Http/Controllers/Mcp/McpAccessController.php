<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\GoMcpInternalClient;
use App\Models\Api\McpOauthToken;
use App\Models\Organizations\Organization;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\AccessTokenLifecycleAdapter;
use App\Services\Audit\SystemActivityLogService;
use App\Services\Mcp\McpApiAccessBootstrapService;
use App\Services\Mcp\McpVisibleModulesReader;
use App\Services\Media\McpLogoDownloadService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use App\Support\MailStyler;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Enums\ProtocolVersion;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class McpAccessController extends Controller
{
    private const DIAGNOSTIC_ACTIONS = ['ping', 'server/discover', 'tools/list', 'resources/list', 'resources/templates/list', 'prompts/list'];

    /** Canonical i18n keys for MCP module labels (reusing existing shell/module/SystemMap keys without duplicates). */
    private const MODULE_LABEL_KEYS = [
        'blog' => 'Mcp_Module_Blog',
        'ai' => 'Mcp_Module_AiUsageLimits',
        'transport-and-admin' => 'Mcp_Module_TransportAdmin',
        'auth-profile' => 'Profile',
        'organizations' => 'Common_Organizations',
        'agents' => 'Common_Agents',
        'backups' => 'Mcp_Module_ControllerBackups',
        'controller-integrations' => 'SystemMap_ControllerIntegrations',
        'system-base' => 'Common_Shared_D5F228DF2857',
        'airbase' => 'Common_AirBase',
        'discussions' => 'Common_Shared_EE333BBE07EE',
        'notes' => 'Common_Notes',
        'knowledge' => 'Common_Shared_9EBBF732B400',
        'notifications' => 'Common_Notifications',
        'tasks' => 'Common_Tasks',
        'proposal' => 'Proposal_Title',
        'proposals' => 'Proposal_Title',
        'scheduling' => 'SystemMap_Scheduling',
        'calendar' => 'Calendar_Title',
        'finance' => 'Common_Shared_C0C779E3D32E',
        'documents' => 'Common_Documents',
        'short-links' => 'ShortLinks_Title',
        'inventory' => 'Mcp_Module_Inventory',
        'crm' => 'Common_CRM',
        'project-edit' => 'Mcp_Module_ProjectEdit',
        'repository-code' => 'Common_Shared_77B85DB45D1D',
        'scheme-editor-v2' => 'SystemMap_Schemes',
        'panel-visualization' => 'SystemMap_PanelVisualization',
        'project-client-cabinet' => 'SystemMap_ProjectClientCabinet',
        'quizzes' => 'Quizzes_Title',
        'tech-specs' => 'SystemMap_TechSpecs',
        'export' => 'Export_Title',
        'transcription' => 'Transcription_Title',
        'commissioning' => 'SystemMap_Commissioning',
        'procurement' => 'Procurement_Title',
        'training' => 'Training_Title',
        'installed-assets' => 'InstalledAssets_Title',
        'service-desk' => 'ServiceDesk_Title',
        'search' => 'Common_Search',
        'telegram' => 'Common_Telegram',
        'secrets' => 'SystemMap_Secrets',
        'status-page' => 'Mcp_Module_StatusPage',
        'gitea' => 'SystemMap_Gitea',
        'zulip' => 'Common_Shared_846CF5E0B23D',
        'dashboards' => 'Common_Shared_D31DE6484761',
        'projects-core' => 'Common_Projects',
        'files' => 'Section_Files',
        'services' => 'Common_Shared_8BB9E8B466FC',
        'realtime' => 'Mcp_Module_Realtime',
        'shared' => 'Mcp_Module_Shared',
        'alice' => 'Mcp_Module_Alice',
        'homekit' => 'Mcp_Module_HomeKit',
        'stations' => 'SystemMap_Stations',
        'voice-agent' => 'SystemMap_VoiceAgent',
        'home-app' => 'Mcp_Module_HomeApp',
        'analytics-hub' => 'AnalyticsHub_Title',
        'automation' => 'Automation_Title',
        'estimates' => 'Estimates_Title',
        'hr' => 'Hr_Title',
        'time-tracking' => 'TimeTracking_Title',
        'logical-schemes' => 'SystemMap_LogicalSchemes',
        'stickers' => 'Mcp_Module_Stickers',
        'calls' => 'Calls_Title',
        'mail' => 'Mail_Title',
    ];

    public function show(Request $request, GoMcpInternalClient $goMcp): JsonResponse|Response|View
    {
        $user = $this->userWithAccess($request, 'mcp.read');
        $wantsHtml = $this->wantsHtmlSurface($request);

        if (! $wantsHtml && strtolower(trim((string) $request->query('section', ''))) === 'tokens') {
            ['tokens' => $tokens, 'error' => $tokenError] = $this->loadTokensForUser((int) $user->id, $user, $request);

            return response()->json([
                'success' => $tokenError === null,
                'tokens' => $tokens,
                'tokens_error' => $tokenError,
                ...($tokenError !== null ? ['error' => $tokenError] : []),
            ], $tokenError['status'] ?? 200)->header('Cache-Control', 'no-store');
        }

        $organization = $this->requireOrganization($user, $request);
        $page = max(1, min(1000000, (int) $request->query('oauth_page', 1)));
        try {
            $oauth = app(McpApiAccessBootstrapService::class)->oauthPage((int) $user->id, (int) $organization->getKey(), $page);
        } catch (Throwable $exception) {
            report($exception);
            $oauth = ['oauth_page' => $page, 'oauth_error' => ['message' => tr('Common_ErrorLoading')]];
        }
        if (! $wantsHtml && $request->query('section') === 'oauth') {
            return response()->json($oauth, isset($oauth['oauth_error']) ? 503 : 200)->header('Cache-Control', 'no-store');
        }

        $canRunDiagnostics = $this->canAccess($user, 'auth-profile.transport.diagnostics', $request);
        $canManageTokens = $this->canAccess($user, 'mcp.manage', $request);
        $organizationId = (int) $organization->getKey();
        $catalogRequest = McpVisibleModulesReader::webCatalogRequest($request, $user);
        try {
            $allowedModules = $goMcp->allowedModules($user, $catalogRequest, [
                'organization_id' => $organizationId,
                'transport' => 'web',
                'prefer_rpc' => false,
            ]);
            $capabilities = $this->capabilities($user, $catalogRequest, $organizationId, $allowedModules, $goMcp);
        } catch (Throwable $exception) {
            report($exception);

            $errorPayload = [
                'code' => 'mcp_catalog_unavailable',
                'message' => tr('Mcp_Catalog_Unavailable'),
            ];

            if ($wantsHtml) {
                return response()->view('mcp.access', [
                    'mcpApiBootstrap' => app(McpApiAccessBootstrapService::class)->forMcpAccess(
                        $request,
                        $user,
                        null,
                        $errorPayload,
                    ),
                ])->header('Cache-Control', 'no-store');
            }

            return response()->json([
                'success' => false,
                'error' => $errorPayload,
            ], 503)->header('Cache-Control', 'no-store');
        }

        $tokenState = $this->loadTokensForUser((int) $user->id, $user, $request);

        $isDev = strcasecmp((string) $request->getHost(), (string) config('hosts.dev', 'dev-pm.shd.guru')) === 0
            || ($request->isFromTrustedProxy() && trim((string) $request->header('X-Forwarded-Prefix', '')) === '/dev');
        $mcpPublicBase = 'https://tun.shd.guru'.($isDev ? '/dev' : '');

        $payload = [
            'success' => true,
            'permissions' => [
                'read' => true,
                'manage' => $canManageTokens,
                'create' => $canManageTokens,
                'update' => $canManageTokens,
                'revoke' => $canManageTokens,
                'diagnostics' => $canRunDiagnostics,
            ],
            ...$oauth,
            'actor_id' => (int) $user->id,
            'organization_id' => (int) $organization->getKey(),
            'endpoint' => $mcpPublicBase.'/mcp',
            'organization' => [
                'name' => MailStyler::brandName(['user' => $user]),
                'logo_download_url' => route('mcp.access.logo'),
            ],
            'module_endpoints' => collect($capabilities['modules'])->mapWithKeys(fn (string $module) => [$module => $mcpPublicBase.'/'.$module.'/mcp'])->all(),
            'module_labels' => $this->moduleLabels($capabilities),
            'server' => ['name' => 'shd-mcp', 'version' => '2.0.1', 'protocol' => ProtocolVersion::LATEST->value, 'compatible_protocols' => ProtocolVersion::serverSupported()],
            'transport' => ['type' => 'SHD MCP Streamable HTTP', 'sessions' => false, 'sse' => false, 'protocol_header' => 'MCP-Protocol-Version'],
            'auth_methods' => ['OAuth 2.0 Authorization Code with PKCE', 'Authorization: Bearer'],
            'oauth' => [
                'authorization_server_metadata' => $mcpPublicBase.'/.well-known/oauth-authorization-server',
                'protected_resource_metadata' => $mcpPublicBase.'/.well-known/oauth-protected-resource/mcp',
            ],
            'tokens' => $tokenState['tokens'],
            'tokens_error' => $tokenState['error'],
            'capabilities' => $capabilities,
            'diagnostics' => $canRunDiagnostics ? self::DIAGNOSTIC_ACTIONS : [],
        ];

        if ($wantsHtml) {
            return response()->view('mcp.access', [
                'mcpApiBootstrap' => app(McpApiAccessBootstrapService::class)->forMcpAccess(
                    $request,
                    $user,
                    $payload,
                ),
            ])->header('Cache-Control', 'no-store');
        }

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    public function downloadLogo(Request $request, McpLogoDownloadService $logos): Response|JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.read');

        try {
            return $logos->response($user);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'success' => false,
                'error' => ['code' => 'mcp_logo_unavailable'],
            ], 422)->header('Cache-Control', 'no-store');
        }
    }

    public function runtimeConfig(Request $request): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.read');

        return response()->json([
            'accessUrl' => route('mcp.access'),
            'createUrl' => route('mcp.access.tokens.create'),
            'renameTemplate' => route('mcp.access.tokens.rename', ['token' => '__TOKEN__']),
            'diagnosticsUrl' => route('mcp.access.diagnostics'),
            'revokeTemplate' => route('mcp.access.tokens.revoke', ['token' => '__TOKEN__']),
        ])->header('Cache-Control', 'no-store');
    }

    public function createToken(Request $request): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120']]);
        $name = trim((string) ($data['name'] ?? '')) ?: tr('Mcp_Access_Title');

        $organization = $this->requireOrganization($user, $request);
        $headerKey = trim((string) $request->header('Idempotency-Key', ''));
        $bodyRaw = $request->input('idempotency_key');
        $bodyKey = is_string($bodyRaw) ? trim($bodyRaw) : '';
        $idempotencyKey = $headerKey !== '' ? $headerKey : $bodyKey;
        $resolvedKey = $idempotencyKey !== '' ? $idempotencyKey : null;
        try {
            $resp = app(AccessTokenLifecycleAdapter::class)->issueToken(
                user: $user,
                organization: $organization,
                tokenType: 'mcp',
                name: $name,
                scopes: [],
                idempotencyKey: $resolvedKey,
                request: $request,
            );
        } catch (RuntimeException $e) {
            return $this->accessErrorResponse($e);
        }
        $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
        $item = $this->formatAccessTokenView(is_array($result['token'] ?? null) ? $result['token'] : []);
        $plain = is_string($result['plain_secret'] ?? null) ? $result['plain_secret'] : '';
        $replayed = ($result['replayed'] ?? false) === true;
        if (! $replayed) {
            $this->activity()->log('mcp_token.create', [
                'organization_id' => (int) $organization->getKey(),
                'target_type' => 'user',
                'target_id' => (string) $user->id,
                'target_label' => (string) $user->username,
                'meta' => ['source' => 'mcp_access', 'token_id' => $item['id'], 'token_name' => $name],
            ]);
        }

        return response()->json([
            'success' => true,
            'outcome' => $replayed ? 'replayed' : 'issued',
            'message' => tr($replayed ? 'Mcp_TokenIssueUncertain' : 'Mcp_Token_Created'),
            'replayed' => $replayed,
            'token' => $replayed ? null : $plain,
            'item' => $item,
            'receipt' => [
                'status' => $replayed ? 'replayed' : 'issued',
                'idempotency_key' => $resolvedKey,
                'token_id' => $item['id'],
                'replayed' => $replayed,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function revokeToken(Request $request, int|string $token): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $organization = $this->requireOrganization($user, $request);
        try {
            $resp = app(AccessTokenLifecycleAdapter::class)->revokeToken($user, $organization, (string) $token, $request);
        } catch (RuntimeException $e) {
            return $this->accessErrorResponse($e);
        }
        $item = $this->formatAccessTokenView(is_array($resp['token'] ?? null) ? $resp['token'] : []);
        $this->activity()->log('mcp_token.revoke', [
            'organization_id' => (int) $organization->getKey(),
            'target_type' => 'user',
            'target_id' => (string) $user->id,
            'target_label' => (string) $user->username,
            'meta' => ['source' => 'mcp_access', 'token_id' => $item['id'], 'token_name' => (string) $item['name']],
        ]);

        return response()->json(['success' => true, 'message' => tr('Mcp_Token_Revoked'), 'item' => $item])->header('Cache-Control', 'no-store');
    }

    public function revokeOauthConnection(Request $request, string $connection): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $organization = $this->requireOrganization($user, $request);
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/D', $connection) === 1, 404);
        // Same SHA-256(client_id + NUL + resource) key as McpOauthToken::connectionKey.
        // This is the system OAuth database; a display label is never an identifier.
        $row = McpOauthToken::query()->where('user_id', (int) $user->getKey())
            ->where('organization_id', (int) $organization->getKey())
            ->whereRaw('SHA2(CONCAT(client_id, CHAR(0), resource), 256) = ?', [$connection])
            ->first(['client_id', 'resource']);
        abort_unless($row instanceof McpOauthToken, 404);
        $clientId = (string) $row->client_id;
        $resource = (string) $row->resource;
        try {
            $resp = app(AccessTokenLifecycleAdapter::class)->revokeOauthConnection(
                user: $user, organization: $organization, clientId: $clientId, resource: $resource, request: $request,
            );
        } catch (RuntimeException $e) {
            return $this->accessErrorResponse($e);
        }
        if (($resp['client_id'] ?? null) !== $clientId || ($resp['resource'] ?? null) !== $resource
            || ! is_int($resp['revoked_tokens'] ?? null) || $resp['revoked_tokens'] < 0
            || ! is_int($resp['consumed_codes'] ?? null) || $resp['consumed_codes'] < 0) {
            return $this->accessErrorResponse(new RuntimeException(tr('Mcp_Diagnostics_InvalidResponse'), 503));
        }
        $revokedCount = $resp['revoked_tokens'];
        $counts = ['key' => $connection, 'revoked_tokens' => $revokedCount, 'consumed_codes' => $resp['consumed_codes']];
        if ($revokedCount + $resp['consumed_codes'] === 0) {
            return response()->json(['success' => false, 'message' => tr('Mcp_OAuthNoChange'), ...$counts], 409)
                ->header('Cache-Control', 'no-store');
        }
        $this->activity()->log('mcp_oauth_connection.revoke', [
            'organization_id' => (int) $organization->getKey(),
            'target_type' => 'user',
            'target_id' => (string) $user->id,
            'target_label' => (string) $user->username,
            'meta' => ['source' => 'mcp_access', 'connection_key' => $connection, 'client_id' => $clientId, 'token_count' => $revokedCount, 'consumed_codes' => $resp['consumed_codes']],
        ]);

        return response()->json(['success' => true, 'message' => tr('Profile_McpOauth_Revoked'), ...$counts])->header('Cache-Control', 'no-store');
    }

    public function renameToken(Request $request, int|string $token): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => (string) tr('Required')]);
        }

        $organization = $this->requireOrganization($user, $request);
        try {
            $resp = app(AccessTokenLifecycleAdapter::class)->updateToken(
                user: $user,
                organization: $organization,
                tokenId: (string) $token,
                name: $name,
                scopes: null,
                request: $request,
            );
        } catch (RuntimeException $e) {
            return $this->accessErrorResponse($e);
        }
        $item = $this->formatAccessTokenView(is_array($resp['token'] ?? null) ? $resp['token'] : []);
        $this->activity()->log('mcp_token.rename', [
            'organization_id' => (int) $organization->getKey(),
            'target_type' => 'user',
            'target_id' => (string) $user->id,
            'target_label' => (string) $user->username,
            'meta' => ['source' => 'mcp_access', 'token_id' => $item['id'], 'token_name' => $name],
        ]);

        return response()->json(['success' => true, 'message' => tr('Mcp_Token_Updated'), 'item' => $item])->header('Cache-Control', 'no-store');
    }

    public function diagnostics(Request $request, GoMcpInternalClient $goMcp): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.read');
        abort_unless($this->canAccess($user, 'auth-profile.transport.diagnostics', $request), 403);
        $data = $request->validate(['action' => ['required', 'string'], 'token_id' => ['required', 'string', 'max:64']]);
        abort_unless(in_array($data['action'], self::DIAGNOSTIC_ACTIONS, true), 422);
        $organization = $this->requireOrganization($user, $request);
        try {
            $view = app(AccessTokenLifecycleAdapter::class)->tokenUsage($user, $organization, $data['token_id'], $request)['token'] ?? [];
        } catch (RuntimeException $e) {
            return $this->accessErrorResponse($e);
        }
        abort_unless(($view['token_id'] ?? null) === $data['token_id'] && ($view['token_type'] ?? null) === 'mcp'
            && ($view['status'] ?? null) === 'active' && (int) ($view['organization_id'] ?? 0) === (int) $organization->getKey(), 403);
        $started = hrtime(true);

        try {
            $diagnosticRequest = McpVisibleModulesReader::webCatalogRequest($request, $user);
            $result = $goMcp->catalogDiagnostics($user, $data['action'], $diagnosticRequest, [
                'organization_id' => (int) $organization->getKey(),
                'transport' => 'web',
                'prefer_rpc' => false,
            ]);
            $duration = (int) round((hrtime(true) - $started) / 1000000);

            return response()->json([
                'success' => true,
                'status' => 'internal_catalog_ok',
                'diagnostic_scope' => 'internal_catalog',
                'checks_external_ingress' => false,
                'checks_tool_invocation' => false,
                'duration_ms' => $duration,
                'summary' => $this->diagnosticSummary($data['action'], $result),
                'error' => null,
            ])->header('Cache-Control', 'no-store');
        } catch (Throwable $exception) {
            report($exception);
            $duration = (int) round((hrtime(true) - $started) / 1000000);

            return response()->json([
                'success' => false,
                'status' => 'error',
                'diagnostic_scope' => 'internal_catalog',
                'checks_external_ingress' => false,
                'checks_tool_invocation' => false,
                'duration_ms' => $duration,
                'summary' => [],
                'error' => tr('Mcp_Diagnostics_InvalidResponse'),
            ], 500)->header('Cache-Control', 'no-store');
        } finally {
            OrganizationModuleAccess::forgetCache();
        }
    }

    private function wantsHtmlSurface(Request $request): bool
    {
        if ($request->expectsJson() || $request->wantsJson() || $request->ajax()) {
            return false;
        }
        if (strtolower((string) $request->query('format', '')) === 'json') {
            return false;
        }

        return str_contains(strtolower((string) $request->header('Accept', '')), 'text/html');
    }

    private function userWithAccess(Request $request, string $operation): ShdUser
    {
        $user = $request->user();
        abort_unless($user instanceof ShdUser, 403);
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, $request);
        abort_unless($organization && app(OrganizationModuleAccess::class)->isEnabled($organization, 'mcp'), 404);
        abort_unless($this->canAccess($user, $operation, $request), 403);

        return $user;
    }

    private function canAccess(ShdUser $user, string $operation, ?Request $request = null): bool
    {
        return app(AccessDecisionService::class)->allows(
            $user,
            $operation,
            null,
            ['transport' => 'web', 'request' => $request],
        );
    }

    private function loadTokensForUser(int $userId, ?ShdUser $user = null, ?Request $request = null): array
    {
        try {
            return ['tokens' => $this->tokensForUser($userId, $user, $request), 'error' => null];
        } catch (Throwable $exception) {
            report($exception);
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : (int) $exception->getCode();
            $error = match (true) {
                $status === 403 || str_contains($exception->getMessage(), 'token_operation_forbidden') => [
                    'code' => 'mcp_tokens_forbidden', 'kind' => 'forbidden', 'status' => 403,
                    'message' => (string) tr('Common_AccessDenied'), 'retryable' => false,
                ],
                $status === 401 => [
                    'code' => 'mcp_tokens_unauthorized', 'kind' => 'unauthorized', 'status' => 401,
                    'message' => (string) tr('Common_AccessDenied'), 'retryable' => false,
                ],
                default => [
                    'code' => 'mcp_tokens_unavailable',
                    'kind' => $status === 429 ? 'rate_limited' : 'service_unavailable',
                    'status' => in_array($status, [429, 503, 504], true) ? $status : 503,
                    'message' => (string) tr('Common_ErrorLoading'),
                    'retryable' => true,
                ],
            };

            return ['tokens' => [], 'error' => $error];
        }
    }

    private function tokensForUser(int $userId, ?ShdUser $user = null, ?Request $request = null): array
    {
        $actor = $user ?? ShdUser::query()->find($userId);
        abort_unless($actor instanceof ShdUser, 403);
        $req = $request ?? (app()->bound('request') && app('request') instanceof Request ? app('request') : null);
        $organization = $this->requireOrganization($actor, $req);
        $resp = app(AccessTokenLifecycleAdapter::class)->listTokens($actor, $organization, 'mcp', $req);

        return array_map(
            fn (array $view): array => $this->formatAccessTokenView($view),
            is_array($resp['tokens'] ?? null) ? $resp['tokens'] : [],
        );
    }

    /** @param array<string, mixed> $view */
    private function formatAccessTokenView(array $view): array
    {
        $rawId = trim((string) ($view['token_id'] ?? ''));

        return [
            'id' => $rawId,
            'token_id' => $rawId,
            'type' => (string) ($view['token_type'] ?? 'mcp'),
            'name' => (string) ($view['name'] ?? ''),
            'prefix' => (string) ($view['mask'] ?? ''),
            'created_at' => $view['created_at'] ?? null,
            'last_used_at' => $view['last_used_at'] ?? null,
            'revoked_at' => $view['revoked_at'] ?? null,
            'status' => (string) ($view['status'] ?? 'active'),
            'scopes' => [],
            'usage_count' => (int) ($view['usage_count'] ?? 0),
            'history_since' => $view['history_since'] ?? null,
            'history_incomplete' => (bool) ($view['history_incomplete'] ?? false),
        ];
    }

    private function requireOrganization(ShdUser $user, ?Request $request): Organization
    {
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, $request);
        abort_unless($organization instanceof Organization, 404);

        return $organization;
    }

    private function accessErrorResponse(RuntimeException $e): JsonResponse
    {
        $code = (int) $e->getCode();
        if ($code === 0 && str_contains($e->getMessage(), 'token_operation_forbidden')) {
            $code = 403;
        }
        $status = in_array($code, [400, 401, 403, 404, 409, 422, 429, 503, 504], true) ? $code : 503;

        return response()->json(['success' => false, 'message' => $e->getMessage()], $status)
            ->header('Cache-Control', 'no-store');
    }

    /** @param list<string> $allowedModules */
    private function capabilities(
        ShdUser $user,
        Request $request,
        int $organizationId,
        array $allowedModules,
        GoMcpInternalClient $goMcp,
    ): array {
        $modules = app(McpVisibleModulesReader::class)->visibleModules($allowedModules);
        if (in_array('proposal', $modules, true)) {
            $modules = array_values(array_filter($modules, static fn (string $module): bool => $module !== 'proposals'));
        }
        $groups = array_fill_keys([...$modules, 'shared'], []);
        $moduleCapabilities = array_fill_keys([...$modules, 'shared'], []);
        $opts = ['organization_id' => $organizationId, 'transport' => 'web', 'prefer_rpc' => false];
        $tools = $goMcp->toolsList($user, $request, $opts);

        foreach ($tools as $tool) {
            $module = $tool->canonicalModule() ?: 'shared';
            if (! array_key_exists($module, $groups)) {
                $module = '';
                foreach ($tool->canonicalModules() as $candidate) {
                    if (array_key_exists($candidate, $groups)) {
                        $module = $candidate;
                        break;
                    }
                }
            }
            if ($module === '' || ! array_key_exists($module, $groups)) {
                continue;
            }

            $groups[$module][] = $tool->name();
            $capability = $tool->canonicalCapability();
            if ($capability !== '' && ! in_array($capability, $moduleCapabilities[$module], true)) {
                $moduleCapabilities[$module][] = $capability;
            }
        }

        $resources = array_values(array_filter(array_merge(
            array_map(
                static fn (array $r): string => (string) ($r['uri'] ?? ''),
                $goMcp->resourcesList($user, $request, $opts),
            ),
            array_map(
                static fn (array $rt): string => (string) ($rt['uri_template'] ?? ($rt['uriTemplate'] ?? '')),
                $goMcp->resourceTemplatesList($user, $request, $opts),
            ),
        ), static fn (string $uri): bool => $uri !== ''));

        $prompts = array_values(array_filter(array_map(
            static fn (array $p): string => (string) ($p['name'] ?? ''),
            $goMcp->promptsList($user, $request, $opts),
        ), static fn (string $name): bool => $name !== ''));

        return [
            'modules' => $modules,
            'tools_count' => count($tools),
            'tool_groups' => $groups,
            'module_capabilities' => $moduleCapabilities,
            'resources_count' => count($resources),
            'resources' => $resources,
            'prompts_count' => count($prompts),
            'prompts' => $prompts,
        ];
    }

    private function diagnosticSummary(string $action, array $result): array
    {
        return match ($action) {
            'server/discover' => ['server' => 'shd-mcp', 'version' => '2.0.1', 'protocols' => $result['supportedVersions'] ?? [], 'capabilities' => array_keys($result['capabilities'] ?? [])],
            'tools/list' => ['count' => count($result['tools'] ?? [])],
            'resources/list' => ['resources' => count($result['resources'] ?? [])],
            'resources/templates/list' => ['templates' => count($result['resourceTemplates'] ?? [])],
            'prompts/list' => ['count' => count($result['prompts'] ?? [])],
            default => ['pong' => true],
        };
    }

    private function moduleLabels(array $capabilities): array
    {
        $modules = array_values(array_unique(array_merge(
            array_map('strval', (array) ($capabilities['modules'] ?? [])),
            array_map('strval', array_keys((array) ($capabilities['tool_groups'] ?? []))),
        )));

        $labels = [];
        foreach ($modules as $module) {
            if ($module === '') {
                continue;
            }
            $key = self::MODULE_LABEL_KEYS[$module] ?? null;
            if ($key === null) {
                $labels[$module] = $module;

                continue;
            }
            $translated = tr($key);
            $labels[$module] = ($translated !== '' && ($translated !== $key || $key === 'Profile'))
                ? $translated
                : $module;
        }

        return $labels;
    }

    private function activity(): SystemActivityLogService
    {
        return app(SystemActivityLogService::class);
    }
}
