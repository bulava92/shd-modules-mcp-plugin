<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Mcp\Catalog\McpBinaryAttachment;
use App\Models\Users\ShdUser;
use App\Services\Auth\AuthentikLinkedIdentityService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationExternalAppsSettingsService;
use App\Services\Organizations\OrganizationScopedUserConnectionSettings;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Response as HttpClientResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Response as McpResponse;
use Laravel\Mcp\ResponseFactory as McpResponseFactory;
use RuntimeException;
use Throwable;

final class ZulipMcpService
{
    private const SETTINGS_KEY = 'mcp_zulip';

    public function __construct(
        private readonly OrganizationExternalAppsSettingsService $externalApps,
        private readonly OrganizationScopedUserConnectionSettings $userConnections,
    ) {}

    public function connectionSummary(ShdUser $user): array
    {
        $connection = $this->storedConnection($user);
        $authentikIdentity = app(AuthentikLinkedIdentityService::class)->identityStatus($user);
        $authentikEmail = $authentikIdentity['email'];
        $settings = $this->runtimeSettings($user);
        $serverUrl = trim((string) ($settings['server_url'] ?? ''));
        $serverHost = (string) parse_url($serverUrl, PHP_URL_HOST);
        $jwtSecret = trim((string) ($settings['jwt_secret'] ?? ''));
        $connectionMatchesServer = $serverUrl !== '' && hash_equals($connection['server_url'], $serverUrl);

        return [
            'server_configured' => $serverHost !== '',
            'server_host' => $serverHost,
            'server_url' => $serverUrl,
            'connected' => $connectionMatchesServer
                && $connection['email'] !== ''
                && $connection['api_key'] !== ''
                && ($connection['auth_method'] !== 'authentik'
                    || ($authentikEmail !== null && hash_equals($connection['email'], $authentikEmail))),
            'email' => $connection['email'],
            'auth_method' => $connection['auth_method'],
            'authentik_available' => $authentikEmail !== null && $serverHost !== '' && strlen($jwtSecret) >= 32,
            'authentik_linked' => $authentikIdentity['linked'],
            'authentik_email_verified' => $authentikIdentity['email_verified'],
            'jwt_exchange_configured' => $serverHost !== '' && strlen($jwtSecret) >= 32,
            'authentik_email' => $authentikEmail ?? '',
        ];
    }

    public function isConnected(ShdUser $user): bool
    {
        $connection = $this->storedConnection($user);
        if ($connection['email'] === '' || $connection['api_key'] === '' || ! $this->connectionMatchesServer($user, $connection)) {
            return false;
        }
        if ($connection['auth_method'] !== 'authentik') {
            return true;
        }

        $email = app(AuthentikLinkedIdentityService::class)->verifiedEmail($user);

        return $email !== null && hash_equals($connection['email'], $email);
    }

    public function connect(ShdUser $user, string $email, string $apiKey): void
    {
        $email = trim($email);
        $apiKey = trim($apiKey);
        if ($email === '' || $apiKey === '') {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_InvalidCredentials'));
        }

        $serverUrl = $this->serverUrlOrFail($user);
        $this->apiRequestWithCredentials($serverUrl, $email, $apiKey, 'GET', '/users/me');

        $this->assertServerStillAvailable($user, $serverUrl);
        $this->storeConnection($user, $email, $apiKey, 'api_key', $serverUrl);
    }

    public function connectWithAuthentik(ShdUser $user): void
    {
        $email = app(AuthentikLinkedIdentityService::class)->verifiedEmail($user);
        if ($email === null) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_AuthentikUnavailable'));
        }

