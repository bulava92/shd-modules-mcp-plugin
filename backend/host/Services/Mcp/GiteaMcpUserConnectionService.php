<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Users\ShdUser;
use App\Services\Auth\AuthentikLinkedIdentityService;
use App\Services\Integrations\GiteaService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationExternalAppsSettingsService;
use App\Services\Organizations\OrganizationScopedUserConnectionSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;
use Throwable;

final class GiteaMcpUserConnectionService
{
    private const SETTINGS_KEY = 'mcp_gitea';

    public function __construct(
        private readonly GiteaService $gitea,
        private readonly OrganizationExternalAppsSettingsService $externalApps,
        private readonly OrganizationScopedUserConnectionSettings $userConnections,
    ) {}

    public function connectionSummary(ShdUser $user): array
    {
        $identity = app(AuthentikLinkedIdentityService::class)->identityStatus($user);
        $email = $identity['email'];
        $settings = $this->runtimeSettings($user);
        $serverUrl = trim((string) ($settings['server_url'] ?? ''));
        $serverHost = (string) parse_url($serverUrl, PHP_URL_HOST);
        $configured = $serverHost !== '';
        $connection = $this->storedConnection($user);
        $sameServer = $connection['server_url'] !== '' && hash_equals($connection['server_url'], $serverUrl);
        $authentikConfigured = $configured
            && trim((string) ($settings['service_token'] ?? '')) !== '';
        $connected = match ($connection['auth_method']) {
            'authentik' => $authentikConfigured
                && $sameServer
                && $email !== null
                && $connection['login'] !== ''
                && hash_equals($connection['email'], $email),
            'token' => $configured && $sameServer && $connection['login'] !== '' && $connection['token'] !== '',
            default => false,
        };

        return [
            'server_configured' => $configured,
            'server_host' => $serverHost,
            'server_url' => $serverUrl,
            'connected' => $connected,
            'auth_method' => $connected ? $connection['auth_method'] : '',
            'login' => $connected ? $connection['login'] : '',
            'email' => $connected && $connection['auth_method'] === 'authentik' ? $email : '',
            'authentik_available' => $authentikConfigured && $email !== null,
            'authentik_linked' => $identity['linked'],
            'authentik_email_verified' => $identity['email_verified'],
            'authentik_email' => $email ?? '',
        ];
    }

    public function isConnected(ShdUser $user): bool
    {
        return $this->connectionSummary($user)['connected'] === true;
    }

    public function loginForMcp(ShdUser $user): ?string
    {
        if (! $this->isConnected($user)) {
            return null;
        }

        return $this->storedConnection($user)['login'];
    }

    /** @return array<string, string> */
    public function credentialsForMcp(ShdUser $user, ?Request $request = null): array
    {
        if ($request?->headers->has('X-Gitea-Token')) {
            $token = (string) $request->header('X-Gitea-Token');
            if ($token === '' || strlen($token) > 4096 || preg_match('/[\x00-\x20\x7f]/', $token)) {
                throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
            }
            $apiUrl = trim((string) ($this->runtimeSettings($user)['api_url'] ?? ''));
            if ($apiUrl === '') {
                throw new RuntimeException((string) tr('Profile_GiteaMcp_NotConfigured'));
            }
            try {
                $identity = $this->gitea->verifyMcpToken($token, $apiUrl);
            } catch (Throwable) {
                throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
            }
            $login = trim((string) ($identity['login'] ?? ''));
            if ($login === '') {
                throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
            }

            return ['auth_method' => 'token', 'login' => $login, 'token' => $token, 'server_url' => $apiUrl];
        }

        if (! $this->isConnected($user)) {
            throw new RuntimeException((string) tr('Common_Shared_711A28D6F52A'));
        }

        $connection = $this->storedConnection($user);

        return match ($connection['auth_method']) {
            'authentik' => [
                'auth_method' => 'authentik',
                'login' => $connection['login'],
                'server_url' => (string) ($this->runtimeSettings($user)['api_url'] ?? ''),
                'service_token' => (string) ($this->runtimeSettings($user)['service_token'] ?? ''),
            ],
            'token' => [
                'auth_method' => 'token',
                'login' => $connection['login'],
                'token' => $connection['token'],
                'server_url' => (string) ($this->runtimeSettings($user)['api_url'] ?? ''),
            ],
            default => throw new RuntimeException((string) tr('Common_Shared_711A28D6F52A')),
        };
    }

