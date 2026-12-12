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

    /** Resolve the bearer identity for maintenance checks without module authorization or last-used updates. */
    public function authenticatedMaintenanceUser(Request $request): ?ShdUser
    {
        $route = $request->route();
        if ($route === null || ! in_array(LaravelMcpHttp::class, $route->gatherMiddleware(), true)) {
            return null;
        }
        $this->validatedMcpUser = null;
        $this->mcpTokenAccessDenied = false;
        $this->validatedOauthScope = null;
        $token = $this->extractToken($request);
        $module = trim((string) $request->route('module'));
        if ($token === '' || ! $this->isValidMcpToken($token, $module, touchLastUsed: false, identityOnly: true)) {
            return null;
        }

        return $this->validatedMcpUser;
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
        $request->attributes->set('mcp_oauth_scope', $this->validatedOauthScope);
        $request->attributes->set('mcp_module', $module);
        $request->attributes->set(
            'mcp_allowed_modules',
            $user instanceof ShdUser ? $this->allowedModulesForUser($user) : [],
        );

        if (! $request->isJson()) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32600, 'message' => 'Content-Type must be application/json.'],
            ], 415));
        }

        if (! str_contains(strtolower((string) $request->header('Accept', '')), 'application/json')) {
            return $this->decorateLaravelMcpResponse($request, response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32600, 'message' => 'Accept must include application/json.'],
            ], 406));
        }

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
            $response = $isLegacyProtocolRequest
                ? $next($request)
                : app(ValidateMcpHeaders::class)->handle($request, $next);
        } finally {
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
        $protocolVersion = trim((string) $request->header('MCP-Protocol-Version', ''));
        if ($protocolVersion !== '' && ! $response->headers->has('MCP-Protocol-Version')) {
            $response->headers->set('MCP-Protocol-Version', $protocolVersion);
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
        $grafanaOperationError = $this->mcpGrafanaOperationError($payload, $module);
        if ($grafanaOperationError !== null) {
            return $grafanaOperationError;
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
        $module = trim((string) $request->attributes->get('mcp_module', ''));
        $error = $this->mcpNativeOperationError($payload, $module);
        if ($error === null) {
            return null;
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
                return app(\App\Mcp\Catalog\NativeToolErrorMapper::class)
                    ->fromFailurePayload(['error' => $contract], $tool, 403)
                    ->responses()
                    ->first()
                    ?? \Laravel\Mcp\Response::error('[mcp_access_disabled] MCP access is disabled for this controller.');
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
        if (! in_array($module, ['airbase', 'discussions', 'knowledge', 'notes', 'pdf-scheme-editor', 'scheme-editor-v2', 'logical-schemes', 'proposal', 'agents', 'backups'], true)) {
            return false;
        }
        $request->setUserResolver(static fn (): ShdUser => $user);
        $request->attributes->set('mcp_module', $module);
        $request->attributes->set('mcp_allowed_modules', [$module]);
        $request->attributes->set('ai_panel_mcp_module', $module);

        return $this->userCanReadMcp($user, $module);
    }

    public function prepareAiPanelRootToolContext(Request $request, ShdUser $user): bool
    {
        $request->setUserResolver(static fn (): ShdUser => $user);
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
        $request->attributes->set('mcp_module', '');
        $request->attributes->remove('ai_panel_mcp_module');
        $request->attributes->set('mcp_allowed_modules', $this->allowedModulesForUser($user));

        return $this->userCanReadMcp($user, '', 'edit');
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

        return \Laravel\Mcp\Response::error($message !== '' ? $message : 'MCP resource access denied.');
    }

    public function auditNativeToolCall(
        Request $request,
        string $tool,
        array $arguments,
        int $durationMs,
        \Laravel\Mcp\Response|\Laravel\Mcp\ResponseFactory|string $response,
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

        Log::info('mcp_tool_call', [
            'tool' => $tool,
            'module' => $module !== '' ? $module : 'all',
            'duration_ms' => $durationMs,
            'response_status' => 200,
        ]);
        $this->auditToolCall(
            trim((string) $request->attributes->get('mcp_token', '')),
            $payload,
            $module,
            $durationMs,
            ['status' => 200, 'body' => is_string($body) ? $body : ''],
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
        if (! in_array($module, ['notifications', 'tasks', 'crm', 'finance', 'documents', 'inventory', 'airbase', 'discussions', 'notes', 'agents', 'pdf-scheme-editor', 'scheduling', 'proposals'], true)) {
            return null;
        }
        if ($module === 'notifications' && $parts === []) {
            return ['module' => $module];
        }
        if (in_array($module, ['discussions', 'agents', 'scheduling', 'proposals'], true) && $parts === []) {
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

    private function isValidMcpToken(
        string $given,
        string $module = '',
        bool $touchLastUsed = true,
        bool $identityOnly = false,
    ): bool {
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
        if (! $token || ! $token->user || (! $identityOnly && ! str_contains(' '.(string) $token->scope.' ', ' mcp '))) {
            Log::warning('MCP OAuth token rejected.', [
                'reason' => ! $token ? 'token_not_found' : (! $token->user ? 'user_not_found' : 'scope_missing'),
            ]);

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

    private function userCanReadMcp(
        ?ShdUser $user,
        string $module = '',
        string $access = 'read',
        mixed $subject = null,
        bool $scopeProbe = false,
        bool $projectOwnerPolicyBypass = false,
        bool $projectMutationAuthorizationDelegated = false,
    ): bool {
        $access = $access === 'edit' ? 'edit' : 'read';
        $transportOperation = $access === 'edit' ? 'mcp.manage' : 'mcp.read';
        $module = trim($module);
        $panelModule = trim((string) request()->attributes->get('ai_panel_mcp_module', ''));
        $panelModuleRequest = $panelModule !== '' && $panelModule === $module;
        if (! $user instanceof ShdUser || ! $user->accountAccessAllowed()) {
            return false;
        }

        $organizationId = (int) request()->attributes->get('mcp_token_organization_id', 0);
        if ($organizationId > 0) {
            $organizationModule = match ($module) {
                'ai', 'blog' => $module,
                'proposal' => 'proposals',
                'gitea-board' => 'gitea',
                'projects-core' => 'projects',
                'project-edit' => 'repository_code',
                'short-links' => 'short_links',
                default => OrganizationMcpAccess::catalogModule($module),
            };

            if ($organizationModule !== null) {
                $organization = app(CurrentOrganizationResolver::class)->organizationById($organizationId);
                if (! $organization || ! app(OrganizationModuleAccess::class)->isEnabled($organization, $organizationModule)) {
                    return false;
                }
                if ($organizationModule === 'repository_code'
                    && (! $organization->isProtectedSystemOrganization()
                        || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'gitea'))) {
                    return false;
                }
            }
        } elseif (in_array($module, ['gitea', 'gitea-board', 'repository-code', 'project-edit'], true)) {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            if (! $organization || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'gitea')) {
                return false;
            }
            if (in_array($module, ['repository-code', 'project-edit'], true)
                && (! $organization->isProtectedSystemOrganization()
                    || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'repository_code'))) {
                return false;
            }
        }

        $oauthScope = $this->validatedOauthScope ?? request()->attributes->get('mcp_oauth_scope');
        if ($access === 'edit' && is_string($oauthScope) && ! str_contains($oauthScope, ' shd_mcp_write ')) {
            return false;
        }

        if ($module === 'realtime') {
            return true;
        }

        if (! $panelModuleRequest && ! app(AccessDecisionService::class)->allows(
            $user,
            $transportOperation,
            null,
            [
                'transport' => 'mcp',
                'request' => request(),
                'transport_authenticated' => true,
            ],
        )) {
            return false;
        }

        if ($projectOwnerPolicyBypass) {
            return true;
        }

        if ($projectMutationAuthorizationDelegated) {
            // shd_update_project delegates project-role authorization to the
            // canonical endpoint, whose ProjectManagementService owns the
            // organization-manager/project-editor contract.
            return true;
        }

        if ($module === '') {
            return true;
        }
        if ($module === 'blog') {
            $operation = $access === 'edit' ? 'admin-settings.landings.blog' : 'admin-settings.landings.read';

            return $this->mcpCanonicalOperationAllowed($user, $operation, $subject, $scopeProbe);
        }
        if ($module === 'zulip') {
            if (! app(\App\Services\Mcp\ZulipMcpService::class)->isConnected($user)) {
                return false;
            }

            return $this->mcpCanonicalOperationAllowed(
                $user,
                $access === 'edit' ? 'mcp.manage' : 'mcp.read',
                $subject,
                $scopeProbe,
            );
        }
        if (in_array($module, ['gitea', 'gitea-board'], true)) {
            if (! request()->headers->has('X-Gitea-Token')
                && ! app(\App\Services\Mcp\GiteaMcpUserConnectionService::class)->isConnected($user)) {
                return false;
            }
        }
        if ($module === 'project-edit') {
            return app(ProjectEditMcpAccessService::class)->allows($user, request());
        }
        if ($module === 'finance') {
            return app(FinanceAccessService::class)->canAccessFinanceTransportForUser($user, $access, request());
        }
        if ($module === 'crm') {
            return app(CrmAccessService::class)->canAccessCrmTransportForUser($user, $access);
        }
        if ($module === 'services') {
            return app(ServicesAccessService::class)->canAccessServicesTransportForUser($user, $access);
        }
        if ($module === 'inventory') {
            return app(InventoryAccessService::class)->canAccessInventoryTransportForUser($user, $access);
        }
        if ($module === 'scheduling') {
            return app(SchedulingAccessService::class)->canAccessSchedulingTransportForUser($user, $access);
        }
        if (in_array($module, ['proposal', 'proposals'], true)) {
            return app(ProposalAccessService::class)->canAccessProposalTransportForUser($user, $access);
        }
        if ($module === 'notes') {
            return app(NoteAccessService::class)->canAccessNotesTransportForUser($user, $access, $subject);
        }
        if ($module === 'knowledge') {
            return app(\App\Services\Knowledge\KnowledgeAccessService::class)
                ->allowsTransportModule($user, $access, request());
        }
        if ($module === 'discussions') {
            return app(DiscussionAccessService::class)->canAccessDiscussionTransportForUser($user, $access, $subject);
        }
        if ($module === 'files') {
            if ($scopeProbe && $access === 'read') {
                $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
                return $this->mcpCanonicalOperationAllowed($user, 'files.read', null, true)
                    || ($organization instanceof Organization && $user->hasOrganizationCapability('files.media.root.read', $organization, null, [
                        'request' => request(), 'transport' => 'mcp', 'transport_authenticated' => true, 'scope_probe' => false,
                    ]));
            }

            return app(FilesAccessService::class)->canAccessFilesTransportForUser($user, $access, $subject);
        }
        if ($module === 'airbase') {
            return app(AirBaseAccessService::class)->canAccessTransportForUser($user, $access, $subject);
        }
        if (in_array($module, ['tasks', 'documents', 'hr', 'estimates', 'automation', 'time-tracking'], true)) {
            return $this->canAccessCanonicalMcpModule($user, $module, $access, $subject);
        }
        if ($module === 'ai') {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            $operations = ['ai.use', 'ai.limits.edit', 'ai.prices.manage'];
            $organizations = collect([$organization])
                ->merge($user->organizationMemberships()->with('organization')->get()->pluck('organization'))
                ->filter(static fn (mixed $candidate): bool => $candidate instanceof Organization)
                ->unique(static fn (Organization $candidate): int => (int) $candidate->getKey());
            foreach ($operations as $operation) {
                $platformPriceOperation = $operation === 'ai.prices.manage';
                if ($platformPriceOperation && app(AccessDecisionService::class)->allows(
                    $user,
                    $operation,
                    null,
                    [
                        'organization' => $organization,
                        'transport' => 'mcp',
                        'request' => request(),
                        'transport_authenticated' => true,
                        'scope_probe' => $scopeProbe,
                    ],
                )) {
                    return true;
                }
                if ($platformPriceOperation) continue;
                foreach ($organizations as $candidate) {
                    if (app(AccessDecisionService::class)->allows(
                        $user,
                        $operation,
                        $candidate,
                        [
                            'organization' => $candidate,
                            'transport' => 'mcp',
                            'request' => request(),
                            'transport_authenticated' => true,
                            'scope_probe' => $scopeProbe,
                        ],
                    )) {
                        return true;
                    }
                }
            }

            return false;
        }
        $canonicalModule = match ($module) {
            'auth-profile', 'organizations', 'notifications', 'short-links', 'machine-protocols', 'agents', 'analytics-hub' => $module === 'agents' ? 'machine-protocols' : $module,
            default => null,
        };
        if ($canonicalModule !== null) {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            $operation = match ($canonicalModule) {
                'auth-profile' => $access === 'edit' ? 'auth-profile.me.edit' : 'auth-profile.me.read',
                'organizations' => $access === 'edit' ? 'organizations.manage' : 'organizations.read',
                'notifications' => $access === 'edit' ? 'notifications.mark_all_read' : 'notifications.read',
                'short-links' => $access === 'edit' ? 'short-links.manage' : 'short-links.read',
                'machine-protocols' => $access === 'edit' ? 'machine-protocols.manage' : 'machine-protocols.read',
                'analytics-hub' => $access === 'edit' ? null : 'organization-analytics.read',
                default => null,
            };
            if ($operation === null) {
                return false;
            }

            return app(AccessDecisionService::class)->allows(
                $user,
                $operation,
                $subject ?? $organization,
                [
                    'organization' => $organization,
                    'transport' => 'mcp',
                    'request' => request(),
                    'transport_authenticated' => true,
                ],
            );
        }

        $operation = $this->mcpGenericCanonicalOperation($module, $access);
        if ($operation === null) {
            return false;
        }

        return $this->mcpCanonicalOperationAllowed($user, $operation, $subject, $scopeProbe);
    }

    private function mcpGenericCanonicalOperation(string $module, string $access): ?string
    {
        $registry = app(CapabilityRegistry::class);
        try {
            $canonicalModule = $registry->canonicalModule($module);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $operation = match ([$canonicalModule, $access]) {
            ['controller-integrations', 'read'] => 'controller-integrations.read',
            ['controller-integrations', 'edit'] => 'controller-integrations.manage',
            ['alice', 'read'] => 'alice.read',
            ['alice', 'edit'] => 'alice.manage',
            ['stations', 'read'] => 'stations.read',
            ['stations', 'edit'] => 'stations.manage',
            ['homekit', 'read'] => 'homekit.read',
            ['homekit', 'edit'] => 'homekit.manage',
            ['home-app', 'read'] => 'home-app.read',
            ['home-app', 'edit'] => 'home-app.manage',
            ['grafana', 'read'] => 'grafana.read',
            ['grafana', 'edit'] => 'grafana.manage',
            ['voice-agent', 'read'] => 'voice-agent.read',
            ['voice-agent', 'edit'] => 'voice-agent.manage',
            ['gitea', 'read'] => 'gitea.read',
            ['gitea', 'edit'] => 'gitea.manage',
            ['calls', 'read'], ['calls', 'edit'] => 'calls.join',
            ['repository-code', 'read'] => 'repository-code.read',
            ['repository-code', 'edit'] => 'repository-code.edit',
            ['projects-core', 'read'] => 'projects-core.read',
            ['projects-core', 'edit'] => 'projects-core.edit',
            ['system-base', 'read'] => 'system-base.read',
            ['system-base', 'edit'] => 'system-base.manage',
            ['backups', 'read'] => 'machine-protocols.read',
            ['backups', 'edit'] => 'agent-backups.manage',
            ['status-page', 'read'] => 'status-page.manage',
            ['status-page', 'edit'] => 'status-page.manage',
            ['transport-and-admin', 'read'] => 'organizations.member.list',
            ['transport-and-admin', 'edit'] => 'transport-and-admin.manage',
            ['pdf-scheme-editor', 'read'] => 'pdf-scheme-editor.read',
            ['pdf-scheme-editor', 'edit'] => 'pdf-scheme-editor.edit',
            ['scheme-editor-v2', 'read'] => 'scheme-editor-v2.view',
            ['scheme-editor-v2', 'edit'] => 'scheme-editor-v2.edit',
            ['schemes', 'read'], ['logical-schemes', 'read'] => 'schemes.read',
            ['schemes', 'edit'], ['logical-schemes', 'edit'] => 'schemes.edit',
            default => null,
        };

        return $operation !== null && $registry->isKnownOperation($operation)
            ? $operation
            : null;
    }

    private function mcpGenericProjectSubject(string $module, array $scope): mixed
    {
        if (! in_array($module, ['agents', 'controller-integrations', 'alice', 'stations', 'homekit', 'home-app', 'grafana', 'voice-agent', 'pdf-scheme-editor', 'scheme-editor-v2', 'logical-schemes', 'projects-core'], true)) {
            return null;
        }

        $referenceModule = trim((string) ($scope['project_reference_module'] ?? $module));
        $projectCode = trim((string) ($scope['project'] ?? ''));
        if ($projectCode !== '') {
            return $this->mcpProjectReference('code', $projectCode, $referenceModule) ?: false;
        }

        $projectId = trim((string) ($scope['project_id'] ?? ''));
        if ($projectId !== '') {
            return $this->mcpProjectReference('id', $projectId, $referenceModule) ?: false;
        }

        foreach ((array) ($scope['project_ids'] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $this->mcpProjectReference('id', $value, $referenceModule) ?: false;
            }
        }

        return null;
    }

    private function canAccessCanonicalMcpModule(
        ShdUser $user,
        string $module,
        string $access,
        mixed $subject = null,
    ): bool {
        if ($subject === false) {
            return false;
        }

        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
        if ($organization === null) {
            return false;
        }

        $operations = match ([$module, $access]) {
            ['tasks', 'read'] => ['tasks.read'],
            ['tasks', 'edit'] => [
                'tasks.edit',
                'tasks.manage',
                'tasks.delete',
                'tasks.execute',
            ],
            ['documents', 'read'] => ['documents.read'],
            ['documents', 'edit'] => [
                'documents.edit',
                'documents.manage',
            ],
            ['hr', 'read'] => [
                'hr.self',
                'hr.team.read',
                'hr.manage',
                'hr.payroll.read',
                'hr.audit',
            ],
            ['hr', 'edit'] => [
                'hr.self',
                'hr.team.approve',
                'hr.manage',
                'hr.payroll.manage',
                'hr.payroll.approve',
            ],
            ['estimates', 'read'] => ['estimates.read'],
            ['estimates', 'edit'] => [
                'estimates.edit',
                'estimates.approve',
                'estimates.publish',
                'estimates.manage_catalog',
                'estimates.import',
            ],
            ['automation', 'read'] => ['automation.rules.view', 'automation.runs.view'],
            ['automation', 'edit'] => [
                'automation.rules.manage',
                'automation.rules.publish',
                'automation.rules.approve',
                'automation.runs.retry',
            ],
            ['time-tracking', 'read'] => [
                'time-tracking.read',
                'time-tracking.edit',
                'time-tracking.approve',
                'time-tracking.rates',
                'time-tracking.billing',
                'time-tracking.reports',
                'hr.self',
                'tasks.read',
            ],
            ['time-tracking', 'edit'] => [
                'time-tracking.edit',
                'time-tracking.approve',
                'time-tracking.rates',
                'time-tracking.billing',
                'hr.self',
                'tasks.edit',
            ],
            default => [],
        };
        if ($operations === []) {
            return false;
        }
        $subject ??= $organization;

        foreach ($operations as $operation) {
            if (app(AccessDecisionService::class)->allows(
                $user,
                $operation,
                $subject,
                [
                    'organization' => $organization,
                    'transport' => 'mcp',
                    'request' => request(),
                    'transport_authenticated' => true,
                ],
            )) {
                return true;
            }
        }

        return false;
    }

    /** Resolve facade calls to their actual target for edge authorization. */
    private function mcpAuthorizationPayload(array $payload): array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return $payload;
        }

        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        if (! in_array(trim((string) ($params['name'] ?? '')), ['shd_mcp_read', 'shd_mcp_write'], true)) {
            return $payload;
        }

        $facadeArguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $tool = trim((string) ($facadeArguments['tool_name'] ?? ''));
        $arguments = $facadeArguments['arguments'] ?? null;
        if ($tool === '' || ! is_array($arguments)) {
            return $payload;
        }

        $payload['params']['name'] = $tool;
        $payload['params']['arguments'] = $arguments;

        return $payload;
    }

    /**
     * Task project id references that are not site projects belong to the
     * organization. Returns true when such a project is visible to the user,
     * false when it is hidden or foreign, and null for site projects and
     * non-id references (they keep the SHD project checks).
     *
     * @param array{kind?:string,value?:string} $reference
     */
    private function mcpOrganizationTaskProjectReference(
        ShdUser $user,
        array $reference,
        bool $allowTimeTrackingManager = false,
    ): ?bool {
        $value = trim((string) ($reference['value'] ?? ''));
        if ((string) ($reference['kind'] ?? '') !== 'id' || ! ctype_digit($value) || (int) $value < 1) {
            return null;
        }
        $taskProject = \App\Models\Tasks\TaskProject::query()->find((int) $value);
        if (! $taskProject instanceof \App\Models\Tasks\TaskProject || $taskProject->isSiteProject()) {
            return null;
        }
        $organizationId = (int) (app(CurrentOrganizationResolver::class)->currentOrganizationId($user, request()) ?? 0);
        if ($organizationId < 1 || (int) ($taskProject->organization_id ?? 0) !== $organizationId) {
            return false;
        }
        if (app(\App\Services\Tasks\TasksAccessService::class)->canViewProjectForUser($taskProject, $user)) {
            return true;
        }
        if ($allowTimeTrackingManager) {
            foreach (['time-tracking.approve', 'time-tracking.reports', 'time-tracking.rates', 'time-tracking.billing'] as $operation) {
                if ($this->mcpCanonicalOperationAllowed($user, $operation)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function authorizePersonalSshCredentialTarget(ShdUser $user, string $projectCode, string $tool, array $arguments): bool
    {
        if (! in_array($tool, [
            'shd_agents_list_ssh_credentials',
            'shd_agents_create_ssh_credential',
            'shd_agents_bind_controller_ssh_credential',
        ], true)
            || ! \App\Services\Agent\AgentAclService::isPersonalProjectCode($projectCode)
            || ! hash_equals($projectCode, (string) ($arguments['project'] ?? ''))) {
            return false;
        }

        $controllerId = (string) ($arguments['controller'] ?? '');
        if (trim($controllerId) === '') {
            return false;
        }
        $controller = app(\App\Services\Agent\AgentPersonalControllerResolver::class)
            ->resolve($projectCode, $controllerId);

        return $controller instanceof ProjectControllerModel
            && app(\App\Services\Agent\AgentAclService::class)->allows($user, $controller, 'terminal');
    }

    /** @return array{function_id:string,operation_class:string,context?:array<string,mixed>}|null */
    private function mcpProjectOwnerOperation(string $tool, string $module, string $access): ?array
    {
        $tool = strtolower(trim($tool));
        $module = strtolower(trim($module));
        $context = [];
        if (str_starts_with($tool, 'shd_agents_network_')) {
            return [
                'function_id' => 'agents.diagnostics',
                'operation_class' => in_array($tool, [
                    'shd_agents_network_interfaces', 'shd_agents_network_routes',
                    'shd_agents_network_dns', 'shd_agents_network_connections',
                ], true) ? 'read' : 'manage',
            ];
        }
        if (str_starts_with($tool, 'shd_agents_controller_config_')) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => in_array($tool, ['shd_agents_controller_config_read', 'shd_agents_controller_config_history'], true) ? 'read' : 'manage',
            ];
        }
        if ($tool === 'shd_agents_mcp_terminal_connect') {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'tunnel.open_existing_target',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }
        if (in_array($tool, [
            'shd_agents_create_tunnel',
            'shd_agents_create_controller_tcp_tunnel',
            'shd_agents_create_controller_ssh_tunnel',
            'shd_agents_create_user_agent_tcp_tunnel',
        ], true)) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'tunnel.open_existing_target',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }
        if ($tool === 'shd_agents_close_tunnel') {
            return [
                'function_id' => 'agents.realtime_sessions',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'session.close_existing_stream',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }
        if ($tool === 'shd_test_voice_agent_rule') {
            return [
                'function_id' => 'integrations.voice_agent',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'voice_agent.test_existing_rule',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }

        if (in_array($tool, [
            'shd_agents_list_ssh_credentials',
            'shd_agents_create_ssh_credential',
            'shd_agents_bind_controller_ssh_credential',
        ], true)) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => $tool === 'shd_agents_list_ssh_credentials' ? 'read' : 'manage',
            ];
        }

        if ($tool === 'shd_agents_systemd_status') {
            return ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_systemd_action') {
            return ['function_id' => 'integrations.controller_commands', 'operation_class' => 'manage'];
        }
        if ($tool === 'shd_agents_systemd_logs') {
            return ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_systemd_job_status') {
            return ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_systemd_unit_action') {
            return ['function_id' => 'integrations.controller_commands', 'operation_class' => 'manage'];
        }
        if ($tool === 'shd_agents_controller_network_diagnostics_snapshot') {
            return ['function_id' => 'agents.diagnostics', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_controller_network_diagnostics_probe') {
            return ['function_id' => 'agents.diagnostics', 'operation_class' => 'manage'];
        }
        if (in_array($tool, ['shd_agents_docker_container_list', 'shd_agents_docker_container_logs', 'shd_agents_docker_container_job_status'], true)) {
            return ['function_id' => 'agents.remote_access', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_docker_container_action') {
            return ['function_id' => 'agents.remote_access', 'operation_class' => 'manage'];
        }
        if (in_array($tool, ['shd_agents_docker_compose_list', 'shd_agents_docker_compose_status', 'shd_agents_docker_compose_job_status'], true)) {
            return ['function_id' => 'agents.remote_access', 'operation_class' => 'read'];
        }
        if ($tool === 'shd_agents_docker_compose_action') {
            return ['function_id' => 'agents.remote_access', 'operation_class' => 'manage'];
        }
        if (in_array($tool, ['shd_agents_controller_network_tcp_probe', 'shd_agents_controller_network_http_probe'], true)) {
            return ['function_id' => 'agents.diagnostics', 'operation_class' => 'manage'];
        }
        if ($tool === 'shd_agents_controller_job_status') {
            return ['function_id' => 'agents.diagnostics', 'operation_class' => 'read'];
        }

        $operationClass = $access === 'read' ? 'read' : 'manage';
        $functionId = match ($module) {
            'agents', 'machine-protocols' => match (true) {
                $tool === 'shd_agents_access_rules' => 'agents.roles_acl',
                $tool === 'shd_agents_save_access_rules' => 'agents.roles_acl',
                str_contains($tool, 'published_endpoint') => 'agents.published_endpoints',
                str_contains($tool, 'exit_network'), str_contains($tool, 'exit_node') => 'agents.network_routing',
                str_contains($tool, 'diagnostic'), str_contains($tool, 'history'), str_contains($tool, 'log_page'), str_contains($tool, 'speed_test_status'), str_contains($tool, 'async_status') => 'agents.diagnostics',
                str_contains($tool, 'lifecycle'), str_contains($tool, 'reboot'), str_contains($tool, 'update_user_agent') => 'agents.lifecycle',
                str_contains($tool, 'access_polic') || str_contains($tool, 'tunnel') || str_contains($tool, 'terminal') || str_contains($tool, 'sftp') => 'agents.remote_access',
                default => 'agents.controller_settings',
            },
            'alice' => 'integrations.alice',
            'stations' => 'integrations.stations',
            'grafana' => 'integrations.grafana',
            'homekit' => 'integrations.homekit',
            'home-app' => 'integrations.home_app',
            'voice-agent' => 'integrations.voice_agent',
            'projects-core' => 'project.settings',
            'controller-integrations' => match (true) {
                str_contains($tool, 'voice_agent'), str_contains($tool, 'voice-agent') => 'integrations.voice_agent',
                str_contains($tool, 'alice') => 'integrations.alice',
                str_contains($tool, 'stations') => 'integrations.stations',
                str_contains($tool, 'grafana') => 'integrations.grafana',
                str_contains($tool, 'homekit') => 'integrations.homekit',
                str_contains($tool, 'home_app'), str_contains($tool, 'home-app') => 'integrations.home_app',
                str_contains($tool, 'wb_rule') => 'integrations.controller_rules',
                str_contains($tool, 'command') => 'integrations.controller_commands',
                str_contains($tool, 'diagnostic'), str_contains($tool, 'health'), str_contains($tool, 'telemetry'), str_contains($tool, 'history') => 'integrations.controller_observability',
                default => 'integrations.controller_configuration',
            },
            default => null,
        };

        return is_string($functionId)
            ? ['function_id' => $functionId, 'operation_class' => $operationClass]
            : null;
    }

    private function userCanAccessProject(ShdUser $user, ProjectRepo $candidate): bool
    {
        $ownerScope = app(AccessDecisionService::class)->projectOwnerDecision(
            $user,
            $candidate,
            ['function_id' => 'agents.controller_settings', 'operation_class' => 'read'],
            [
                'transport' => 'mcp',
                'request' => request(),
                'transport_authenticated' => true,
            ],
        );
        if (is_array($ownerScope) && in_array((string) ($ownerScope['reason_code'] ?? ''), [
            'project_owner',
            'system_admin_project_access',
        ], true)) {
            return true;
        }

        return app(CurrentOrganizationResolver::class)->userCanAccessProject($user, $candidate);
    }

    /** @return array{status:int,body:string}|null */
    private function mcpControllerSourceOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $operation = match ($tool) {
            'shd_get_wb_rules',
            'shd_get_wb_rule',
            'shd_preview_wb_rule',
            'shd_get_wb_rule_versions' => 'controller-integrations.rules.read',
            'shd_create_wb_rule',
            'shd_update_wb_rule',
            'shd_rename_wb_rule',
            'shd_set_wb_rule_state' => 'controller-integrations.rules.write',
            'shd_delete_wb_rule' => 'controller-integrations.rules.delete',
            'shd_restore_wb_rule_version' => 'controller-integrations.restore',
            'shd_get_loxone_scenes',
            'shd_get_loxone_scene',
            'shd_get_loxone_moods',
            'shd_get_loxone_mood',
            'shd_get_loxone_calendar',
            'shd_get_loxone_control_metadata',
            'shd_get_loxone_control_notes' => 'controller-integrations.configuration.read',
            'shd_preview_loxone_scene',
            'shd_preview_loxone_mood',
            'shd_preview_loxone_calendar_entry' => 'controller-integrations.configuration.read',
            'shd_create_loxone_scene',
            'shd_update_loxone_scene',
            'shd_rename_loxone_scene',
            'shd_delete_loxone_scene',
            'shd_create_loxone_mood',
            'shd_update_loxone_mood',
            'shd_activate_loxone_mood',
            'shd_reorder_loxone_mood',
            'shd_set_loxone_mood_favorite',
            'shd_delete_loxone_mood',
            'shd_create_loxone_calendar_entry',
            'shd_update_loxone_calendar_entry',
            'shd_delete_loxone_calendar_entry' => 'controller-integrations.configuration.write',
            'shd_preview_loxone_control_lock' => 'controller-integrations.privileged.read',
            'shd_lock_loxone_control',
            'shd_unlock_loxone_control' => 'controller-integrations.privileged.write',
            'shd_get_loxone_web_services',
            'shd_get_loxone_control_permissions',
            'shd_get_loxone_users',
            'shd_get_loxone_user' => 'controller-integrations.privileged.read',
            'shd_run_loxone_sd_test' => 'controller-integrations.privileged.write',
            'shd_create_loxone_user',
            'shd_update_loxone_user',
            'shd_delete_loxone_user' => 'controller-integrations.privileged.write',
            default => null,
        };
        if ($operation === null) {
            return null;
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($tool === 'shd_get_loxone_control_metadata'
            && in_array($arguments['include_secured'] ?? false, [true, 1, '1'], true)) {
            $operation = 'controller-integrations.privileged.read';
        }
        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpGenericProjectSubject('controller-integrations', is_array($scope) ? $scope : []);
        if (! $this->mcpCanonicalOperationAllowed($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP controller source operation access denied.', 403);
        }

        return null;
    }
}