        $secret = trim((string) ($this->runtimeSettings($user)['jwt_secret'] ?? ''));
        if (strlen($secret) < 32) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_AuthentikUnavailable'));
        }

        $serverUrl = $this->serverUrlOrFail($user);
        $now = time();
        $token = JWT::encode([
            'email' => $email,
            'iat' => $now,
            'exp' => $now + 60,
        ], $secret, 'HS256');

        try {
            $response = Http::acceptJson()
                ->asForm()
                ->withoutRedirecting()
                ->timeout(20)
                ->post($serverUrl.'/api/v1/jwt/fetch_api_key', ['token' => $token]);
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
        }

        $body = $response->json();
        $returnedEmail = trim(mb_strtolower((string) (is_array($body) ? ($body['email'] ?? '') : '')));
        $apiKey = trim((string) (is_array($body) ? ($body['api_key'] ?? '') : ''));
        if (! $response->successful()
            || ! is_array($body)
            || ($body['result'] ?? '') !== 'success'
            || $apiKey === ''
            || $returnedEmail !== $email) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_AuthentikFailed'));
        }

        $this->assertServerStillAvailable($user, $serverUrl);
        $this->apiRequestWithCredentials($serverUrl, $email, $apiKey, 'GET', '/users/me');
        $this->assertServerStillAvailable($user, $serverUrl);
        $this->storeConnection($user, $email, $apiKey, 'authentik', $serverUrl);
    }

    public function disconnect(ShdUser $user): void
    {
        $this->userConnections->forget($user, self::SETTINGS_KEY);
    }

    /** @param array<string, mixed> $arguments */
    public function call(Request $request, string $method, string $path, array $arguments = []): array
    {
        $user = $request->user();
        if (! $user instanceof ShdUser) {
            throw new RuntimeException((string) tr('Common_Shared_8C5268DB9D83'));
        }

        $connection = $this->storedConnection($user);
        if ($connection['email'] === '' || $connection['api_key'] === '' || ! $this->connectionMatchesServer($user, $connection)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ConnectionRequired'));
        }
        $this->assertActiveAuthentikLink($user, $connection);

        return $this->apiRequestWithCredentials(
            $this->serverUrlOrFail($user),
            $connection['email'],
            $connection['api_key'],
            $method,
            $path,
            $arguments,
        );
    }

    /** Upload file bytes through the authenticated linked-user transport. */
    public function uploadFile(Request $request, string $filename, string $contentBase64): array
    {
        $user = $request->user();
        if (! $user instanceof ShdUser) {
            throw new RuntimeException((string) tr('Common_Shared_8C5268DB9D83'));
        }
        $connection = $this->storedConnection($user);
        if ($connection['email'] === '' || $connection['api_key'] === '' || ! $this->connectionMatchesServer($user, $connection)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ConnectionRequired'));
        }
        $this->assertActiveAuthentikLink($user, $connection);
        $filename = trim(basename(str_replace('\\', '/', $filename)));
        $bytes = base64_decode($contentBase64, true);
        if ($filename === '' || $bytes === false || $bytes === '' || strlen($bytes) > 10 * 1024 * 1024) {
            throw new RuntimeException('File must be valid base64 and no larger than 10 MiB.');
        }
        try {
            $response = Http::withBasicAuth($connection['email'], $connection['api_key'])
                ->acceptJson()->withoutRedirecting()->timeout(30)
                ->attach('file', $bytes, $filename)
                ->post($this->serverUrlOrFail($user).'/api/v1/user_uploads');
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
        }
        return $this->successfulBody($response);
    }

    public function showImage(Request $request, string $imageUrl): McpResponse|McpResponseFactory
    {
        $user = $request->user();
        if (! $user instanceof ShdUser) {
            throw new RuntimeException((string) tr('Common_Shared_8C5268DB9D83'));
        }

        $connection = $this->storedConnection($user);
        if ($connection['email'] === '' || $connection['api_key'] === '' || ! $this->connectionMatchesServer($user, $connection)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ConnectionRequired'));
        }
        $this->assertActiveAuthentikLink($user, $connection);

        $serverUrl = $this->serverUrlOrFail($user);
        $url = $this->validatedUploadUrl($serverUrl, $imageUrl);

        try {
            $response = Http::withBasicAuth($connection['email'], $connection['api_key'])
                ->accept('*/*')
                ->withoutRedirecting()
                ->timeout(20)
                ->get($url);
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
        }

        $mimeType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
        if (! $response->successful()
            || ! in_array($mimeType, ['image/avif', 'image/bmp', 'image/gif', 'image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        $image = $response->body();
        if ($image === '' || strlen($image) > 10 * 1024 * 1024) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $filename = trim((string) preg_replace('/[\\x00-\\x1F\\x7F]/', '', basename($path)));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            $filename = match ($mimeType) {
                'image/avif' => 'image.avif',
                'image/bmp' => 'image.bmp',
                'image/gif' => 'image.gif',
                'image/jpeg' => 'image.jpg',
                'image/png' => 'image.png',
                'image/webp' => 'image.webp',
                default => 'image',
            };
        }
        $structured = ['ok' => true, 'data' => [
            'content_type' => $mimeType,
            'filename' => $filename,
            'size' => strlen($image),
        ]];

        return McpResponse::make([
            McpResponse::image($image, $mimeType),
            McpBinaryAttachment::resourceResponse($image, $filename, 'zulip', $mimeType),
        ])->withStructuredContent($structured);
    }

    public function getAttachment(Request $request, string $attachmentUrl): McpResponse|McpResponseFactory
    {
        $user = $request->user();
        if (! $user instanceof ShdUser) {
            throw new RuntimeException((string) tr('Common_Shared_8C5268DB9D83'));
        }

        $connection = $this->storedConnection($user);
        if ($connection['email'] === '' || $connection['api_key'] === '' || ! $this->connectionMatchesServer($user, $connection)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ConnectionRequired'));
        }
        $this->assertActiveAuthentikLink($user, $connection);

        $serverUrl = $this->serverUrlOrFail($user);
        $url = $this->validatedUploadUrl($serverUrl, $attachmentUrl);
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
        $filename = trim((string) preg_replace('/[\\x00-\\x1F\\x7F]/', '', basename($path)));
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $mimeTypes = [
            'pdf' => 'application/pdf',
            'avif' => 'image/avif',
            'bmp' => 'image/bmp',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'gif' => 'image/gif',
            'jpeg' => 'image/jpeg',
            'jpg' => 'image/jpeg',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'png' => 'image/png',
            'rtf' => 'application/rtf',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'odp' => 'application/vnd.oasis.opendocument.presentation',
            'csv' => 'text/csv',
            'txt' => 'text/plain',
            'webp' => 'image/webp',
            'md' => 'text/markdown',
        ];

        if ($filename === '' || $filename === '.' || $filename === '..' || ! isset($mimeTypes[$extension])) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        if ($mimeTypes[$extension] === 'application/pdf') {
            try {
                $response = Http::withBasicAuth($connection['email'], $connection['api_key'])
                    ->accept('*/*')
                    ->withoutRedirecting()
                    ->timeout(20)
                    ->get($url);
            } catch (Throwable) {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
            }

            $content = $response->body();
            if (! $response->successful() || $content === '' || ! str_contains(substr($content, 0, 1024), '%PDF-')) {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
            }

            return McpBinaryAttachment::response($content, $filename, 'zulip', [
                'ok' => true,
                'data' => [
                    'content_type' => 'application/pdf',
                    'filename' => $filename,
                    'size' => strlen($content),
                ],
            ]);
        }

        if (str_starts_with($mimeTypes[$extension], 'image/')) {
            try {
                $response = Http::withBasicAuth($connection['email'], $connection['api_key'])
                    ->accept('*/*')
                    ->withoutRedirecting()
                    ->timeout(20)
                    ->get($url);
            } catch (Throwable) {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
            }

            $contentType = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0]));
            $content = $response->body();
            if (! $response->successful()
                || $contentType !== $mimeTypes[$extension]
                || $content === ''
                || strlen($content) > 10 * 1024 * 1024) {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
            }

            return McpBinaryAttachment::embedFileResult(['ok' => true, 'data' => [
                'content_type' => $contentType,
                'content_base64' => base64_encode($content),
                'filename' => $filename,
                'size' => strlen($content),
            ]], 'zulip');
        }

        return McpResponse::resourceLink(
            $url,
            $filename,
            $mimeTypes[$extension],
            $filename,
            'Zulip document attachment. Open the link to view or download it.',
        );
    }

    /** @param array<string, mixed> $arguments */
    private function apiRequestWithCredentials(
        string $serverUrl,
        string $email,
        string $apiKey,
        string $method,
        string $path,
        array $arguments = [],
    ): array {
        $url = $serverUrl.'/api/v1/'.ltrim($path, '/');
        $normalizedArguments = array_map(
            static fn (mixed $value): mixed => is_bool($value) ? ($value ? 'true' : 'false') : $value,
            $arguments,
        );
        $client = Http::withBasicAuth($email, $apiKey)
            ->acceptJson()
            ->asForm()
            ->withoutRedirecting()
            ->timeout(20);

        try {
            $response = match (strtoupper($method)) {
                'GET' => $client->get($url, $normalizedArguments),
                'POST' => $client->post($url, $normalizedArguments),
                'PATCH' => $client->patch($url, $normalizedArguments),
                'DELETE' => $client->delete($url, $normalizedArguments),
                default => throw new RuntimeException((string) tr('Profile_ZulipMcp_UnsupportedMethod')),
            };
        } catch (Throwable $exception) {
            if ($exception instanceof RuntimeException) {
                throw $exception;
            }

            throw new RuntimeException((string) tr('Profile_ZulipMcp_ServerUnavailable'));
        }

        return $this->successfulBody($response);
    }

    private function successfulBody(HttpClientResponse $response): array
    {
        $body = $response->json();
        if (! $response->successful() || ! is_array($body) || ($body['result'] ?? '') !== 'success') {
            if ($response->status() === 403) {
                throw new RuntimeException('Zulip denied this operation for the linked user.');
            }
            if ($response->status() === 404) {
                throw new RuntimeException('Zulip resource was not found or this endpoint is unavailable on the server version.');
            }
            if ($response->status() === 429) {
                throw new RuntimeException('Zulip rate limit exceeded; retry later.');
            }
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        return $body;
    }

    private function storeConnection(ShdUser $user, string $email, string $apiKey, string $authMethod, string $serverUrl): void
    {
        $this->userConnections->put($user, self::SETTINGS_KEY, [
            'email' => $email,
            'api_key_enc' => Crypt::encryptString($apiKey),
            'auth_method' => $authMethod,
            'server_url' => rtrim($serverUrl, '/'),
        ]);
    }

    /** @param array{email:string,api_key:string,auth_method:string} $connection */
    private function assertActiveAuthentikLink(ShdUser $user, array $connection): void
    {
        if ($connection['auth_method'] !== 'authentik') {
            return;
        }

        $email = app(AuthentikLinkedIdentityService::class)->verifiedEmail($user);
        if ($email === null || ! hash_equals($connection['email'], $email)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_AuthentikUnavailable'));
        }
    }

    /** @return array{email:string,api_key:string,auth_method:string,server_url:string} */
    private function storedConnection(ShdUser $user): array
    {
        $connection = $this->userConnections->get($user, self::SETTINGS_KEY);
        $encryptedKey = trim((string) ($connection['api_key_enc'] ?? ''));
        $apiKey = '';

        if ($encryptedKey !== '') {
            try {
                $apiKey = trim(Crypt::decryptString($encryptedKey));
            } catch (Throwable) {
                $apiKey = '';
            }
        }

        $savedServerUrl = rtrim(trim((string) ($connection['server_url'] ?? '')), '/');
        if ($savedServerUrl === '' && $this->userConnections->currentOrganizationId($user) <= 1) {
            $savedServerUrl = $this->serverUrl($user);
        }

        return [
            'email' => trim((string) ($connection['email'] ?? '')),
            'api_key' => $apiKey,
            'auth_method' => trim((string) ($connection['auth_method'] ?? 'api_key')) === 'authentik' ? 'authentik' : 'api_key',
            'server_url' => $savedServerUrl,
        ];
    }

    private function runtimeSettings(ShdUser $user): array
    {
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
        if (! $organization || ! app(\App\Services\Organizations\OrganizationModuleAccess::class)->isEnabled($organization, 'zulip')) {
            return [];
        }

        return $this->externalApps->runtime($organization, 'zulip');
    }

    private function serverUrl(?ShdUser $user = null): string
    {
        if (! $user instanceof ShdUser) {
            $request = request();
            $candidate = $request->user();
            $user = $candidate instanceof ShdUser ? $candidate : null;
        }

        return $user instanceof ShdUser
            ? rtrim(trim((string) ($this->runtimeSettings($user)['server_url'] ?? '')), '/')
            : '';
    }

    private function serverUrlOrFail(ShdUser $user): string
    {
        $serverUrl = $this->serverUrl($user);
        $parts = parse_url($serverUrl);

        if ($serverUrl === ''
            || ! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            throw new RuntimeException((string) tr('ProjectSummary_IntegrationOffline'));
        }

        return $serverUrl;
    }

    private function connectionMatchesServer(ShdUser $user, array $connection): bool
    {
        $serverUrl = $this->serverUrl($user);

        return $serverUrl !== ''
            && trim((string) ($connection['server_url'] ?? '')) !== ''
            && hash_equals(rtrim((string) $connection['server_url'], '/'), $serverUrl);
    }

    private function assertServerStillAvailable(ShdUser $user, string $serverUrl): void
    {
        if (! hash_equals($serverUrl, $this->serverUrlOrFail($user))) {
            throw new RuntimeException((string) tr('ProjectSummary_IntegrationOffline'));
        }
    }

    private function validatedUploadUrl(string $serverUrl, string $imageUrl): string
    {
        $imageUrl = trim($imageUrl);
        $serverParts = parse_url($serverUrl);
        $imageParts = parse_url($imageUrl);

        if ($imageUrl === '' || ! is_array($serverParts) || ! is_array($imageParts)) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        if (isset($imageParts['scheme']) || isset($imageParts['host'])) {
            if (strtolower((string) ($imageParts['scheme'] ?? '')) !== strtolower((string) ($serverParts['scheme'] ?? ''))
                || strtolower((string) ($imageParts['host'] ?? '')) !== strtolower((string) ($serverParts['host'] ?? ''))
                || ($imageParts['port'] ?? null) !== ($serverParts['port'] ?? null)
                || isset($imageParts['user'])
                || isset($imageParts['pass'])) {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
            }
        }

        $path = (string) ($imageParts['path'] ?? '');
        $decodedPath = rawurldecode($path);
        if (isset($imageParts['query'])
            || isset($imageParts['fragment'])
            || str_contains($decodedPath, "\0")
            || str_contains($decodedPath, '\\')
            || ! str_starts_with($decodedPath, '/user_uploads/')) {
            throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
        }

        foreach (explode('/', $decodedPath) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new RuntimeException((string) tr('Profile_ZulipMcp_ApiError'));
            }
        }

        return isset($imageParts['scheme']) || isset($imageParts['host'])
            ? $imageUrl
            : rtrim($serverUrl, '/').$path;
    }
}
