<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\LaravelMcpHttp;
use App\Mcp\Catalog\OrganizationMcpAccess;
use App\Models\Agents\ProjectControllerModel;
use App\Models\Api\McpAccessToken;
use App\Models\Api\McpOauthToken;
use App\Models\Organizations\Organization;
use App\Models\Projects\ProjectRepo;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\CapabilityRegistry;
use App\Services\AirBase\AirBaseAccessService;
use App\Services\ControllerModules\ControllerSourceAccessService;
use App\Services\Crm\CrmAccessService;
use App\Services\Discussions\DiscussionAccessService;
use App\Services\Files\FilesAccessService;
use App\Services\Finance\FinanceAccessService;
use App\Services\Inventory\InventoryAccessService;
use App\Services\Notes\NoteAccessService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use App\Services\Access\ProjectEditMcpAccessService;
use App\Services\Mcp\PreviewFixtureSmokePolicy;
use App\Services\Mcp\PreviewFixtureSmokeRuntime;
use App\Services\Auth\TwoFactorService;
use App\Services\Proposals\ProposalAccessService;
use App\Services\Scheduling\SchedulingAccessService;
use App\Services\Services\ServicesAccessService;
use Illuminate\Contracts\Auth\Authenticatable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Mcp\Enums\RequestHeader;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Symfony\Component\HttpFoundation\Response;

class McpHttpController extends Controller
{
    use McpHttpAccessAuthorization;
    use McpProjectScopeAuthorization;
    use McpResourcesPromptsActions;
    use McpToolsExecutionActions;

    private const UNKNOWN_PROJECT_MODULE = '__unknown_project_module__';

    /** @var list<string> */
    private const SEARCH_MODULES = ['discussions', 'tasks', 'notes', 'crm', 'documents', 'finance'];

    private ?ShdUser $validatedMcpUser = null;

    /** A recognised MCP token whose user has no access to the requested module. */
    private bool $mcpTokenAccessDenied = false;

    private ?string $validatedOauthScope = null;

    private McpAccessToken|McpOauthToken|null $validatedTokenModel = null;

    private ?string $validatedTokenKind = null;

    /** Resolve the bearer identity for maintenance checks without module authorization or last-used updates. */
    public function authenticatedMaintenanceUser(Request $request): ?ShdUser
    {
        $route = $request->route();
        if ($route === null || ! in_array(LaravelMcpHttp::class, $route->gatherMiddleware(), true)) {
            return null;
        }

        return $this->authenticatedMaintenanceUserForInternal($request, trim((string) $request->route('module')));
    }

    /** Resolve the bearer identity for internal MCP maintenance checks without touching last_used_at. */
    public function authenticatedMaintenanceUserForInternal(Request $request, string $module = ''): ?ShdUser
    {
        return $this->resolveInternalIdentity($request, $module)['user'];
    }

    /**
     * Phase 1 of internal MCP authentication: resolve token identity & org binding in a single DB lookup
     * without touching last_used_at or performing module authorization (for maintenance check).
     *
     * @return array{
     *     resolved: bool,
     *     deferred_preview: bool,
     *     denied: bool,
     *     user: ?ShdUser,
     *     oauth_scope: ?string,
     *     token: string,
     *     token_model: McpAccessToken|McpOauthToken|null,
     *     token_kind: ?string
     * }
     */
    public function resolveInternalIdentity(Request $request, string $module = ''): array
    {
        $this->resetValidatedMcpState();

        $token = $this->extractToken($request);
        if ($token === '') {
            return [
                'resolved' => false,
                'deferred_preview' => false,
                'denied' => false,
                'user' => null,
                'oauth_scope' => null,
                'token' => '',
                'token_model' => null,
                'token_kind' => null,
            ];
        }

        if (str_starts_with($token, PreviewFixtureSmokePolicy::PREFIX) || str_starts_with($token, 'mcppv_')) {
            return [
                'resolved' => false,
                'deferred_preview' => true,
                'denied' => false,
                'user' => null,
                'oauth_scope' => null,
                'token' => $token,
                'token_model' => null,
                'token_kind' => null,
            ];
        }

        $valid = $this->isValidMcpToken($token, trim($module), touchLastUsed: false, identityOnly: true);

        return [
            'resolved' => $valid && $this->validatedMcpUser instanceof ShdUser,
            'deferred_preview' => false,
            'denied' => ! $valid && $this->mcpTokenAccessDenied,
            'user' => $valid ? $this->validatedMcpUser : null,
            'oauth_scope' => $valid ? $this->validatedOauthScope : null,
            'token' => $token,
            'token_model' => $valid ? $this->validatedTokenModel : null,
            'token_kind' => $valid ? $this->validatedTokenKind : null,
        ];
    }

    /**
     * Phase 2 of internal MCP authentication: reuse the identity resolved in Phase 1 to check
     * OAuth scope & module authorization and update last_used_at without a second token SELECT.
     *
     * @param  array{
     *     resolved: bool,
     *     deferred_preview: bool,
     *     denied: bool,
     *     user: ?ShdUser,
     *     oauth_scope: ?string,
     *     token: string,
     *     token_model: McpAccessToken|McpOauthToken|null,
     *     token_kind: ?string
     * }  $identity
     * @return array{authenticated: bool, denied: bool, user: ?ShdUser, oauth_scope: ?string, token: string}
     */
    public function finalizeInternalAuth(
        Request $request,
        array $identity,
        string $module = '',
        bool $touchLastUsed = true,
    ): array {
        $module = trim($module);

        if ($identity['deferred_preview']) {
            return $this->authenticateInternalRequest($request, $module, $touchLastUsed, identityOnly: false);
        }

        $user = $identity['user'];
        if (! $identity['resolved'] || ! $user instanceof ShdUser) {
            return [
                'authenticated' => false,
                'denied' => $identity['denied'],
                'user' => null,
                'oauth_scope' => null,
                'token' => $identity['token'],
            ];
        }

        if ($identity['token_kind'] === 'oauth' && ! str_contains((string) $identity['oauth_scope'], ' mcp ')) {
            Log::warning('MCP OAuth token rejected.', ['reason' => 'scope_missing']);

            return [
                'authenticated' => false,
                'denied' => false,
                'user' => null,
                'oauth_scope' => null,
                'token' => $identity['token'],
            ];
        }

        $this->validatedMcpUser = $user;
        $this->validatedOauthScope = $identity['oauth_scope'];
        $this->mcpTokenAccessDenied = false;

        if (! $this->userCanReadMcp($user, $module, 'read', null, $module !== '')) {
            Log::warning('MCP token rejected.', [
                'reason' => 'mcp_access_denied',
                'token_kind' => $identity['token_kind'],
                'user_id' => $user->id,
            ]);
            $this->mcpTokenAccessDenied = true;

            return [
                'authenticated' => false,
                'denied' => true,
                'user' => null,
                'oauth_scope' => null,
                'token' => $identity['token'],
            ];
        }

        $tokenModel = $identity['token_model'];
        if ($touchLastUsed && ($tokenModel instanceof McpAccessToken || $tokenModel instanceof McpOauthToken)) {
            $tokenModel->last_used_at = now();
            $tokenModel->save();
        }

        return [
            'authenticated' => true,
            'denied' => false,
            'user' => $user,
            'oauth_scope' => $identity['oauth_scope'],
            'token' => $identity['token'],
        ];
    }