    public function connectAuthentik(ShdUser $user): void
    {
        $email = app(AuthentikLinkedIdentityService::class)->verifiedEmail($user);
        if ($email === null) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikIdentityRequired'));
        }

        $settings = $this->runtimeSettings($user);
        $apiUrl = trim((string) ($settings['api_url'] ?? ''));
        if ($apiUrl === ''
            || trim((string) ($settings['service_token'] ?? '')) === '') {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_NotConfigured'));
        }

        try {
            $matches = $this->gitea->findUsersByEmail(
                $email,
                $apiUrl,
                (string) ($settings['service_token'] ?? ''),
            );
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikFailed'));
        }

        if ($matches === []) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikUserMissing'));
        }
        if (count($matches) !== 1) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikAmbiguous'));
        }

        $giteaUser = $matches[0];
        $login = trim((string) ($giteaUser['login'] ?? ''));
        if ($login === ''
            || ($giteaUser['active'] ?? false) !== true
            || ($giteaUser['prohibit_login'] ?? false) === true) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikFailed'));
        }

        try {
            $sudoUser = $this->gitea->verifySudoUser($login, $apiUrl, (string) ($settings['service_token'] ?? ''));
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikFailed'));
        }

        $sudoEmail = trim(mb_strtolower((string) ($sudoUser['email'] ?? '')));
        if (trim((string) ($sudoUser['login'] ?? '')) !== $login
            || ($sudoEmail !== '' && $sudoEmail !== $email)) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_AuthentikFailed'));
        }

        $this->saveConnection($user, [
            'auth_method' => 'authentik',
            'email' => $email,
            'login' => $login,
        ]);
    }

    public function connectToken(ShdUser $user, string $token): void
    {
        $token = trim($token);
        if ($token === '') {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
        }

        $apiUrl = trim((string) ($this->runtimeSettings($user)['api_url'] ?? ''));
        if ($apiUrl === '') {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_NotConfigured'));
        }

        try {
            $identity = $this->gitea->verifyMcpToken($token, $apiUrl);
        } catch (Throwable) {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
        }

        $login = trim((string) ($identity['login'] ?? ''));
        if ($login === '') {
            throw new RuntimeException((string) tr('Profile_GiteaMcp_InvalidCredentials'));
        }

        $this->saveConnection($user, [
            'auth_method' => 'token',
            'login' => $login,
            'token_enc' => Crypt::encryptString($token),
        ]);
    }

    public function disconnect(ShdUser $user): void
    {
        $this->userConnections->forget($user, self::SETTINGS_KEY);
    }

    /** @param array<string, mixed> $connection */
    private function saveConnection(ShdUser $user, array $connection): void
    {
        $connection['server_url'] = (string) ($this->runtimeSettings($user)['server_url'] ?? '');
        $this->userConnections->put($user, self::SETTINGS_KEY, $connection);
    }

    /** @return array{auth_method:string,email:string,login:string,token:string,server_url:string} */
    private function storedConnection(ShdUser $user): array
    {
        $stored = $this->userConnections->get($user, self::SETTINGS_KEY);
        $token = $this->decrypt((string) ($stored['token_enc'] ?? ''));
        $authMethod = trim((string) ($stored['auth_method'] ?? ''));
        $serverUrl = rtrim(trim((string) ($stored['server_url'] ?? '')), '/');
        if ($serverUrl === '' && $this->userConnections->currentOrganizationId($user) <= 1) {
            $serverUrl = rtrim(trim((string) ($this->runtimeSettings($user)['server_url'] ?? '')), '/');
        }

        return [
            'auth_method' => in_array($authMethod, ['authentik', 'token'], true) ? $authMethod : '',
            'email' => trim(mb_strtolower((string) ($stored['email'] ?? ''))),
            'login' => trim((string) ($stored['login'] ?? '')),
            'token' => $token,
            'server_url' => $serverUrl,
        ];
    }

    private function decrypt(string $encrypted): string
    {
        $encrypted = trim($encrypted);
        if ($encrypted === '') {
            return '';
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (Throwable) {
            return '';
        }
    }

    /** @return array<string, mixed> */
    private function runtimeSettings(ShdUser $user): array
    {
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());

        return $organization ? $this->externalApps->runtime($organization, 'gitea') : [];
    }
}
