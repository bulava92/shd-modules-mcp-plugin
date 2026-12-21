<?php

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Mcp\McpEndpoints;
use App\Models\Api\McpAccessToken;
use App\Models\Api\McpOauthAuthorizationCode;
use App\Models\Api\McpOauthClient;
use App\Models\Api\McpOauthToken;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessOauthConsentBridge;
use App\Services\Auth\TwoFactorService;
use App\Services\Organizations\CurrentOrganizationResolver;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class McpOauthController extends Controller
{
    private const CLIENT_ASSERTION_TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

    private const CLIENT_ASSERTION_ALGORITHMS = ['RS256'];

    private const TOKEN_ENDPOINT_AUTH_METHODS = ['none', 'private_key_jwt', 'client_secret_basic', 'client_secret_post'];

    public function authorizationServerMetadata(Request $request): JsonResponse
    {
        return response()->json([
            'issuer' => $this->externalIssuer($request),
            'authorization_endpoint' => route('mcp.oauth.authorize'),
            'token_endpoint' => route('mcp.oauth.token'),
            'registration_endpoint' => route('mcp.oauth.register'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => self::TOKEN_ENDPOINT_AUTH_METHODS,
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp', 'offline_access', 'shd_mcp_read', 'shd_mcp_write'],
            'resource_parameter_supported' => true,
            'client_id_metadata_document_supported' => true,
        ]);
    }


    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'redirect_uris' => ['required', 'array', 'min:1', 'max:20'],
            'redirect_uris.*' => ['required', 'string', 'max:2048'],
            'client_name' => ['nullable', 'string', 'max:191'],
            'token_endpoint_auth_method' => ['nullable', 'in:none,client_secret_basic,client_secret_post'],
            'grant_types' => ['nullable', 'array', 'max:5'],
            'grant_types.*' => ['string', 'in:authorization_code,refresh_token'],
            'response_types' => ['nullable', 'array', 'max:5'],
            'response_types.*' => ['string', 'in:code'],
            'scope' => ['nullable', 'string', 'max:255'],
        ]);

        $redirectUris = [];
        foreach ($data['redirect_uris'] as $uri) {
            $uri = trim((string) $uri);
            abort_unless($this->isAllowedRedirectUri($uri), 400);
            $redirectUris[] = $uri;
        }
        $redirectUris = array_values(array_unique($redirectUris));

        $authMethod = (string) ($data['token_endpoint_auth_method'] ?? 'none');
        $grantTypes = array_values(array_unique((array) ($data['grant_types'] ?? ['authorization_code', 'refresh_token'])));
        $responseTypes = array_values(array_unique((array) ($data['response_types'] ?? ['code'])));
        $scope = $this->normalizeScope((string) ($data['scope'] ?? 'mcp'));

        $clientId = 'mcpdcr_'.Str::random(32);
        $clientSecret = $authMethod === 'none' ? null : 'mcpsec_'.Str::random(48);

        McpOauthClient::query()->create([
            'client_id' => $clientId,
            'client_secret_hash' => $clientSecret !== null ? hash('sha256', $clientSecret) : null,
            'client_name' => isset($data['client_name']) ? trim((string) $data['client_name']) : null,
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => $authMethod,
            'grant_types' => $grantTypes,
            'response_types' => $responseTypes,
            'scope' => $scope,
            'created_ip' => $request->ip(),
        ]);

        $payload = [
            'client_id' => $clientId,
            'client_id_issued_at' => now()->timestamp,
            'client_name' => isset($data['client_name']) ? trim((string) $data['client_name']) : null,
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => $authMethod,
            'grant_types' => $grantTypes,
            'response_types' => $responseTypes,
            'scope' => $scope,
        ];

        if ($clientSecret !== null) {
            $payload['client_secret'] = $clientSecret;
            $payload['client_secret_expires_at'] = 0;
        }

        return response()->json($payload, 201);
    }

    public function protectedResourceMetadata(Request $request, ?string $module = null): JsonResponse
    {
        $module = trim((string) $module);
        abort_unless($module === '' || in_array($module, McpEndpoints::modules(), true), 404);

        return response()->json([
            'resource' => McpEndpoints::resourceUrl($module, $request->routeIs('mcp.oauth.protected_resource_metadata.module_root')),
            'authorization_servers' => [$this->externalIssuer($request)],
            'scopes_supported' => ['mcp'],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function authorize(Request $request): JsonResponse|RedirectResponse|\Illuminate\Http\Response
    {
        if ($request->isMethod('post')) {
            $providedToken = (string) $request->input('_token', '');
            abort_unless($providedToken !== '' && hash_equals((string) $request->session()->token(), $providedToken), 419);
        }

        $data = $request->validate([
            'response_type' => ['required', 'in:code'],
            'client_id' => ['required', 'string', 'max:191'],
            'redirect_uri' => ['required', 'url', 'max:2048'],
            'scope' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:2048'],
            'resource' => ['required', 'url', 'max:2048'],
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43,128}$/'],
            'code_challenge_method' => ['required', 'in:S256'],
        ]);
        if (config('access_service.enabled') === true) {
            return $this->authorizeViaAccessService($request, $data);
        }

        $this->assertClient($data['client_id'], $data['redirect_uri'], $request->user());

        if ($request->isMethod('post')) {
            $approval = (string) $request->input('approval', '');
            abort_unless(in_array($approval, ['approve', 'cancel'], true), 403);

            if ($approval === 'cancel') {
                $query = ['error' => 'access_denied'];
                if (isset($data['state'])) {
                    $query['state'] = $data['state'];
                }
                $separator = str_contains($data['redirect_uri'], '?') ? '&' : '?';

                return redirect()->away($data['redirect_uri'].$separator.http_build_query($query))
                    ->header('Cache-Control', 'no-store')
                    ->header('Pragma', 'no-cache');
            }
        }

        $this->assertResource($data['resource']);
        $scope = $this->normalizeScope((string) ($data['scope'] ?? 'mcp'));
        $data['scope'] = $scope;
        $this->assertRequestedScope($data['client_id'], $scope);
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($request->user(), $request);
        $organizationId = (int) ($organization?->getKey() ?? 0);
        abort_unless($organizationId > 0, 403);
        abort_unless(app(\App\Services\Organizations\OrganizationModuleAccess::class)->isEnabled($organization, 'mcp'), 404);

        if ($request->isMethod('get')) {
            $clientName = $this->clientName($data['client_id']);
            return response()->view('mcp.oauth-consent', [
                'account' => trim((string) ($request->user()->name ?: $request->user()->username ?: $request->user()->email ?: '')),
                'accountEmail' => (string) $request->user()->email,
                'clientId' => $data['client_id'],
                'clientName' => $clientName,
                'organizationId' => $organizationId,
                'organizationName' => (string) ($organization?->name ?? ''),
                'requestData' => $data,
                'scope' => $scope,
            ])
                ->header('Cache-Control', 'no-store');
        }

        abort_unless((int) $request->input('organization_id', 0) === $organizationId, 403);
        $this->assertConsentMfa($request, $request->user(), $organizationId);

        $code = 'mcpac_'.Str::random(64);
        McpOauthAuthorizationCode::query()->create([
            'user_id' => (int) $request->user()->id,
            'organization_id' => $organizationId,
            'client_id' => $data['client_id'],
            'redirect_uri' => $data['redirect_uri'],
            'resource' => $data['resource'],
            'code_hash' => hash('sha256', $code),
            'code_challenge' => $data['code_challenge'],
            'scope' => $scope,
            'expires_at' => now()->addSeconds((int) config('shd.mcp_oauth.authorization_code_ttl_seconds', 300)),
        ]);

        $query = ['code' => $code];
        if (isset($data['state'])) {
            $query['state'] = $data['state'];
        }

        return redirect()->away($data['redirect_uri'].(str_contains($data['redirect_uri'], '?') ? '&' : '?').http_build_query($query));
    }

    /** @param array<string, mixed> $data */
    private function authorizeViaAccessService(Request $request, array $data): RedirectResponse|\Illuminate\Http\Response
    {
        $user = $request->user();
        abort_unless($user instanceof ShdUser, 401);
        $this->assertClient($data['client_id'], $data['redirect_uri'], $user);
        $this->assertResource($data['resource']);
        $scope = $this->normalizeScope((string) ($data['scope'] ?? 'mcp'));
        $data['scope'] = $scope;
        $this->assertRequestedScope($data['client_id'], $scope);

        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, $request);
        $organizationId = (int) ($organization?->getKey() ?? 0);
        abort_unless($organization !== null && $organizationId > 0, 403);
        abort_unless(app(\App\Services\Organizations\OrganizationModuleAccess::class)->isEnabled($organization, 'mcp'), 404);

        $bridge = app(AccessOauthConsentBridge::class);

        if ($request->isMethod('get')) {
            try {
                $consent = $bridge->startConsent($user, $organization, $data, $request);
            } catch (\RuntimeException|\InvalidArgumentException $e) {
                $code = (int) $e->getCode();
                abort(in_array($code, [400, 401, 403, 404, 409, 429, 503, 504], true) ? $code : 503, $e->getMessage());
            }
            $consentRef = is_string($consent['consent_ref'] ?? null) ? trim($consent['consent_ref']) : '';
            abort_if($consentRef === '', 503);

            return response()->view('mcp.oauth-consent', [
                'account' => trim((string) ($user->name ?: $user->username ?: $user->email ?: '')),
                'accountEmail' => (string) $user->email,
                'clientId' => $data['client_id'],
                'clientName' => $this->clientName($data['client_id']),
                'organizationId' => $organizationId,
                'organizationName' => (string) ($organization->name ?? ''),
                'requestData' => $data,
                'scope' => $scope,
                'consentRef' => $consentRef,
            ])->header('Cache-Control', 'no-store');
        }

        $approval = (string) $request->input('approval', '');
        abort_unless(in_array($approval, ['approve', 'cancel'], true), 403);
        abort_unless((int) $request->input('organization_id', 0) === $organizationId, 403);
        $consentRef = trim((string) $request->input('consent_ref', ''));
        abort_if($consentRef === '', 400);

        if ($approval === 'cancel') {
            try {
                $bridge->completeConsent($user, $organization, $consentRef, false, $request);
            } catch (\RuntimeException $e) {
                if ((int) $e->getCode() !== 403 || ! str_contains($e->getMessage(), '[access_denied]')) {
                    $code = (int) $e->getCode();
                    abort(in_array($code, [400, 401, 403, 404, 409, 429, 503, 504], true) ? $code : 503, $e->getMessage());
                }
            }
            $query = ['error' => 'access_denied'];
            if (isset($data['state']) && $data['state'] !== '') {
                $query['state'] = $data['state'];
            }
            $separator = str_contains($data['redirect_uri'], '?') ? '&' : '?';

            return redirect()->away($data['redirect_uri'].$separator.http_build_query($query))
                ->header('Cache-Control', 'no-store')
                ->header('Pragma', 'no-cache');
        }

        $this->assertConsentMfa($request, $user, $organizationId);

        try {
            $result = $bridge->completeConsent($user, $organization, $consentRef, true, $request);
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $code = (int) $e->getCode();
            abort(in_array($code, [400, 401, 403, 404, 409, 429, 503, 504], true) ? $code : 503, $e->getMessage());
        }

        $query = ['code' => $result['code']];
        $state = $result['state'] !== '' ? $result['state'] : (string) ($data['state'] ?? '');
        if ($state !== '') {
            $query['state'] = $state;
        }
        $targetRedirect = $result['redirect_uri'] !== '' ? $result['redirect_uri'] : (string) $data['redirect_uri'];
        $separator = str_contains($targetRedirect, '?') ? '&' : '?';

        return redirect()->away($targetRedirect.$separator.http_build_query($query))
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    private function assertConsentMfa(Request $request, ShdUser $user, int $organizationId): void
    {
        $service = app(TwoFactorService::class);
        $policy = $service->policyForUser($user, $request, $organizationId);
        abort_unless(
            $policy !== TwoFactorService::POLICY_REQUIRED
                || $service->hasFreshVerificationForUser($request, $user),
            403,
        );
    }

    private function clientName(string $clientId): string
    {
        $client = McpOauthClient::query()->where('client_id', $clientId)->first();

        return trim((string) ($client?->client_name ?? '')) ?: $clientId;
    }

    private function assertRequestedScope(string $clientId, string $scope): void
    {
        if (! str_starts_with($clientId, 'mcpdcr_')) {
            return;
        }

        $client = McpOauthClient::query()->where('client_id', $clientId)->first();
        abort_unless($client instanceof McpOauthClient, 400);
        $registeredScopes = preg_split('/\s+/', $this->normalizeScope((string) ($client->scope ?? 'mcp'))) ?: [];
        abort_unless(count(array_diff(preg_split('/\s+/', $scope) ?: [], $registeredScopes)) === 0, 400);
    }

    public function token(Request $request): JsonResponse
    {
        $grantType = (string) $request->input('grant_type', '');
        $clientId = trim((string) ($request->getUser() ?: $request->input('client_id', '')));
        $clientSecret = trim((string) ($request->getPassword() ?: $request->input('client_secret', '')));
        abort_unless($this->authenticateClient($clientId, $clientSecret, $request), 401);

        return match ($grantType) {
            'authorization_code' => $this->exchangeAuthorizationCode($request, $clientId),
            'refresh_token' => $this->refreshToken($request, $clientId),
            default => response()->json(['error' => 'unsupported_grant_type'], 400),
        };
    }

    private function exchangeAuthorizationCode(Request $request, string $clientId): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'redirect_uri' => ['required', 'url', 'max:2048'],
            'code_verifier' => ['required', 'string', 'regex:/^[A-Za-z0-9._~-]{43,128}$/'],
            'resource' => ['required', 'url', 'max:2048'],
        ]);
        $this->assertResource($data['resource']);

        return DB::transaction(function () use ($data, $clientId): JsonResponse {
            $code = McpOauthAuthorizationCode::query()
                ->where('code_hash', hash('sha256', $data['code']))
                ->where('client_id', $clientId)
                ->where('redirect_uri', $data['redirect_uri'])
                ->where('resource', $data['resource'])
                ->whereNull('consumed_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (! $code || (int) $code->organization_id < 1 || ! hash_equals($code->code_challenge, $this->codeChallenge($data['code_verifier']))) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            $user = ShdUser::query()->find((int) $code->user_id);
            if (! $user instanceof ShdUser || ! $user->accountAccessAllowed()) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            if (! $this->organizationAllowsMcp($user, (int) $code->organization_id)) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            $code->update(['consumed_at' => now()]);

            return $this->issueTokens((int) $code->user_id, $clientId, $data['resource'], (string) $code->scope, (int) $code->organization_id);
        });
    }

    private function refreshToken(Request $request, string $clientId): JsonResponse
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'max:255'], 'resource' => ['required', 'url', 'max:2048']]);
        $this->assertResource($data['resource']);

        return DB::transaction(function () use ($data, $clientId): JsonResponse {
            $token = McpOauthToken::query()
                ->where('refresh_token_hash', hash('sha256', $data['refresh_token']))
                ->where('client_id', $clientId)
                ->where('resource', $data['resource'])
                ->whereNull('revoked_at')
                ->where('refresh_token_expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (! $token
                || (int) $token->organization_id < 1
                || ! in_array('offline_access', preg_split('/\s+/', trim((string) $token->scope)) ?: [], true)) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            $user = ShdUser::query()->find((int) $token->user_id);
            if (! $user instanceof ShdUser || ! $user->accountAccessAllowed()) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            if (! $this->organizationAllowsMcp($user, (int) $token->organization_id)) {
                return response()->json(['error' => 'invalid_grant'], 400);
            }
            $token->update(['revoked_at' => now()]);

            return $this->issueTokens((int) $token->user_id, $clientId, $data['resource'], (string) $token->scope, (int) $token->organization_id);
        });
    }

    private function issueTokens(int $userId, string $clientId, string $resource, string $scope, int $organizationId): JsonResponse
    {
        $scope = $this->normalizeScope($scope);
        $user = ShdUser::query()->find($userId);
        if (! $user instanceof ShdUser || ! $user->accountAccessAllowed()) {
            return response()->json(['error' => 'invalid_grant'], 400);
        }

        $accessExpires = now()->addSeconds((int) config('shd.mcp_oauth.access_token_ttl_seconds', 3600));
        $access = $this->createAccessToken($userId, $clientId, $resource, $scope, $accessExpires);
        $refresh = in_array('offline_access', preg_split('/\s+/', trim($scope)) ?: [], true)
            ? 'mcprt_'.Str::random(64)
            : null;
        $refreshExpires = $refresh === null ? null : now()->addSeconds((int) config('shd.mcp_oauth.refresh_token_ttl_seconds', 2592000));
        McpOauthToken::query()->create([
            'user_id' => $userId,
            'organization_id' => $organizationId,
            'client_id' => $clientId,
            'resource' => $resource,
            'scope' => $scope,
            'access_token_hash' => hash('sha256', $access),
            'refresh_token_hash' => $refresh === null ? null : hash('sha256', $refresh),
            'access_token_expires_at' => $accessExpires,
            'refresh_token_expires_at' => $refreshExpires,
        ]);

        $response = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => max(1, $accessExpires->getTimestamp() - now()->getTimestamp()), 'scope' => $scope];
        if ($refresh !== null) {
            $response['refresh_token'] = $refresh;
        }

        return response()->json($response)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    private function organizationAllowsMcp(ShdUser $user, int $organizationId): bool
    {
        $organization = app(CurrentOrganizationResolver::class)->organizationById($organizationId);

        return $organization !== null && $user->organizationMembership($organizationId) !== null
            && app(\App\Services\Organizations\OrganizationModuleAccess::class)->isEnabled($organization, 'mcp');
    }

    private function assertClient(string $clientId, string $redirectUri, ?ShdUser $authenticatedUser = null): void
    {
        if ($this->isChatGptOpaqueClientId($clientId)) {
            abort_unless($this->isChatGptConnectorRedirectUri($redirectUri), 400);

            return;
        }

        if (str_starts_with($clientId, 'mcpdcr_') && ($dcrClient = McpOauthClient::query()->where('client_id', $clientId)->first())) {
            abort_unless(in_array($redirectUri, (array) ($dcrClient->redirect_uris ?? []), true), 400);

            return;
        }

        if (($tokenUser = $this->resolveUserByClientId($clientId)) instanceof ShdUser) {
            abort_if($authenticatedUser instanceof ShdUser && (int) $authenticatedUser->id !== (int) $tokenUser->id, 403);
            abort_unless($this->isAllowedTokenClientRedirectUri($redirectUri), 400);

            return;
        }

        abort_unless($this->isChatGptClientMetadataUrl($clientId), 400);

        $metadata = $this->clientMetadata($clientId);

        abort_unless(
            ($metadata['client_id'] ?? null) === $clientId
            && $this->clientAuthenticationMethods($metadata) !== []
            && in_array($redirectUri, (array) ($metadata['redirect_uris'] ?? []), true),
            400,
        );
    }

    private function authenticateClient(string $clientId, string $clientSecret, ?Request $request = null): bool
    {
        if ($this->isChatGptOpaqueClientId($clientId)) {
            return true;
        }

        if (str_starts_with($clientId, 'mcpdcr_') && ($dcrClient = McpOauthClient::query()->where('client_id', $clientId)->first())) {
            $dcrClient->forceFill(['last_used_at' => now()])->save();
            if ($dcrClient->token_endpoint_auth_method === 'none') {
                return $clientSecret === '';
            }

            return $clientSecret !== ''
                && is_string($dcrClient->client_secret_hash)
                && hash_equals($dcrClient->client_secret_hash, hash('sha256', $clientSecret));
        }

        if ($clientSecret !== '' && ($tokenUser = $this->resolveUserByClientId($clientId)) instanceof ShdUser) {
            return $this->verifyUserMcpToken($tokenUser, $clientSecret);
        }

        if ($clientSecret !== '' || ! $this->isChatGptClientMetadataUrl($clientId)) {
            return false;
        }

        try {
            $metadata = $this->clientMetadata($clientId);
            $methods = $this->clientAuthenticationMethods($metadata);
            $request ??= Request::create('/mcp/oauth/token', 'POST');
            $hasClientAssertion = trim((string) $request->input('client_assertion', '')) !== ''
                || trim((string) $request->input('client_assertion_type', '')) !== '';

            if ($hasClientAssertion) {
                return in_array('private_key_jwt', $methods, true)
                    && $this->authenticatePrivateKeyJwt($request, $clientId, $metadata);
            }

            return in_array('none', $methods, true);
        } catch (\Throwable $exception) {
            if (! $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                $this->logClientAuthenticationFailure('metadata', 'unexpected_client_authentication_exception', [
                    'client_id_hash' => $this->diagnosticHash($clientId),
                    'exception' => $exception::class,
                ]);
            }

            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function clientMetadata(string $clientId): array
    {
        $ttlSeconds = max(60, (int) config('shd.mcp_oauth.client_metadata_cache_ttl_seconds', 86400));

        return Cache::remember('mcp-oauth-cimd:'.hash('sha256', $clientId), now()->addSeconds($ttlSeconds), function () use ($clientId): array {
            $guard = app(\App\Support\OutboundUrlGuard::class);

            try {
                $target = $guard->validateHttpUrl($clientId);
                $options = $guard->pinnedHttpOptions($target);
                $options['proxy'] = '';
                $response = Http::acceptJson()
                    ->withUserAgent('SHD-MCP-OAuth/1.0')
                    ->timeout(10)
                    ->retry(2, 200)
                    ->withOptions($options)
                    ->get($clientId);
            } catch (\Throwable $exception) {
                $this->logClientAuthenticationFailure('metadata', 'cimd_transport_exception', [
                    'exception' => $exception::class,
                    'client_id_hash' => $this->diagnosticHash($clientId),
                ]);
                abort(400);
            }

            if (! $response->successful()) {
                $parts = parse_url($clientId);
                $this->logClientAuthenticationFailure('metadata', 'cimd_http_error', [
                    'status' => $response->status(),
                    'client_id_hash' => $this->diagnosticHash($clientId),
                    'client_host' => $parts['host'] ?? null,
                    'client_path' => $parts['path'] ?? null,
                ]);

                abort(400);
            }
            $metadata = $response->json();
            if (! is_array($metadata)) {
                $this->logClientAuthenticationFailure('metadata', 'cimd_invalid_json', [
                    'client_id_hash' => $this->diagnosticHash($clientId),
                ]);
                abort(400);
            }

            return $metadata;
        });
    }

    /**
     * @return list<string>
     */
    private function clientAuthenticationMethods(array $metadata): array
    {
        $clientId = is_string($metadata['client_id'] ?? null) ? $metadata['client_id'] : null;
        $declaredMethods = $metadata['token_endpoint_auth_methods_supported'] ?? null;
        if (is_array($declaredMethods)) {
            $declaredMethods = array_values(array_unique(array_filter(array_map(
                static fn (mixed $method): string => is_string($method) ? trim($method) : '',
                $declaredMethods,
            ))));
        } else {
            $legacyMethod = trim((string) ($metadata['token_endpoint_auth_method'] ?? 'none'));
            $declaredMethods = $legacyMethod === '' ? [] : [$legacyMethod];
        }

        $methods = array_values(array_intersect(self::TOKEN_ENDPOINT_AUTH_METHODS, $declaredMethods));
        if ($methods === []) {
            $this->logClientAuthenticationFailure('metadata', 'unsupported_auth_method', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'declared_method_count' => count($declaredMethods),
            ]);

            return [];
        }

        if (in_array('private_key_jwt', $methods, true)) {
            $jwksUri = $this->clientJwksUri($metadata);
            $algorithm = $this->clientAssertionAlgorithm($metadata);
            if ($jwksUri === null || $algorithm === null) {
                $this->logClientAuthenticationFailure('metadata', 'private_key_jwt_metadata_invalid', [
                    'client_id_hash' => $this->diagnosticHash($clientId),
                    'jwks_uri_valid' => $jwksUri !== null,
                    'algorithm_valid' => $algorithm !== null,
                ]);

                $methods = array_values(array_diff($methods, ['private_key_jwt']));
            }
        }

        return $methods;
    }

    private function authenticatePrivateKeyJwt(Request $request, string $clientId, array $metadata): bool
    {
        $clientIdMatches = trim((string) $request->input('client_id', '')) === $clientId;
        $clientAssertionType = trim((string) $request->input('client_assertion_type', ''));
        $assertionTypeMatches = $clientAssertionType === self::CLIENT_ASSERTION_TYPE;
        if (! $clientIdMatches || ! $assertionTypeMatches) {
            $this->logClientAuthenticationFailure('metadata', 'client_assertion_binding_mismatch', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'client_id_matches' => $clientIdMatches,
                'assertion_type_matches' => $assertionTypeMatches,
                'assertion_type_present' => $clientAssertionType !== '',
                'assertion_type_length' => strlen($clientAssertionType),
                'assertion_type_hash' => $this->diagnosticHash($clientAssertionType),
            ]);

            return false;
        }

        $assertion = trim((string) $request->input('client_assertion', ''));
        if ($assertion === '' || strlen($assertion) > 8192) {
            $this->logClientAuthenticationFailure('signature', 'client_assertion_missing_or_oversized', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'assertion_length' => strlen($assertion),
            ]);

            return false;
        }

        $jwksUri = $this->clientJwksUri($metadata);
        $algorithm = $this->clientAssertionAlgorithm($metadata);
        if ($jwksUri === null || $algorithm === null) {
            $this->logClientAuthenticationFailure('metadata', 'private_key_jwt_metadata_invalid', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'jwks_uri_valid' => $jwksUri !== null,
                'algorithm_valid' => $algorithm !== null,
            ]);

            return false;
        }

        $diagnostic = null;
        $claims = $this->decodeClientAssertion($assertion, $jwksUri, $algorithm, $diagnostic);
        if (! $claims) {
            $context = is_array($diagnostic['context'] ?? null) ? $diagnostic['context'] : [];
            $this->logClientAuthenticationFailure(
                (string) ($diagnostic['stage'] ?? 'signature'),
                (string) ($diagnostic['reason'] ?? 'client_assertion_decode_failed'),
                array_merge(['client_id_hash' => $this->diagnosticHash($clientId)], $context),
            );

            return false;
        }

        $issuer = is_string($claims->iss ?? null) ? trim($claims->iss) : '';
        $subject = is_string($claims->sub ?? null) ? trim($claims->sub) : '';
        if ($issuer !== $clientId || $subject !== $clientId) {
            $this->logClientAuthenticationFailure('claims', 'issuer_or_subject_mismatch', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'issuer_matches' => $issuer === $clientId,
                'subject_matches' => $subject === $clientId,
            ]);

            return false;
        }

        $audience = $claims->aud ?? null;
        $audiences = is_string($audience)
            ? [$audience]
            : (is_array($audience) ? array_values(array_filter($audience, 'is_string')) : []);
        $expectedAudience = route('mcp.oauth.token');
        if (! in_array($expectedAudience, $audiences, true)) {
            $this->logClientAuthenticationFailure('claims', 'audience_mismatch', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'audience_type' => is_string($audience) ? 'string' : (is_array($audience) ? 'array' : ($audience === null ? 'missing' : 'other')),
                'audience_count' => count($audiences),
                'expected_audience_hash' => $this->diagnosticHash($expectedAudience),
            ]);

            return false;
        }

        $now = time();
        $expirationClaim = $claims->exp ?? null;
        if (! is_numeric($expirationClaim)) {
            $this->logClientAuthenticationFailure('claims', 'expiration_claim_invalid', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'expiration_claim_type' => get_debug_type($expirationClaim),
            ]);

            return false;
        }

        $expiration = (int) $expirationClaim;
        $maxLifetime = max(60, (int) config('shd.mcp_oauth.client_assertion_ttl_seconds', 600));
        if ($expiration <= $now) {
            $this->logClientAuthenticationFailure('claims', 'assertion_expired', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'expiration_delta_seconds' => $expiration - $now,
            ]);

            return false;
        }
        if ($expiration > $now + $maxLifetime) {
            $this->logClientAuthenticationFailure('claims', 'expiration_out_of_range', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'expiration_delta_seconds' => $expiration - $now,
                'max_lifetime_seconds' => $maxLifetime,
            ]);

            return false;
        }

        if (isset($claims->iat)) {
            if (! is_numeric($claims->iat)) {
                $this->logClientAuthenticationFailure('claims', 'issued_at_claim_invalid', [
                    'client_id_hash' => $this->diagnosticHash($clientId),
                    'issued_at_claim_type' => get_debug_type($claims->iat),
                ]);

                return false;
            }
            if ((int) $claims->iat > $now + 60) {
                $this->logClientAuthenticationFailure('claims', 'issued_at_in_future', [
                    'client_id_hash' => $this->diagnosticHash($clientId),
                    'issued_at_delta_seconds' => (int) $claims->iat - $now,
                ]);

                return false;
            }
        }

        $jti = is_string($claims->jti ?? null) ? trim($claims->jti) : '';
        if ($jti === '' || strlen($jti) > 255) {
            $this->logClientAuthenticationFailure('replay', 'jti_missing_or_invalid', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'jti_present' => $jti !== '',
                'jti_length' => strlen($jti),
            ]);

            return false;
        }

        try {
            $stored = Cache::add(
                'mcp-oauth-client-assertion-jti:'.hash('sha256', $clientId."\0".$jti),
                true,
                max(1, $expiration - $now),
            );
        } catch (\Throwable $exception) {
            $this->logClientAuthenticationFailure('replay', 'replay_store_exception', [
                'client_id_hash' => $this->diagnosticHash($clientId),
                'exception' => $exception::class,
            ]);

            return false;
        }

        if (! $stored) {
            $this->logClientAuthenticationFailure('replay', 'jti_replay_detected', [
                'client_id_hash' => $this->diagnosticHash($clientId),
            ]);

            return false;
        }

        return true;
    }

    /**
     * @param array{stage: string, reason: string, context: array<string, mixed>}|null $diagnostic
     */
    private function decodeClientAssertion(string $assertion, string $jwksUri, string $algorithm, ?array &$diagnostic = null): ?\stdClass
    {
        $cacheKey = 'mcp-oauth-cimd-jwks:'.sha1($jwksUri);
        $diagnostic = null;

        foreach ([false, true] as $refresh) {
            if ($refresh) {
                Cache::forget($cacheKey);
            }

            $stage = 'jwks';
            $jwksDiagnostic = null;
            $headers = new \stdClass();
            try {
                $jwks = $this->clientJwks($jwksUri, $jwksDiagnostic);
                if (! is_array($jwks['keys'] ?? null)) {
                    $diagnostic = [
                        'stage' => 'jwks',
                        'reason' => 'jwks_keys_member_invalid',
                        'context' => [],
                    ];

                    return null;
                }

                $keys = $this->clientJwksForAlgorithm($jwks, $algorithm);
                if ($keys === []) {
                    $diagnostic = [
                        'stage' => 'jwks',
                        'reason' => 'jwks_has_no_compatible_keys',
                        'context' => ['jwks_key_count' => count($jwks['keys'])],
                    ];

                    return null;
                }

                $stage = 'signature';
                $claims = JWT::decode($assertion, JWK::parseKeySet($keys, $algorithm), $headers);
                if (! $headers instanceof \stdClass || ($headers->alg ?? null) !== $algorithm) {
                    $diagnostic = [
                        'stage' => 'signature',
                        'reason' => 'jwt_algorithm_mismatch',
                        'context' => $this->jwtHeaderContext($headers),
                    ];

                    return null;
                }

                return $claims;
            } catch (\Throwable $exception) {
                $diagnostic = $jwksDiagnostic ?? $this->classifyClientAssertionException($exception, $stage, $headers);
                if (! $refresh) {
                    continue;
                }

                return null;
            }
        }

        return null;
    }

    /**
     * @param array{stage: string, reason: string, context: array<string, mixed>}|null $diagnostic
     * @return array<string, mixed>
     */
    private function clientJwks(string $jwksUri, ?array &$diagnostic = null): array
    {
        $diagnostic = null;
        $ttlSeconds = max(60, (int) config('shd.mcp_oauth.jwks_cache_ttl_seconds', 86400));

        return Cache::remember('mcp-oauth-cimd-jwks:'.sha1($jwksUri), now()->addSeconds($ttlSeconds), function () use ($jwksUri, &$diagnostic): array {
            $proxy = trim((string) config('services.openai.proxy'));
            $options = ['allow_redirects' => false];
            if ($proxy !== '') {
                $options['proxy'] = $proxy;
            }

            try {
                $response = Http::acceptJson()
                    ->withUserAgent('SHD-MCP-OAuth/1.0')
                    ->timeout(10)
                    ->retry(2, 200)
                    ->withOptions($options)
                    ->get($jwksUri);
            } catch (\Throwable $exception) {
                $parts = parse_url($jwksUri);
                $diagnostic = [
                    'stage' => 'jwks',
                    'reason' => 'jwks_transport_exception',
                    'context' => [
                        'exception' => $exception::class,
                        'jwks_host' => $parts['host'] ?? null,
                        'jwks_path' => $parts['path'] ?? null,
                    ],
                ];
                throw new \RuntimeException('MCP client JWKS request failed.', 0, $exception);
            }

            if (! $response->successful()) {
                $parts = parse_url($jwksUri);
                $diagnostic = [
                    'stage' => 'jwks',
                    'reason' => 'jwks_http_error',
                    'context' => [
                        'status' => $response->status(),
                        'jwks_host' => $parts['host'] ?? null,
                        'jwks_path' => $parts['path'] ?? null,
                    ],
                ];
                throw new \RuntimeException('MCP client JWKS request returned a non-success status.');
            }

            $jwks = $response->json();
            if (! is_array($jwks)) {
                $diagnostic = [
                    'stage' => 'jwks',
                    'reason' => 'jwks_invalid_json',
                    'context' => [],
                ];
                throw new \RuntimeException('MCP client JWKS response is invalid.');
            }

            return $jwks;
        });
    }

    /**
     * @return array{keys: list<array<string, mixed>>}|array{}
     */
    private function clientJwksForAlgorithm(array $jwks, string $algorithm): array
    {
        $keys = $jwks['keys'] ?? null;
        if (! is_array($keys)) {
            return [];
        }

        $keys = array_values(array_filter($keys, static function (mixed $key) use ($algorithm): bool {
            if (! is_array($key) || ($key['kty'] ?? null) !== 'RSA') {
                return false;
            }
            if (($key['alg'] ?? $algorithm) !== $algorithm || ($key['use'] ?? 'sig') !== 'sig') {
                return false;
            }

            $keyOperations = $key['key_ops'] ?? [];

            return ! is_array($keyOperations) || $keyOperations === [] || in_array('verify', $keyOperations, true);
        }));

        return $keys === [] ? [] : ['keys' => $keys];
    }

    private function clientJwksUri(array $metadata): ?string
    {
        $jwksUri = trim((string) ($metadata['jwks_uri'] ?? ''));
        $parts = parse_url($jwksUri);

        if (! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['port'], $parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])) {
            return null;
        }

        if (! $this->isPublicHttpsUrl($jwksUri)) {
            return null;
        }

        return $jwksUri;
    }

    private function clientAssertionAlgorithm(array $metadata): ?string
    {
        $algorithm = trim((string) ($metadata['token_endpoint_auth_signing_alg'] ?? ''));

        return in_array($algorithm, self::CLIENT_ASSERTION_ALGORITHMS, true) ? $algorithm : null;
    }

    /**
     * @return array{stage: string, reason: string, context: array<string, mixed>}
     */
    private function classifyClientAssertionException(\Throwable $exception, string $stage, \stdClass $headers): array
    {
        if ($exception instanceof SignatureInvalidException) {
            return [
                'stage' => 'signature',
                'reason' => 'jwt_signature_invalid',
                'context' => $this->jwtHeaderContext($headers),
            ];
        }

        if ($exception instanceof ExpiredException) {
            return [
                'stage' => 'claims',
                'reason' => 'jwt_expired',
                'context' => $this->jwtHeaderContext($headers),
            ];
        }

        if ($exception instanceof BeforeValidException) {
            return [
                'stage' => 'claims',
                'reason' => 'jwt_not_yet_valid',
                'context' => $this->jwtHeaderContext($headers),
            ];
        }

        return [
            'stage' => $stage,
            'reason' => $stage === 'jwks' ? 'jwks_cache_exception' : 'jwt_decode_failed',
            'context' => array_merge(
                ['exception' => $exception::class],
                $this->jwtHeaderContext($headers),
            ),
        ];
    }

    /**
     * @return array{jwt_alg: string|null, jwt_kid_present: bool, jwt_kid_hash: string|null}
     */
    private function jwtHeaderContext(\stdClass $headers): array
    {
        $algorithm = is_string($headers->alg ?? null) ? trim($headers->alg) : '';
        $keyId = is_string($headers->kid ?? null) ? trim($headers->kid) : '';

        return [
            'jwt_alg' => $algorithm === '' ? null : substr($algorithm, 0, 32),
            'jwt_kid_present' => $keyId !== '',
            'jwt_kid_hash' => $this->diagnosticHash($keyId),
        ];
    }

    private function diagnosticHash(?string $value): ?string
    {
        return $value === null || $value === '' ? null : substr(hash('sha256', $value), 0, 16);
    }

    /**
     * This context is deliberately allow-listed: assertions, tokens, headers,
     * request bodies, exception messages, and secrets must never be included.
     *
     * @param array<string, mixed> $context
     */
    private function logClientAuthenticationFailure(string $stage, string $reason, array $context = []): void
    {
        Log::warning('mcp.oauth.client_authentication.reject', array_merge([
            'stage' => $stage,
            'reason' => $reason,
        ], $context));
    }

    private function externalIssuer(Request $request): string
    {
        $prefix = trim((string) $request->header('X-Forwarded-Prefix', ''));
        if ($prefix !== '' && $request->isFromTrustedProxy()) {
            $normalized = '/'.trim($prefix, '/');
            if ($normalized !== '/' && preg_match('~^/[A-Za-z0-9_-]+$~', $normalized) === 1) {
                return $request->getSchemeAndHttpHost().$normalized;
            }
        }

        return $request->getSchemeAndHttpHost();
    }

    private function assertResource(string $resource): void
    {
        $allowed = [McpEndpoints::resourceUrl('')];
        foreach (McpEndpoints::modules() as $module) {
            $allowed[] = McpEndpoints::resourceUrl($module, false);
            $allowed[] = McpEndpoints::resourceUrl($module, true);
        }
        abort_unless(in_array($resource, $allowed, true), 400);
    }

    private function normalizeScope(string $scope): string
    {
        $scopes = array_values(array_unique(array_filter(preg_split('/\s+/', trim($scope)) ?: [])));
        abort_unless(
            in_array('mcp', $scopes, true)
            && count(array_diff($scopes, ['mcp', 'offline_access', 'shd_mcp_read', 'shd_mcp_write'])) === 0,
            400,
        );

        return implode(' ', $scopes);
    }

    private function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function createAccessToken(int $userId, string $clientId, string $resource, string $scope, $expiresAt): string
    {
        $header = $this->base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'at+jwt'], JSON_THROW_ON_ERROR));
        $payload = $this->base64UrlEncode(json_encode([
            'iss' => rtrim((string) config('app.url'), '/'),
            'sub' => (string) $userId,
            'aud' => $resource,
            'exp' => $expiresAt->getTimestamp(),
            'iat' => now()->getTimestamp(),
            'scope' => $scope,
            'client_id' => $clientId,
            'jti' => (string) Str::uuid(),
        ], JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $header.'.'.$payload, $this->oauthSigningKey(), true);

        return $header.'.'.$payload.'.'.$this->base64UrlEncode($signature);
    }

    private function oauthSigningKey(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $key;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function isChatGptClientMetadataUrl(string $clientId): bool
    {
        return $this->isPublicHttpsUrl($clientId);
    }

    private function isPublicHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user'], $parts['pass'], $parts['fragment'])) {
            return false;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        $ips = gethostbynamel($host);
        if (! is_array($ips) || $ips === []) {
            return false;
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
        }

        return true;
    }

    private function isAllowedRedirectUri(string $redirectUri): bool
    {
        $parts = parse_url($redirectUri);
        if (! is_array($parts) || isset($parts['user'], $parts['pass'], $parts['fragment'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        if ($scheme === 'http'
            && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true)
            && isset($parts['port'])
            && (int) $parts['port'] >= 1
            && (int) $parts['port'] <= 65535) {
            return true;
        }

        return $scheme === 'https' && $this->isPublicHttpsUrl($redirectUri);
    }

    private function isChatGptOpaqueClientId(string $clientId): bool
    {
        return preg_match('/\\Amcp_[A-Za-z0-9_-]{16,128}\\z/D', $clientId) === 1;
    }

    private function isChatGptConnectorRedirectUri(string $redirectUri): bool
    {
        $parts = parse_url($redirectUri);

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && ($parts['host'] ?? null) === 'chatgpt.com'
            && ! isset($parts['port'], $parts['user'], $parts['pass'], $parts['query'], $parts['fragment'])
            && preg_match('~/connector/oauth/[A-Za-z0-9_-]{8,128}\\z~D', (string) ($parts['path'] ?? '')) === 1;
    }

    private function resolveUserByClientId(string $clientId): ?ShdUser
    {
        $normalized = trim($clientId);
        if (
            $normalized === ''
            || $this->isChatGptOpaqueClientId($normalized)
            || str_starts_with($normalized, 'http://')
            || str_starts_with($normalized, 'https://')
        ) {
            return null;
        }

        return ShdUser::query()
            ->where('username', $normalized)
            ->orWhere('email', $normalized)
            ->first();
    }

    private function verifyUserMcpToken(ShdUser $user, string $given): bool
    {
        $staticToken = trim((string) config('shd.mcp_access_token', ''));
        $staticUsername = trim((string) config('shd.mcp_access_user', 'codex'));
        if ($staticToken !== '' && hash_equals($staticToken, $given) && $user->username === $staticUsername) {
            return true;
        }

        if (! McpAccessToken::tableAvailable()) {
            return false;
        }

        return McpAccessToken::query()
            ->mcp()
            ->where('user_id', $user->id)
            ->where('token_hash', hash('sha256', $given))
            ->whereNull('revoked_at')
            ->exists();
    }

    private function isAllowedTokenClientRedirectUri(string $redirectUri): bool
    {
        $parts = parse_url($redirectUri);
        if (! is_array($parts) || isset($parts['user'], $parts['pass'], $parts['fragment'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true)) {
            return true;
        }

        if ($scheme !== 'https') {
            return false;
        }

        if (in_array($host, ['chatgpt.com', 'claude.ai', 'gemini.google.com', 'aistudio.google.com', 'accounts.google.com'], true)) {
            return true;
        }

        return str_ends_with($host, '.google.com')
            || str_ends_with($host, '.googleusercontent.com')
            || str_ends_with($host, '.googleapis.com');
    }
}