    /**
     * Authenticate an internal MCP request (Bearer / OAuth / static / preview token + org binding + route access).
     *
     * @return array{authenticated: bool, denied: bool, user: ?ShdUser, oauth_scope: ?string, token: string}
     */
    public function authenticateInternalRequest(
        Request $request,
        string $module = '',
        bool $touchLastUsed = true,
        bool $identityOnly = false,
    ): array {
        $this->resetValidatedMcpState();

        $token = $this->extractToken($request);
        if ($token === '') {
            return [
                'authenticated' => false,
                'denied' => false,
                'user' => null,
                'oauth_scope' => null,
                'token' => '',
            ];
        }

        $valid = $this->isValidMcpToken($token, trim($module), $touchLastUsed, $identityOnly);
        if (! $valid || ! $this->validatedMcpUser instanceof ShdUser) {
            return [
                'authenticated' => false,
                'denied' => $this->mcpTokenAccessDenied,
                'user' => null,
                'oauth_scope' => null,
                'token' => $token,
            ];
        }

        return [
            'authenticated' => true,
            'denied' => false,
            'user' => $this->validatedMcpUser,
            'oauth_scope' => $this->validatedOauthScope,
            'token' => $token,
        ];
    }

    private function resetValidatedMcpState(): void
    {
        $this->validatedMcpUser = null;
        $this->mcpTokenAccessDenied = false;
        $this->validatedOauthScope = null;
        $this->validatedTokenModel = null;
        $this->validatedTokenKind = null;
    }

    public function extractBearerToken(Request $request): string
    {
        return $this->extractToken($request);
    }

    public function isKnownMcpModule(string $module): bool
    {
        $module = trim($module);

        return $module !== '' && in_array($module, $this->modules(), true);
    }

    /** @return list<string> */
    public function knownMcpModules(): array
    {
        return $this->modules();
    }

    public function canUserReadMcp(
        ShdUser $user,
        string $module = '',
        string $access = 'read',
        mixed $subject = null,
        bool $scopeProbe = false,
    ): bool {
        return $this->userCanReadMcp($user, $module, $access, $subject, $scopeProbe);
    }

    public function resolveExternalRootUrl(Request $request, string $externalPrefix = ''): ?string
    {
        $normalizedPrefix = $this->normalizeExternalPrefix($request, $externalPrefix);

        if ($request->attributes->get('mcp_internal_service_authenticated') === true) {
            $forwardedProto = strtolower(trim(explode(',', (string) $request->header('X-Forwarded-Proto', ''))[0]));
            $forwardedHost = trim(explode(',', (string) $request->header('X-Forwarded-Host', ''))[0]);
            if ($forwardedHost !== '' && preg_match('/\A[A-Za-z0-9.-]+(?::\d{1,5})?\z/D', $forwardedHost) === 1) {
                $scheme = in_array($forwardedProto, ['http', 'https'], true) ? $forwardedProto : $request->getScheme();

                return $scheme.'://'.$forwardedHost.$normalizedPrefix;
            }
        }

        if ($normalizedPrefix !== '') {
            $base = rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');

            return $base.$normalizedPrefix;
        }

        return null;
    }

    public function buildWwwAuthenticateHeader(
        Request $request,
        string $module = '',
        string $externalPrefix = '',
        string $externalPath = '',
    ): string {
        $module = trim($module);
        $normalizedPrefix = $this->normalizeExternalPrefix($request, $externalPrefix);

        $normalizedExternalPath = rtrim(trim($externalPath), '/');
        $isModuleRoot = $module !== '' && (
            $request->routeIs('mcp.module.root')
            || $normalizedExternalPath === '/'.$module.'/mcp'
            || ($normalizedPrefix !== '' && $normalizedExternalPath === $normalizedPrefix.'/'.$module.'/mcp')
        );

        // The internal FPM pool deliberately does not register public OAuth routes.
        $resource = $module === '' ? 'mcp' : ($isModuleRoot
            ? rawurlencode($module).'/mcp'
            : 'mcp/'.rawurlencode($module));
        $relativePath = '/.well-known/oauth-protected-resource/'.$resource;

        $externalRoot = $this->resolveExternalRootUrl($request, $normalizedPrefix);
        $base = $externalRoot !== null
            ? rtrim($externalRoot, '/')
            : rtrim($request->getSchemeAndHttpHost() ?: (string) config('app.url'), '/');
        $metadataUrl = $base.$relativePath;

        return 'Bearer resource_metadata="'.$metadataUrl.'", scope="mcp"';
    }

    private function normalizeExternalPrefix(Request $request, string $externalPrefix): string
    {
        $isTrustedInternal = $request->attributes->get('mcp_internal_service_authenticated') === true;
        $rawPrefix = trim($externalPrefix !== ''
            ? $externalPrefix
            : ($isTrustedInternal ? (string) $request->header('X-SHD-MCP-External-Prefix', '') : ''));
        if ($rawPrefix === '' || $rawPrefix === '/') {
            return '';
        }

        $candidate = '/'.trim($rawPrefix, '/');

        return preg_match('~^/[A-Za-z0-9_-]+$~', $candidate) === 1 ? $candidate : '';
    }

