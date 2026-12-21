<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Api\McpHttpController;
use App\Http\Controllers\Controller;
use App\Mcp\Catalog\NativeCatalog;
use App\Mcp\Catalog\NativeCatalogPrompt;
use App\Mcp\Catalog\NativeCatalogResource;
use App\Mcp\Catalog\NativeCatalogResourceTemplate;
use App\Mcp\Catalog\NativeTool;
use App\Models\Api\McpAccessToken;
use App\Models\Api\McpOauthToken;
use App\Models\Organizations\Organization;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\AccessTokenLifecycleAdapter;
use App\Services\Audit\SystemActivityLogService;
use App\Services\Mcp\McpApiAccessBootstrapService;
use App\Services\Mcp\McpBatchAccessService;
use App\Services\Media\McpLogoDownloadService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use App\Support\MailStyler;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use RuntimeException;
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
        'grafana' => 'Common_Shared_D31DE6484761',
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

    public function show(Request $request, McpHttpController $mcpController): JsonResponse|View
    {
        $user = $this->userWithAccess($request, 'mcp.read');
        $wantsHtml = $this->wantsHtmlSurface($request);
        $canRunDiagnostics = $this->canAccess($user, 'auth-profile.transport.diagnostics', $request);
        $canManageTokens = $this->canAccess($user, 'mcp.manage', $request);
        $allowedModules = $mcpController->allowedModulesForUser($user);
        $catalogRequest = Request::createFrom($request);
        $catalogRequest->setUserResolver(static fn (): ShdUser => $user);
        $catalogRequest->attributes->set('mcp_module', '');
        $catalogRequest->attributes->set('mcp_allowed_modules', $allowedModules);
        try {
            $capabilities = $this->capabilities($catalogRequest, $allowedModules);
        } catch (Throwable $exception) {
            report($exception);

            $errorPayload = [
                'code' => 'mcp_catalog_unavailable',
                'message' => tr('Mcp_Catalog_Unavailable'),
            ];

            if ($wantsHtml) {
                return view('mcp.access', [
                    'mcpApiBootstrap' => app(McpApiAccessBootstrapService::class)->forMcpAccess(
                        $request,
                        $user,
                        null,
                        $errorPayload,
                    ),
                ]);
            }

            return response()->json([
                'success' => false,
                'error' => $errorPayload,
            ], 503)->header('Cache-Control', 'no-store');
        }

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
            ],
            'endpoint' => $mcpPublicBase.'/mcp',
            'organization' => [
                'name' => MailStyler::brandName(['user' => $user]),
                'logo_download_url' => route('mcp.access.logo'),
            ],
            'module_endpoints' => collect($capabilities['modules'])->mapWithKeys(fn (string $module) => [$module => $mcpPublicBase.'/'.$module.'/mcp'])->all(),
            'module_labels' => $this->moduleLabels($capabilities),
            'server' => ['name' => 'shd-mcp', 'version' => '2.0.1', 'protocol' => ProtocolVersion::LATEST->value, 'compatible_protocols' => ProtocolVersion::serverSupported()],
            'transport' => ['type' => 'Laravel MCP Streamable HTTP', 'sessions' => false, 'sse' => false, 'protocol_header' => 'MCP-Protocol-Version'],
            'auth_methods' => ['OAuth 2.0 Authorization Code with PKCE', 'Authorization: Bearer'],
            'oauth' => [
                'authorization_server_metadata' => $mcpPublicBase.'/.well-known/oauth-authorization-server',
                'protected_resource_metadata' => $mcpPublicBase.'/.well-known/oauth-protected-resource/mcp',
            ],
            'tokens' => $this->tokensForUser((int) $user->id, $user, $request),
            'capabilities' => $capabilities,
            'diagnostics' => $canRunDiagnostics ? self::DIAGNOSTIC_ACTIONS : [],
        ];

        if ($wantsHtml) {
            return view('mcp.access', [
                'mcpApiBootstrap' => app(McpApiAccessBootstrapService::class)->forMcpAccess(
                    $request,
                    $user,
                    $payload,
                ),
            ]);
        }

        return response()->json($payload);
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
        ]);
    }

    public function createToken(Request $request): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $data = $request->validate(['name' => ['nullable', 'string', 'max:120']]);
        $name = trim((string) ($data['name'] ?? '')) ?: tr('Mcp_Access_Title');

        if (config('access_service.enabled') === true) {
            $organization = $this->requireOrganization($user, $request);
            $idempotencyKey = trim((string) ($request->header('Idempotency-Key') ?: $request->input('idempotency_key', '')));
            try {
                $resp = app(AccessTokenLifecycleAdapter::class)->issueToken(
                    user: $user,
                    organization: $organization,
                    tokenType: 'mcp',
                    name: $name,
                    scopes: [],
                    idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
                    request: $request,
                );
            } catch (RuntimeException $e) {
                return $this->accessErrorResponse($e);
            }
            $result = is_array($resp['result'] ?? null) ? $resp['result'] : [];
            $item = $this->formatAccessTokenView(is_array($result['token'] ?? null) ? $result['token'] : []);
            $plain = is_string($result['plain_secret'] ?? null) ? $result['plain_secret'] : '';
            $this->activity()->log('mcp_token.create', ['target_type' => 'user', 'target_id' => (string) $user->id, 'target_label' => (string) $user->username, 'meta' => ['source' => 'mcp_access', 'token_id' => $item['id'], 'token_name' => $name]]);

            return response()->json(['success' => true, 'message' => tr('Mcp_Token_Created'), 'token' => $plain, 'item' => $item]);
        }

        abort_unless(McpAccessToken::tableAvailable(), 503);
        $plain = 'mcp_'.Str::random(56);
        $attributes = [
            'user_id' => (int) $user->id,
            'name' => $name,
            'token_prefix' => substr($plain, 0, 12),
            'token_hash' => hash('sha256', $plain),
        ];
        if (McpAccessToken::hasTokenTypeColumn()) {
            $attributes['token_type'] = 'mcp';
        }
        $token = McpAccessToken::query()->create($attributes);
        $this->activity()->log('mcp_token.create', ['target_type' => 'user', 'target_id' => (string) $user->id, 'target_label' => (string) $user->username, 'meta' => ['source' => 'mcp_access', 'token_id' => (int) $token->id, 'token_name' => $name]]);

        return response()->json(['success' => true, 'message' => tr('Mcp_Token_Created'), 'token' => $plain, 'item' => $this->formatToken($token)]);
    }

    public function revokeToken(Request $request, int|string $token): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');

        if (config('access_service.enabled') === true) {
            $organization = $this->requireOrganization($user, $request);
            try {
                $resp = app(AccessTokenLifecycleAdapter::class)->revokeToken($user, $organization, (string) $token, $request);
            } catch (RuntimeException $e) {
                return $this->accessErrorResponse($e);
            }
            $item = $this->formatAccessTokenView(is_array($resp['token'] ?? null) ? $resp['token'] : []);
            $this->activity()->log('mcp_token.revoke', ['target_type' => 'user', 'target_id' => (string) $user->id, 'target_label' => (string) $user->username, 'meta' => ['source' => 'mcp_access', 'token_id' => $item['id'], 'token_name' => (string) $item['name']]]);

            return response()->json(['success' => true, 'message' => tr('Mcp_Token_Revoked'), 'item' => $item]);
        }

        abort_unless(McpAccessToken::tableAvailable(), 503);
        $item = McpAccessToken::query()->mcp()->where('user_id', (int) $user->id)->findOrFail((int) $token);
        if ($item->revoked_at === null) {
            $item->revoked_at = now();
            $item->save();
        }
        $this->activity()->log('mcp_token.revoke', ['target_type' => 'user', 'target_id' => (string) $user->id, 'target_label' => (string) $user->username, 'meta' => ['source' => 'mcp_access', 'token_id' => (int) $item->id, 'token_name' => (string) $item->name]]);

        return response()->json(['success' => true, 'message' => tr('Mcp_Token_Revoked'), 'item' => $this->formatToken($item)]);
    }

    public function revokeOauthConnection(Request $request, string $connection): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');

        if (config('access_service.enabled') === true) {
            $organization = $this->requireOrganization($user, $request);
            $clientId = trim((string) $request->input('client_id', ''));
            if ($clientId === '' && preg_match('/\A[a-f0-9]{64}\z/D', $connection) === 1 && McpOauthToken::tableAvailable()) {
                $matched = McpOauthToken::query()
                    ->where('user_id', (int) $user->id)
                    ->get(['client_id', 'resource'])
                    ->first(static fn (McpOauthToken $tok): bool => hash_equals(
                        $connection,
                        McpOauthToken::connectionKey((string) $tok->client_id, (string) $tok->resource),
                    ));
                $clientId = $matched ? trim((string) $matched->client_id) : '';
            }
            $clientId = $clientId !== '' ? $clientId : trim($connection);
            abort_if($clientId === '', 404);

            try {
                $resp = app(AccessTokenLifecycleAdapter::class)->revokeOauthConnection($user, $organization, $clientId, $request);
            } catch (RuntimeException $e) {
                return $this->accessErrorResponse($e);
            }
            $revokedCount = (int) ($resp['revoked_tokens'] ?? 0);
            $this->activity()->log('mcp_oauth_connection.revoke', [
                'target_type' => 'user',
                'target_id' => (string) $user->id,
                'target_label' => (string) $user->username,
                'meta' => ['source' => 'profile', 'connection_key' => $connection, 'client_id' => $clientId, 'token_count' => $revokedCount],
            ]);

            return response()->json(['success' => true, 'message' => tr('Profile_McpOauth_Revoked')]);
        }

        abort_unless(McpOauthToken::tableAvailable(), 503);
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/D', $connection) === 1, 404);

        $tokenIds = McpOauthToken::query()
            ->where('user_id', (int) $user->id)
            ->get(['id', 'client_id', 'resource'])
            ->filter(static fn (McpOauthToken $token): bool => hash_equals(
                $connection,
                McpOauthToken::connectionKey((string) $token->client_id, (string) $token->resource),
            ))
            ->pluck('id')
            ->all();
        abort_if($tokenIds === [], 404);

        $revokedAt = now();
        $revokedCount = McpOauthToken::query()
            ->where('user_id', (int) $user->id)
            ->whereIn('id', $tokenIds)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => $revokedAt, 'updated_at' => $revokedAt]);

        $this->activity()->log('mcp_oauth_connection.revoke', [
            'target_type' => 'user',
            'target_id' => (string) $user->id,
            'target_label' => (string) $user->username,
            'meta' => ['source' => 'profile', 'connection_key' => $connection, 'token_count' => $revokedCount],
        ]);

        return response()->json(['success' => true, 'message' => tr('Profile_McpOauth_Revoked')]);
    }

    public function renameToken(Request $request, int|string $token): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.manage');
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => (string) tr('Required')]);
        }

        if (config('access_service.enabled') === true) {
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
                'target_type' => 'user',
                'target_id' => (string) $user->id,
                'target_label' => (string) $user->username,
                'meta' => ['source' => 'profile', 'token_id' => $item['id'], 'token_name' => $name],
            ]);

            return response()->json(['success' => true, 'message' => tr('Mcp_Token_Updated'), 'item' => $item]);
        }

        abort_unless(McpAccessToken::tableAvailable(), 503);
        $item = McpAccessToken::query()
            ->mcp()
            ->where('user_id', (int) $user->id)
            ->whereNull('revoked_at')
            ->findOrFail((int) $token);
        $item->name = $name;
        $item->save();
        $this->activity()->log('mcp_token.rename', [
            'target_type' => 'user',
            'target_id' => (string) $user->id,
            'target_label' => (string) $user->username,
            'meta' => ['source' => 'profile', 'token_id' => (int) $item->id, 'token_name' => $name],
        ]);

        return response()->json(['success' => true, 'message' => tr('Mcp_Token_Updated'), 'item' => $this->formatToken($item)]);
    }

    public function diagnostics(Request $request, McpHttpController $mcpController): JsonResponse
    {
        $user = $this->userWithAccess($request, 'mcp.read');
        abort_unless($this->canAccess($user, 'auth-profile.transport.diagnostics', $request), 403);
        $data = $request->validate(['action' => ['required', 'string'], 'token_id' => ['required', 'integer', 'min:1']]);
        abort_unless(in_array($data['action'], self::DIAGNOSTIC_ACTIONS, true), 422);
        $token = $this->ownsActiveToken((int) $user->id, (int) $data['token_id']);
        $currentOrganizationId = app(CurrentOrganizationResolver::class)->currentOrganizationId($user, $request);
        abort_unless($token instanceof McpAccessToken
            && $currentOrganizationId !== null
            && $currentOrganizationId > 0
            && (int) $token->organization_id === $currentOrganizationId, 403);
        $started = hrtime(true);
        $originalRequest = app('request');
        $diagnosticRequest = Request::createFrom($request);
        $diagnosticRequest->headers->remove('Authorization');
        $diagnosticRequest->headers->remove('X-Mcp-Token');
        $diagnosticRequest->setUserResolver(static fn (): ShdUser => $user);
        abort_unless($mcpController->bindTokenOrganization($diagnosticRequest, $user, (int) $token->organization_id), 403);
        $diagnosticRequest->attributes->set('mcp_token_prefix', (string) $token->token_prefix);
        $diagnosticRequest->attributes->set('mcp_token_authenticated', true);
        $diagnosticRequest->attributes->set('mcp_transport_authenticated', true);
        $diagnosticRequest->attributes->set('mcp_module', '');
        app()->instance('request', $diagnosticRequest);

        try {
            $result = $this->diagnosticResult($data['action'], $diagnosticRequest, $user, $mcpController);
            $duration = (int) round((hrtime(true) - $started) / 1000000);

            return response()->json([
                'success' => true,
                'status' => 'ok',
                'diagnostic_scope' => 'internal_catalog',
                'checks_external_ingress' => false,
                'checks_tool_invocation' => false,
                'duration_ms' => $duration,
                'summary' => $this->diagnosticSummary($data['action'], $result),
                'error' => null,
            ]);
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
            ], 500);
        } finally {
            $diagnosticRequest->attributes->remove('mcp_read_cache_enabled');
            OrganizationModuleAccess::forgetCache();
            app()->instance('request', $originalRequest);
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

    private function ownsActiveToken(int $userId, int $tokenId): ?McpAccessToken
    {
        return McpAccessToken::tableAvailable()
            ? McpAccessToken::query()->mcp()->where('user_id', $userId)->whereNull('revoked_at')->find($tokenId)
            : null;
    }

    private function tokensForUser(int $userId, ?ShdUser $user = null, ?Request $request = null): array
    {
        if (config('access_service.enabled') === true) {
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

        return McpAccessToken::tableAvailable() ? McpAccessToken::query()->mcp()->where('user_id', $userId)->orderByDesc('created_at')->get()->map(fn ($token) => $this->formatToken($token))->all() : [];
    }

    private function formatToken(McpAccessToken $token): array
    {
        return ['id' => (int) $token->id, 'type' => 'mcp', 'name' => (string) $token->name, 'prefix' => (string) $token->token_prefix, 'created_at' => optional($token->created_at)->toIso8601String(), 'last_used_at' => optional($token->last_used_at)->toIso8601String(), 'revoked_at' => optional($token->revoked_at)->toIso8601String(), 'status' => $token->revoked_at ? 'revoked' : 'active', 'scopes' => []];
    }

    /** @param array<string, mixed> $view */
    private function formatAccessTokenView(array $view): array
    {
        $rawId = trim((string) ($view['token_id'] ?? ''));
        $id = ctype_digit($rawId) ? (int) $rawId : $rawId;

        return [
            'id' => $id,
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
        $status = in_array($code, [400, 401, 403, 404, 409, 422, 429, 503, 504], true) ? $code : 503;

        return response()->json(['success' => false, 'message' => $e->getMessage()], $status)
            ->header('Cache-Control', 'no-store');
    }

    /** @param list<string> $allowedModules */
    private function capabilities(Request $request, array $allowedModules): array
    {
        $catalog = app(NativeCatalog::class);
        $modules = app(\App\Services\Mcp\McpVisibleModulesReader::class)->visibleModules($allowedModules);
        if (in_array('proposal', $modules, true)) {
            $modules = array_values(array_filter($modules, static fn (string $module): bool => $module !== 'proposals'));
        }
        $groups = array_fill_keys([...$modules, 'shared'], []);
        $moduleCapabilities = array_fill_keys([...$modules, 'shared'], []);
        $tools = $catalog->toolsForAccessibleModules($request);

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

        $resources = array_map(
            static fn (NativeCatalogResource $resource): string => $resource instanceof HasUriTemplate
                ? (string) $resource->uriTemplate()
                : $resource->uri(),
            $catalog->resourcesForRequest($request),
        );
        $prompts = array_map(static fn (NativeCatalogPrompt $prompt): string => $prompt->name(), $catalog->promptsForRequest($request));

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

    private function diagnosticResult(
        string $action,
        Request $diagnosticRequest,
        ShdUser $user,
        McpHttpController $mcpController,
    ): array {
        if ($action === 'ping') {
            return [];
        }

        if ($action === 'server/discover') {
            return [
                'supportedVersions' => ProtocolVersion::serverSupported(),
                'capabilities' => ['tools' => ['listChanged' => false], 'resources' => ['listChanged' => false], 'prompts' => ['listChanged' => false]],
            ];
        }

        $exportedCatalog = $this->loadExportedCatalog();
        if ($exportedCatalog !== null && class_exists(McpBatchAccessService::class)) {
            $diagnosticRequest->attributes->set('mcp_read_cache_enabled', true);
            $evaluation = app(McpBatchAccessService::class)->evaluateContext(
                $diagnosticRequest,
                $user,
                ['rpc_method' => $action, 'module' => ''],
                $exportedCatalog,
            );
            $allowedIds = $evaluation['allowed_ids'];

            return match ($action) {
                'tools/list' => ['tools' => $allowedIds],
                'resources/list' => ['resources' => $allowedIds],
                'resources/templates/list' => ['resourceTemplates' => $allowedIds],
                'prompts/list' => ['prompts' => $allowedIds],
                default => throw new \RuntimeException('Unknown native MCP diagnostic action.'),
            };
        }

        $allowedModules = class_exists(McpBatchAccessService::class)
            ? app(McpBatchAccessService::class)->allowedModulesForUser($diagnosticRequest, $user)
            : $mcpController->allowedModulesForUser($user);
        $diagnosticRequest->attributes->set('mcp_allowed_modules', $allowedModules);
        $catalog = app(NativeCatalog::class);

        return match ($action) {
            'tools/list' => ['tools' => $catalog->toolsForRequest($diagnosticRequest)],
            'resources/list' => ['resources' => array_values(array_filter(
                $catalog->resourcesForRequest($diagnosticRequest),
                static fn (NativeCatalogResource $resource): bool => ! ($resource instanceof NativeCatalogResourceTemplate),
            ))],
            'resources/templates/list' => ['resourceTemplates' => array_values(array_filter(
                $catalog->resourcesForRequest($diagnosticRequest),
                static fn (NativeCatalogResource $resource): bool => $resource instanceof NativeCatalogResourceTemplate,
            ))],
            'prompts/list' => ['prompts' => $catalog->promptsForRequest($diagnosticRequest)],
            default => throw new \RuntimeException('Unknown native MCP diagnostic action.'),
        };
    }

    /** @return array<string, mixed>|null */
    private function loadExportedCatalog(): ?array
    {
        $path = trim((string) config('mcp_internal.catalog_path', storage_path('app/mcp/mcp-catalog.json')));
        if ($path === '' || ! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)
            || ! is_array($decoded['tools'] ?? null)
            || ! is_array($decoded['resources'] ?? null)
            || ! is_array($decoded['resource_templates'] ?? null)
            || ! is_array($decoded['prompts'] ?? null)) {
            return null;
        }

        return $decoded;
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