    public function discussionAttachment(Request $request, string $resource, int $attachment, string $kind): Response
    {
        $module = $resource === '_root' ? '' : $resource;
        abort_if($module !== '' && ! in_array($module, $this->modules(), true), 404);
        abort_unless($this->originAllowed($request), 403);
        $this->validatedMcpUser = null;
        $this->validatedOauthScope = null;
        $this->mcpTokenAccessDenied = false;
        $token = $this->extractToken($request);
        if ($token === '' || ! $this->isValidMcpToken($token, $module) || ! $this->validatedMcpUser instanceof ShdUser) {
            abort($this->mcpTokenAccessDenied ? 403 : 401);
        }

        $user = $this->validatedMcpUser;
        $request->setUserResolver(static fn (): ShdUser => $user);
        $request->attributes->set('mcp_token_authenticated', true);
        $request->attributes->set('mcp_transport_authenticated', true);
        $request->attributes->set('mcp_module', $module);
        $request->attributes->set('mcp_allowed_modules', $this->allowedModulesForUser($user));
        $guard = Auth::guard();
        $previousUser = $guard->user();
        $guard->setUser($user);
        try {
            $attachment = \App\Models\Discussions\DiscussionAttachment::query()->findOrFail($attachment);
            $controller = app(\App\Http\Controllers\Discussions\DiscussionController::class);
            return match ($kind) {
                'download' => $controller->downloadAttachment($request, $attachment),
                'preview' => $controller->previewAttachment($request, $attachment),
                'thumb' => $controller->thumbnailAttachment($request, $attachment),
                default => abort(404),
            };
        } finally {
            if ($previousUser instanceof Authenticatable) {
                $guard->setUser($previousUser);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
    }

    public function handleLaravelMcpTransport(Request $request, Closure $next): Response
    {
        $module = trim((string) $request->route('module'));
        $this->validatedMcpUser = null;
        $this->validatedOauthScope = null;
        if ($module !== '' && ! in_array($module, $this->modules(), true)) {
            abort(404);
        }

        if (! $this->originAllowed($request)) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32001, 'message' => 'Invalid Origin header.'],
            ], 403));
        }

        $token = $this->extractToken($request);
        $this->mcpTokenAccessDenied = false;
        if ($token !== '' && ! $this->isValidMcpToken($token, $module) && $this->mcpTokenAccessDenied) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32003, 'message' => 'MCP module access denied.'],
            ], 403));
        }
        if ($token === '' || $this->validatedMcpUser === null) {
            if ($token !== '') {
                Log::warning('MCP bearer token rejected.', [
                    'has_authorization_header' => $request->hasHeader('Authorization'),
                    'has_bearer_token' => true,
                ]);
            }

            $metadataUrl = $module === ''
                ? route('mcp.oauth.protected_resource_metadata')
                : ($request->routeIs('mcp.module.root')
                    ? route('mcp.oauth.protected_resource_metadata.module_root', ['module' => $module])
                    : route('mcp.oauth.protected_resource_metadata.module', ['module' => $module]));
            $response = response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32001, 'message' => 'Unauthorized MCP token.'],
            ], 401);
            $response->headers->set('WWW-Authenticate', 'Bearer resource_metadata="'.$metadataUrl.'", scope="mcp"');

            return $this->decorateLaravelMcpResponse($request, $response);
        }

        $user = $this->validatedMcpUser;
        if ($user instanceof ShdUser) {
            $request->setUserResolver(static fn (): ShdUser => $user);
        }
        $request->attributes->set('mcp_oauth_scope', $this->validatedOauthScope);
        $request->attributes->set('mcp_token', $token);
        $request->attributes->set('mcp_module', $module);
        $request->attributes->set('mcp_read_cache_enabled', true);
        try {
            $request->attributes->set(
                'mcp_allowed_modules',
                $user instanceof ShdUser ? $this->allowedModulesForUser($user) : [],
            );
        } finally {
            $request->attributes->remove('mcp_read_cache_enabled');
        }

        if (! $request->isJson()) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32600, 'message' => 'Content-Type must be application/json.'],
            ], 415));
        }

        $accept = strtolower((string) $request->header('Accept', ''));
        $acceptsJson = str_contains($accept, 'application/json')
            || str_contains($accept, 'application/*')
            || str_contains($accept, '*/*');
        $acceptsEventStream = str_contains($accept, 'text/event-stream');
        if (! $acceptsJson && ! $acceptsEventStream) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32600, 'message' => 'Accept must include application/json or text/event-stream.'],
            ], 406));
        }
        $request->attributes->set('mcp_wants_event_stream_only', $acceptsEventStream && ! $acceptsJson);

        $protocolVersion = trim((string) $request->header(RequestHeader::PROTOCOL_VERSION->value, ''));
        $rpcPayload = json_decode((string) $request->getContent(), true);
        $rpcMethod = is_array($rpcPayload) && is_string($rpcPayload['method'] ?? null)
            ? $rpcPayload['method']
            : '';
        $rpcParams = is_array($rpcPayload) && is_array($rpcPayload['params'] ?? null)
            ? $rpcPayload['params']
            : [];
        $legacyProtocolVersion = ProtocolVersion::V2025_11_25->value;
        $supportedProtocolVersions = [ProtocolVersion::LATEST->value, $legacyProtocolVersion];
        $requestHasLatestProtocol = $protocolVersion === ProtocolVersion::LATEST->value;
        $isLegacyEnvelope = $this->isLegacyMcpEnvelope($rpcPayload);
        $isLegacyInitialize = $rpcMethod === 'initialize'
            && ($rpcParams['protocolVersion'] ?? null) === $legacyProtocolVersion
            && ($protocolVersion === '' || $protocolVersion === $legacyProtocolVersion)
            && $isLegacyEnvelope;
        $isLegacyFollowUp = $rpcMethod !== 'initialize'
            && $protocolVersion === $legacyProtocolVersion
            && $isLegacyEnvelope;
        $isLegacyProtocolRequest = $isLegacyInitialize || $isLegacyFollowUp;
        $requestId = is_array($rpcPayload)
            && (is_int($rpcPayload['id'] ?? null) || is_string($rpcPayload['id'] ?? null))
            ? $rpcPayload['id']
            : null;

        if ($requestHasLatestProtocol && $rpcMethod === 'initialize') {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => $requestId,
                'error' => [
                    'code' => ErrorCode::METHOD_NOT_FOUND->value,
                    'message' => 'The method [initialize] was not found for this protocol version.',
                ],
            ], 404));
        }

        if (! $isLegacyProtocolRequest && ! $requestHasLatestProtocol) {
            $requestedProtocolVersion = $protocolVersion !== ''
                ? $protocolVersion
                : (is_string($rpcParams['protocolVersion'] ?? null) ? $rpcParams['protocolVersion'] : '');

            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => $requestId,
                'error' => [
                    'code' => ErrorCode::UNSUPPORTED_PROTOCOL_VERSION->value,
                    'message' => 'MCP protocol version is not supported.',
                    'data' => [
                        'supported' => $supportedProtocolVersions,
                        'requested' => $requestedProtocolVersion,
                    ],
                ],
            ], 400));
        }

        if (! $user instanceof ShdUser) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32001, 'message' => 'Unable to resolve MCP user.'],
            ], 401));
        }
        $request->attributes->set('mcp_token_authenticated', true);
        $request->attributes->set('mcp_transport_authenticated', true);
        $guard = Auth::guard();
        $previousUser = $guard->user();
        $guard->setUser($user);
        try {
            if (in_array($rpcMethod, ['tools/list', 'resources/list', 'resources/templates/list', 'prompts/list', 'resources/read', 'prompts/get', 'initialize', 'server/discover'], true)) {
                $request->attributes->set('mcp_read_cache_enabled', true);
            }
            $response = $isLegacyProtocolRequest
                ? $next($request)
                : app(ValidateMcpHeaders::class)->handle($request, $next);
        } finally {
            $request->attributes->remove('mcp_read_cache_enabled');
            if ($previousUser instanceof Authenticatable) {
                $guard->setUser($previousUser);
            } elseif (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }
        $transportStatus = $request->attributes->get('mcp_http_status');
        if (is_int($transportStatus) && $transportStatus >= 400 && $transportStatus <= 599) {
            $response->setStatusCode($transportStatus);
        }
        return $this->decorateLaravelMcpResponse($request, $response);
    }

    private function isLegacyMcpEnvelope(mixed $payload): bool
    {
        $params = is_array($payload) && is_array($payload['params'] ?? null)
            ? $payload['params']
            : [];
        $meta = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];

        return ! array_key_exists(MetaKey::PROTOCOL_VERSION->value, $meta)
            && ! array_key_exists(MetaKey::CLIENT_CAPABILITIES->value, $meta);
    }

    public function decorateLaravelMcpResponse(Request $request, Response $response): Response
    {
        $response->headers->add($this->headers());
        $response->headers->set('X-Accel-Buffering', 'no');
        $response->headers->set('Cache-Control', 'no-store, no-transform');

        $protocolVersion = trim((string) $request->header('MCP-Protocol-Version', ''));
        if ($protocolVersion !== '' && ! $response->headers->has('MCP-Protocol-Version')) {
            $response->headers->set('MCP-Protocol-Version', $protocolVersion);
        }

        $isStreamed = $response instanceof \Symfony\Component\HttpFoundation\StreamedResponse;
        if (! $isStreamed && $request->attributes->get('mcp_wants_event_stream_only') === true) {
            $content = (string) $response->getContent();
            $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
            if ($content !== '' && ! str_contains($contentType, 'text/event-stream')) {
                $lines = preg_split("/\r\n|\n|\r/", $content) ?: [$content];
                $ssePayload = "event: message\n".implode("\n", array_map(static fn (string $line): string => 'data: '.$line, $lines))."\n\n";
                $response->setContent($ssePayload);
                $response->headers->set('Content-Type', 'text/event-stream; charset=utf-8');
                $response->headers->set('Content-Length', (string) strlen($ssePayload));
            }
        } elseif (! $isStreamed && ! $response->headers->has('Content-Length')) {
            $content = $response->getContent();
            if (is_string($content)) {
                $response->headers->set('Content-Length', (string) strlen($content));
            }
        }

        return $response;
    }

    private function mcpNativeOperationError(array $payload, string $module): ?array
    {
        $scopeError = $this->mcpProjectScopeError($payload, $module);
        if ($scopeError !== null) {
            return $scopeError;
        }
        $controllerSourceOperationError = $this->mcpControllerSourceOperationError($payload);
        if ($controllerSourceOperationError !== null) {
            return $controllerSourceOperationError;
        }
        $zulipOperationError = $this->mcpZulipOperationError($payload, $module);
        if ($zulipOperationError !== null) {
            return $zulipOperationError;
        }
        $dashboardsOperationError = $this->mcpDashboardsOperationError($payload, $module);
        if ($dashboardsOperationError !== null) {
            return $dashboardsOperationError;
        }

        $giteaOperationError = $this->mcpGiteaOperationError($payload, $module);
        if ($giteaOperationError !== null) {
            return $giteaOperationError;
        }

        foreach ([
            fn (): ?array => $this->mcpFilesOperationError($payload),
            fn (): ?array => $this->mcpAirBaseOperationError($payload),
            fn (): ?array => $this->mcpTasksOperationError($payload, $module),
            fn (): ?array => $this->mcpTimeTrackingOperationError($payload, $module),
            fn (): ?array => $this->mcpDocumentsOperationError($payload, $module),
            fn (): ?array => $this->mcpNotesOperationError($payload),
            fn (): ?array => $this->mcpDiscussionOperationError($payload),
            fn (): ?array => $this->mcpCrmOperationError($payload),
            fn (): ?array => $this->mcpInventoryOperationError($payload),
            fn (): ?array => $this->mcpServicesOperationError($payload),
            fn (): ?array => $this->mcpSchedulingOperationError($payload),
            fn (): ?array => $this->mcpProposalOperationError($payload),
            fn (): ?array => $this->mcpFinanceOperationError($payload),
        ] as $check) {
            $error = $check();
            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    public function authorizeNativeTool(Request $request, string $tool, array $arguments): ?\Laravel\Mcp\Response
    {
        return $this->authorizeNativeOperation($request, $tool, $arguments, false);
    }

    public function authorizeNativeResourceTool(Request $request, string $tool, array $arguments): ?\Laravel\Mcp\Response
    {
        return $this->authorizeNativeOperation($request, $tool, $arguments, true);
    }

    /**
     * Object/domain-specific validation for requests already authorized by shd-server-access
     * (verified via single-use X-SHD-Access-Exec-Context). Validates facade payload shape,
     * AirBase maintenance/canonical base_public_id, and controller MCP toggle without
     * re-entering general ACL.
     */
    public function validateNativeToolObjectDomain(Request $request, string $tool, array $arguments, bool $resourceRead = false): ?\Laravel\Mcp\Response
    {
        $user = $request->user();
        $scope = $request->attributes->get('mcp_oauth_scope');
        $this->validatedOauthScope = is_string($scope) ? $scope : null;
        $this->validatedMcpUser = $user instanceof ShdUser ? $user : null;
        if (! $user instanceof ShdUser) {
            return \Laravel\Mcp\Response::error('Unable to resolve MCP user.');
        }

        $payload = $this->mcpAuthorizationPayload([
            'jsonrpc' => '2.0',
            'id' => 'native-tool-domain-validation',
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ],
        ]);
        if ($payload === null) {
            return \Laravel\Mcp\Response::error('[invalid_arguments] MCP arguments are invalid.');
        }

        $module = trim((string) $request->attributes->get('mcp_module', ''));
        $error = $this->mcpNativeToolObjectDomainError($payload, $module);
        if ($error === null) {
            return null;
        }

        if ($resourceRead && in_array($error['status'] ?? null, [403, 404, 422], true)) {
            throw \App\Mcp\Catalog\McpSelectorException::withMessages(['uri' => 'Resource not found.']);
        }

        return $this->nativeToolAuthorizationFailureResponse($error, $tool);
    }

    private function authorizeNativeOperation(Request $request, string $tool, array $arguments, bool $resourceRead): ?\Laravel\Mcp\Response
    {
        $user = $request->user();
        $scope = $request->attributes->get('mcp_oauth_scope');
        $this->validatedOauthScope = is_string($scope) ? $scope : null;
        $this->validatedMcpUser = $user instanceof ShdUser ? $user : null;
        if (! $user instanceof ShdUser) {
            return \Laravel\Mcp\Response::error('Unable to resolve MCP user.');
        }

        $payload = $this->mcpAuthorizationPayload([
            'jsonrpc' => '2.0',
            'id' => 'native-tool-authorization',
            'method' => 'tools/call',
            'params' => [
                'name' => $tool,
                'arguments' => $arguments,
            ],
        ]);
        if ($payload === null) {
            return \Laravel\Mcp\Response::error('[invalid_arguments] MCP arguments are invalid.');
        }
        $module = trim((string) $request->attributes->get('mcp_module', ''));
        $error = $this->mcpNativeOperationError($payload, $module);
        if ($error === null) {
            return null;
        }

        // Preserve the selector failure before tool responses lose their HTTP status.
        if ($resourceRead && in_array($error['status'] ?? null, [403, 404, 422], true)) {
            throw \App\Mcp\Catalog\McpSelectorException::withMessages(['uri' => 'Resource not found.']);
        }

        return $this->nativeToolAuthorizationFailureResponse($error, $tool);
    }

    /** @param array{status?:int,body?:string} $error */
    private function nativeToolAuthorizationFailureResponse(array $error, string $tool): \Laravel\Mcp\Response
    {
        if ((int) ($error['status'] ?? 0) === 403) {
            $decoded = json_decode((string) ($error['body'] ?? ''), true);
            $contract = is_array($decoded) && is_array($decoded['error']['data']['error'] ?? null)
                ? $decoded['error']['data']['error']
                : null;
            if (is_array($contract)) {
                $fallbackCode = trim((string) ($contract['code'] ?? 'mcp_access_disabled'));
                $fallbackMessage = trim((string) ($contract['message'] ?? 'MCP access is disabled for this controller.'));

                return app(\App\Mcp\Catalog\NativeToolErrorMapper::class)
                    ->fromFailurePayload(['error' => $contract], $tool, 403)
                    ->responses()
                    ->first()
                    ?? \Laravel\Mcp\Response::error('['.$fallbackCode.'] '.$fallbackMessage);
            }

            return app(\App\Mcp\Catalog\NativeToolErrorMapper::class)
                ->fromFailurePayload([], $tool, 403)
                ->responses()
                ->first()
                ?? \Laravel\Mcp\Response::error('[http_403] The MCP operation was rejected with HTTP 403.');
        }

        $decoded = json_decode((string) ($error['body'] ?? ''), true);
        $message = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? trim((string) ($decoded['error']['message'] ?? ''))
            : '';

        return \Laravel\Mcp\Response::error($message !== '' ? $message : 'MCP tool access denied.');
    }

    public function prepareAiPanelToolContext(Request $request, ShdUser $user, string $module): bool
    {
        $module = trim($module);
        if ($module === 'proposals') {
            $module = 'proposal';
        }
        if ($module === 'cal' || $module === 'calendar-agenda') {
            $module = 'calendar';
        }
        if (! in_array($module, ['airbase', 'discussions', 'knowledge', 'notes', 'scheme-editor-v2', 'logical-schemes', 'proposal', 'agents', 'backups', 'tasks', 'scheduling', 'calendar', 'estimates', 'time-tracking', 'automation'], true)) {
            return false;
        }
        $request->setUserResolver(static fn (): ShdUser => $user);
        $request->attributes->set('ai_agent_authenticated', true);
        $request->attributes->set('mcp_module', $module);
        $request->attributes->set('mcp_allowed_modules', [$module]);
        $request->attributes->set('ai_panel_mcp_module', $module);

        return $this->userCanReadMcp($user, $module);
    }

    public function prepareAiPanelRootToolContext(Request $request, ShdUser $user): bool
    {
        $request->setUserResolver(static fn (): ShdUser => $user);
        $request->attributes->set('ai_agent_authenticated', true);
        $request->attributes->set('mcp_module', '');
        $request->attributes->remove('ai_panel_mcp_module');
        $request->attributes->set('mcp_allowed_modules', $this->allowedModulesForUser($user));

        return $this->userCanReadMcp($user);
    }

    public function prepareAiPanelRootToolWriteContext(Request $request, ShdUser $user): bool
    {
        return $this->prepareAiPanelRootToolContext($request, $user)
            && $this->prepareAiPanelRootToolManageContext($request, $user);
    }

    public function prepareAiPanelRootToolManageContext(Request $request, ShdUser $user): bool
    {
        $request->setUserResolver(static fn (): ShdUser => $user);
        $request->attributes->set('ai_agent_authenticated', true);
        $request->attributes->set('mcp_module', '');
        $request->attributes->remove('ai_panel_mcp_module');
        $request->attributes->set('mcp_allowed_modules', $this->allowedModulesForUser($user));

        return $this->userCanReadMcp($user, '', 'edit');
    }

    public function validateNativeResourceObjectDomain(Request $request, string $uri): ?\Laravel\Mcp\Response
    {
        $user = $request->user();
        $this->validatedMcpUser = $user instanceof ShdUser ? $user : null;
        if (! $user instanceof ShdUser) {
            return \Laravel\Mcp\Response::error('Unable to resolve MCP user.');
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => 'native-resource-domain-validation',
            'method' => 'resources/read',
            'params' => ['uri' => $uri],
        ];
        $error = $this->mcpNativeResourceObjectDomainError($payload, $uri, trim((string) $request->attributes->get('mcp_module', '')));
        if ($error === null) {
            return null;
        }

        $decoded = json_decode((string) ($error['body'] ?? ''), true);
        $message = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? trim((string) ($decoded['error']['message'] ?? ''))
            : '';

        if (in_array($error['status'] ?? null, [403, 404, 422], true)) {
            throw \App\Mcp\Catalog\McpSelectorException::withMessages(['uri' => $message !== '' ? $message : 'MCP resource access denied.']);
        }

        return \Laravel\Mcp\Response::error($message !== '' ? $message : 'MCP resource access denied.');
    }

    public function authorizeNativeResource(Request $request, string $uri): ?\Laravel\Mcp\Response
    {
        $user = $request->user();
        $this->validatedMcpUser = $user instanceof ShdUser ? $user : null;
        if (! $user instanceof ShdUser) {
            return \Laravel\Mcp\Response::error('Unable to resolve MCP user.');
        }

        $error = $this->mcpProjectScopeError([
            'jsonrpc' => '2.0',
            'id' => 'native-resource-authorization',
            'method' => 'resources/read',
            'params' => ['uri' => $uri],
        ], trim((string) $request->attributes->get('mcp_module', '')));
        if ($error === null) {
            return null;
        }

        $decoded = json_decode((string) ($error['body'] ?? ''), true);
        $message = is_array($decoded) && is_array($decoded['error'] ?? null)
            ? trim((string) ($decoded['error']['message'] ?? ''))
            : '';

        if (($error['status'] ?? null) === 403) {
            throw \App\Mcp\Catalog\McpSelectorException::withMessages(['uri' => $message !== '' ? $message : 'MCP resource access denied.']);
        }

        return \Laravel\Mcp\Response::error($message !== '' ? $message : 'MCP resource access denied.');
    }

    public function auditNativeToolCall(
        Request $request,
        string $tool,
        array $arguments,
        int $durationMs,
        \Laravel\Mcp\Response|\Laravel\Mcp\ResponseFactory|string $response,
        ?string $attemptId = null,
    ): void {
        $responses = $response instanceof \Laravel\Mcp\ResponseFactory
            ? $response->responses()
            : collect([$response instanceof \Laravel\Mcp\Response ? $response : \Laravel\Mcp\Response::text($response)]);
        $first = $responses->first();
        $isError = $responses->contains(fn (\Laravel\Mcp\Response $item): bool => $item->isError());
        $structuredContent = $response instanceof \Laravel\Mcp\ResponseFactory
            ? $response->getStructuredContent()
            : null;
        $responseMeta = $response instanceof \Laravel\Mcp\ResponseFactory
            ? $response->getMeta()
            : null;
        $contentText = $first !== null ? (string) $first->content() : '';
        $result = [
            'isError' => $isError,
            'structuredContent' => $structuredContent,
            'content' => [['type' => 'text', 'text' => $contentText]],
        ];
        if (is_array($responseMeta) && $responseMeta !== []) {
            $result['_meta'] = $responseMeta;
        }
        $body = json_encode([
            'result' => $result,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $module = trim((string) $request->attributes->get('mcp_module', ''));
        $payload = [
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ];

        $logContext = [
            'tool' => $tool,
            'module' => $module !== '' ? $module : 'all',
            'duration_ms' => $durationMs,
            'response_status' => 200,
        ];
        if ($attemptId !== null && $attemptId !== '') {
            $logContext['attempt_id'] = $attemptId;
        }
        Log::info('mcp_tool_call', $logContext);
        $this->auditToolCall(
            trim((string) $request->attributes->get('mcp_token', '')),
            $payload,
            $module,
            $durationMs,
            ['status' => 200, 'body' => is_string($body) ? $body : ''],
            $attemptId,
        );

        if ($durationMs >= 1000) {
            Log::warning('mcp_slow_request', [
                'method' => 'tools/call',
                'tool' => $tool,
                'module' => $module !== '' ? $module : 'all',
                'duration_ms' => $durationMs,
                'response_status' => 200,
                'response_bytes' => strlen((string) $body),
            ]);
        }
    }

    private function realtimeSubscriptionForUri(string $uri): ?array
    {
        $parsed = parse_url($uri);
        if (($parsed['scheme'] ?? '') !== 'shd' || ($parsed['host'] ?? '') !== 'realtime') {
            return null;
        }
        $parts = explode(':', trim((string) ($parsed['path'] ?? ''), '/'));
        $module = array_shift($parts);
        if (! in_array($module, ['notifications', 'tasks', 'crm', 'finance', 'documents', 'inventory', 'airbase', 'discussions', 'notes', 'agents', 'pdf-scheme-editor', 'scheduling', 'calendar', 'proposals'], true)) {
            return null;
        }
        if ($module === 'notifications' && $parts === []) {
            return ['module' => $module];
        }
        if (in_array($module, ['discussions', 'agents', 'scheduling', 'calendar', 'proposals'], true) && $parts === []) {
            return ['module' => $module];
        }
        if ($module === 'notes' && count($parts) === 1 && ctype_digit($parts[0])) {
            return ['module' => $module, 'note_space_id' => (int) $parts[0]];
        }
        if ($module === 'notes' && count($parts) === 3 && ctype_digit($parts[0]) && $parts[1] === 'page' && ctype_digit($parts[2])) {
            return ['module' => $module, 'note_space_id' => (int) $parts[0], 'note_page_id' => (int) $parts[2]];
        }
        if ($module === 'tasks' && count($parts) === 1 && ctype_digit($parts[0])) {
            return ['module' => $module, 'task_project_id' => (int) $parts[0]];
        }
        if (in_array($module, ['crm', 'finance', 'documents', 'inventory'], true) && count($parts) === 1 && $parts[0] !== '') {
            return ['module' => $module, 'project_code' => $parts[0]];
        }
        // MCP uses the project-scoped registry form airbase:{project}:{base}.
        // The API still accepts canonical base_public_id requests, but the MCP
        // resource must expose the project before the provider is reached.
        if ($module === 'airbase' && count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
            return ['module' => $module, 'project_code' => $parts[0], 'base_code' => $parts[1]];
        }
        if ($module === 'airbase' && count($parts) === 4 && $parts[0] !== '' && $parts[1] !== '' && in_array($parts[2], ['table', 'view'], true) && $parts[3] !== '') {
            return ['module' => $module, 'project_code' => $parts[0], 'base_code' => $parts[1], $parts[2].'_id' => $parts[3]];
        }
        if ($module === 'pdf-scheme-editor' && count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
            return ['module' => $module, 'project_code' => $parts[0], 'document_id' => $parts[1]];
        }

        return null;
    }

    private function extractToken(Request $request): string
    {
        $authorization = trim((string) $request->header('Authorization', ''));
        if (preg_match('~^Bearer\s+(.+)$~i', $authorization, $matches)) {
            return trim((string) ($matches[1] ?? ''));
        }

        return '';
    }

    /** Reserved preview catalog tokens never enter the generic auth chain. */
    private function previewCatalogRequestAllowed(Request $request, string $given, string $module, bool $identityOnly): bool
    {
        $generation = (string) getenv('SHD_PREVIEW_HEADLESS_GENERATION');
        $url = (string) config('app.url');
        $isInternal = $request->attributes->get('mcp_internal_service_authenticated') === true;
        $externalSchemeAndHost = $isInternal
            ? ($this->resolveExternalRootUrl($request, '') ?? $request->getSchemeAndHttpHost())
            : $request->getSchemeAndHttpHost();
        $externalPath = $isInternal
            ? trim((string) $request->attributes->get('mcp_internal_external_path', ''))
            : $request->getPathInfo();
        $routeOk = $isInternal
            ? ($externalPath === '/mcp' && trim((string) $request->attributes->get('mcp_internal_external_prefix', '')) === '')
            : ($request->routeIs('mcp.endpoint') && $externalPath === '/mcp');

        if ($identityOnly || $module !== '' || config('app.env') !== 'preview'
            || getenv('SHD_PREVIEW_ISOLATED') !== '1'
            || ! preg_match('/\A[a-f0-9]{32}\z/D', $generation)
            || ! preg_match('/\Amcppv_[A-Za-z0-9_-]{43}\z/D', $given)
            || ! preg_match('~\Ahttps://[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.preview\.shd\.guru\z~D', $url)
            || $externalSchemeAndHost !== $url
            || ! $routeOk || ! $request->isMethod('POST')
            || ! $request->isJson() || (string) $request->getQueryString() !== '') {
            return false;
        }
        if ($isInternal) {
            $rpcMethod = trim((string) $request->attributes->get('mcp_internal_rpc_method', ''));

            return in_array($rpcMethod, ['initialize', 'notifications/initialized', 'tools/list'], true);
        }
        $payload = json_decode((string) $request->getContent(), false);
        return $payload instanceof \stdClass && ($payload->jsonrpc ?? null) === '2.0'
            && is_string($payload->method ?? null)
            && in_array($payload->method, ['initialize', 'notifications/initialized', 'tools/list'], true);
    }

    /**
     * The preview UID may write this ingress directory to manage its sockets.
     * Sticky ownership is therefore required before trusting a root-owned name.
     *
     * @param array<string|int, int>|false $run
     * @param array<string|int, int>|false $ingress
     * @param array<string|int, int>|false $socket
     */
    private function previewCatalogStatePathTrusted(array|false $run, array|false $ingress, array|false $socket): bool
    {
        return $run !== false && $run['uid'] === 0 && ($run['mode'] & 0170022) === 0040000
            && $ingress !== false && $ingress['uid'] === 0 && ($ingress['mode'] & 0170002) === 0040000
            && ($ingress['mode'] & 01000) !== 0
            && $socket !== false && $socket['uid'] === 0 && ($socket['mode'] & 0170002) === 0140000;
    }

    private function previewCatalogStateReplyActive(string $reply): bool
    {
        return $reply === "{\"active\":true}\n";
    }

    private function previewCatalogStateActive(string $generation): bool
    {
        return $this->previewLeaseStateActive($generation, false);
    }

    private function previewLeaseStateActive(string $generation, bool $fixtureSmoke): bool
    {
        // Both choices are static and come from dedicated transport code; never an HTTP argument.
        $socket = $fixtureSmoke ? '/run/preview-ingress/mcp-fixture-smoke-state.sock' : '/run/preview-ingress/mcp-catalog-state.sock';
        clearstatcache(true);
        if (! $this->previewCatalogStatePathTrusted(@lstat('/run'), @lstat(dirname($socket)), @lstat($socket))) {
            return false;
        }
        $deadline = hrtime(true) + 800_000_000;
        $stream = @stream_socket_client('unix://'.$socket, $errno, $error, 0.8, STREAM_CLIENT_CONNECT);
        if (! is_resource($stream)) {
            return false;
        }

        try {
            if (! stream_set_blocking($stream, false)) {
                return false;
            }
            $frame = json_encode(['generation' => $generation], JSON_THROW_ON_ERROR)."\n";
            $sent = 0;
            $reply = '';
            while (true) {
                $remaining = $deadline - hrtime(true);
                if ($remaining < 1_000) {
                    return false;
                }
                $read = $sent === strlen($frame) ? [$stream] : [];
                $write = $sent < strlen($frame) ? [$stream] : [];
                $except = null;
                $ready = @stream_select($read, $write, $except, intdiv($remaining, 1_000_000_000), intdiv($remaining % 1_000_000_000, 1000));
                if ($ready === false || $ready === 0) {
                    return false;
                }
                if ($write !== []) {
                    $n = @fwrite($stream, substr($frame, $sent));
                    if ($n === false || $n === 0) {
                        return false;
                    }
                    $sent += $n;
                }
                if ($read !== []) {
                    $chunk = @fread($stream, 32);
                    if ($chunk === false || $chunk === '') {
                        return false;
                    }
                    $reply .= $chunk;
                    if (str_contains($reply, "\n")) {
                        return $this->previewCatalogStateReplyActive($reply);
                    }
                    if (strlen($reply) >= 32) {
                        return false;
                    }
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function isValidPreviewFixtureSmokeToken(string $given, string $module, bool $identityOnly): bool
    {
        if ($identityOnly || $module !== '' || preg_match('/\Amcpps_[A-Za-z0-9_-]{43}\z/D', $given) !== 1) {
            return false;
        }
        try {
            $entry = PreviewFixtureSmokeRuntime::load();
            $request = request();
            if ($entry === null || ! $request->isJson()) {
                return false;
            }
            [$policy, $fixture] = $entry;
            $isInternal = $request->attributes->get('mcp_internal_service_authenticated') === true;
            $effectiveContent = $isInternal
                ? (string) $request->attributes->get('mcp_internal_preview_rpc_json', '')
                : (string) $request->getContent();
            $effectiveHost = $isInternal
                ? ($this->resolveExternalRootUrl($request, '') ?? $request->getSchemeAndHttpHost())
                : $request->getSchemeAndHttpHost();
            $effectivePath = $isInternal
                ? trim((string) $request->attributes->get('mcp_internal_external_path', ''))
                : $request->getPathInfo();
            $effectiveRouteName = $isInternal
                ? ($effectivePath === '/mcp' ? 'mcp.endpoint' : '')
                : (string) $request->route()?->getName();
            if (! $policy->permits(
                $effectiveContent, $effectiveHost, $effectivePath,
                $request->getMethod(), $effectiveRouteName, (string) $request->getQueryString(),
                $request->header('X-Organization-Id'), (string) config('app.env'), $fixture['generation'],
                getenv('SHD_PREVIEW_ISOLATED') === '1',
            ) || ! $this->previewLeaseStateActive($fixture['generation'], true)) {
                return false;
            }
            $token = PreviewFixtureSmokeRuntime::lease($given, $policy, $fixture);
            if (! $token || ! $token->user
                || ! $this->previewLeaseStateActive($fixture['generation'], true)
                || ! $this->bindTokenOrganization($request, $token->user, (int) $token->organization_id)) {
                return false;
            }
            $this->validatedOauthScope = ' '.PreviewFixtureSmokePolicy::SCOPE.' ';
            if (! $this->userCanReadMcp($token->user)) {
                $this->mcpTokenAccessDenied = true;
                return false;
            }
            $this->validatedMcpUser = $token->user;
            return true;
        } catch (\Throwable) {
            // No raw error, credentials or private rows may be logged here.
            return false;
        }
    }

    private function isValidMcpToken(
        string $given,
        string $module = '',
        bool $touchLastUsed = true,
        bool $identityOnly = false,
    ): bool {
        if (str_starts_with($given, PreviewFixtureSmokePolicy::PREFIX)) {
            return $this->isValidPreviewFixtureSmokeToken($given, $module, $identityOnly);
        }
        if (str_starts_with($given, 'mcppv_')) {
            if (! $this->previewCatalogRequestAllowed(request(), $given, $module, $identityOnly)) {
                return false;
            }
            return $this->isValidOauthAccessToken($given, $module, false, false, true);
        }

        $staticToken = trim((string) config('shd.mcp_access_token', ''));
        if ($staticToken !== '' && hash_equals($staticToken, $given)) {
            $username = trim((string) config('shd.mcp_access_user', 'codex'));
            $user = $username !== ''
                ? ShdUser::query()->where('username', $username)->first()
                : null;

            $organizationId = (int) request()->query('organization_id', request()->input('organization_id', 0));
            $organizations = app(\App\Services\Organizations\CurrentOrganizationResolver::class);
            if ($user instanceof ShdUser && $organizations->hasTaskOrganizationScope(request())) {
                $taskOrganizationId = (int) $organizations->currentOrganizationId($user, request());
                if ($organizationId > 0 && $organizationId !== $taskOrganizationId) {
                    return false;
                }
                $organizationId = $taskOrganizationId;
            }
            if (! $user instanceof ShdUser || ! $this->bindTokenOrganization(request(), $user, $organizationId)) {
                return false;
            }

            $allowed = $identityOnly
                ? $this->userCanAuthenticateMcpIdentity($user)
                : $this->userCanReadMcp($user, $module, 'read', null, $module !== '');
            if (! $allowed) {
                Log::warning('MCP static token rejected.', [
                    'reason' => 'mcp_access_denied',
                    'username' => $username,
                ]);
                $this->mcpTokenAccessDenied = $user instanceof ShdUser;

                return false;
            }

            $this->validatedMcpUser = $user;
            $this->validatedTokenModel = null;
            $this->validatedTokenKind = 'static';

            return true;
        }

        if (! McpAccessToken::tableAvailable()) {
            return $this->isValidOauthAccessToken($given, $module, $touchLastUsed, $identityOnly);
        }

        $token = McpAccessToken::query()
            ->with('user')
            ->mcp()
            ->where('token_hash', hash('sha256', $given))
            ->whereNull('revoked_at')
            ->first();

        if (! $token || ! $token->user) {
            return $this->isValidOauthAccessToken($given, $module, $touchLastUsed, $identityOnly);
        }
        if (! $this->bindTokenOrganization(request(), $token->user, (int) $token->organization_id)) {
            return false;
        }
        $allowed = $identityOnly
            ? $this->userCanAuthenticateMcpIdentity($token->user)
            : $this->userCanReadMcp($token->user, $module, 'read', null, $module !== '');
        if (! $allowed) {
            Log::warning('MCP access token rejected.', [
                'reason' => 'mcp_access_denied',
                'user_id' => $token->user->id,
            ]);
            $this->mcpTokenAccessDenied = true;

            return false;
        }

        $this->validatedMcpUser = $token->user;
        $this->validatedTokenModel = $token;
        $this->validatedTokenKind = 'access';

        if ($touchLastUsed) {
            $token->last_used_at = now();
            $token->save();
        }

        return true;
    }

    private function isValidOauthAccessToken(
        string $given,
        string $module = '',
        bool $touchLastUsed = true,
        bool $identityOnly = false,
        bool $previewCatalog = false,
    ): bool {
        if (! McpOauthToken::tableAvailable()) {
            Log::warning('MCP OAuth token rejected.', ['reason' => 'tokens_table_unavailable']);

            return false;
        }

        $token = McpOauthToken::query()
            ->with('user')
            ->where('access_token_hash', hash('sha256', $given))
            ->whereIn('resource', $this->resourceUrls($module))
            ->whereNull('revoked_at')
            ->where('access_token_expires_at', '>', now())
            ->first();
        if ($previewCatalog && (! $token
            || (string) $token->client_id !== 'shd-dev-preview-catalog:'.getenv('SHD_PREVIEW_HEADLESS_GENERATION')
            || (string) $token->scope !== 'mcp shd_mcp_read'
            || (string) $token->resource !== (string) config('app.url').'/mcp')) {
            return false;
        }
        if (! $token || ! $token->user || (! $identityOnly && ! str_contains(' '.(string) $token->scope.' ', ' mcp '))) {
            Log::warning('MCP OAuth token rejected.', [
                'reason' => ! $token ? 'token_not_found' : (! $token->user ? 'user_not_found' : 'scope_missing'),
            ]);

            return false;
        }
        // Consult the root authority only for a matching row, before attaching an
        // organization, OAuth scope, or authenticated identity to this request.
        if ($previewCatalog && ! $this->previewCatalogStateActive((string) getenv('SHD_PREVIEW_HEADLESS_GENERATION'))) {
            return false;
        }
        if (! $this->bindTokenOrganization(request(), $token->user, (int) $token->organization_id)) {
            return false;
        }
        $this->validatedOauthScope = ' '.trim((string) $token->scope).' ';
        $allowed = $identityOnly
            ? $this->userCanAuthenticateMcpIdentity($token->user)
            : $this->userCanReadMcp($token->user, $module, 'read', null, $module !== '');
        if (! $allowed) {
            Log::warning('MCP OAuth token rejected.', ['reason' => 'mcp_access_denied', 'user_id' => $token->user->id]);
            $this->mcpTokenAccessDenied = true;

            return false;
        }

        $this->validatedMcpUser = $token->user;
        $this->validatedTokenModel = $token;
        $this->validatedTokenKind = 'oauth';

        if ($touchLastUsed) {
            $token->last_used_at = now();
            $token->save();
        }

        return true;
    }

    private function userCanAuthenticateMcpIdentity(?ShdUser $user): bool
    {
        return $user instanceof ShdUser && $user->accountAccessAllowed();
    }

    public function bindTokenOrganization(Request $request, ShdUser $user, int $organizationId): bool
    {
        if ($organizationId < 1 || $user->organizationMembership($organizationId) === null) {
            return false;
        }

        $organization = app(CurrentOrganizationResolver::class)->organizationById($organizationId);
        if (! $organization || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'mcp')) {
            return false;
        }

        foreach ([$request->query('organization_id'), $request->input('organization_id'), $request->header('X-Organization-Id')] as $reqOrg) {
            if (is_numeric($reqOrg) && (int) $reqOrg > 0 && (int) $reqOrg !== $organizationId) {
                return false;
            }
        }
        $request->query->set('organization_id', $organizationId);
        $policy = app(TwoFactorService::class)->policyForUser($user, $request, $organizationId);
        if ($policy === TwoFactorService::POLICY_REQUIRED && ! app(TwoFactorService::class)->hasFactors($user)) {
            return false;
        }

        $request->attributes->set('mcp_token_organization_id', $organizationId);

        return true;
    }
}
