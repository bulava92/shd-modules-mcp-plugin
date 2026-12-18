<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Api\McpOauthToken;
use Illuminate\Support\Facades\DB;

/** Read-only validation for the isolated fixture-only transport. */
final class PreviewFixtureSmokeRuntime
{
    private const MANIFEST = '/run/preview-ingress/mcp-fixture-smoke.json';
    private const NAME = 'mcp904-synthetic';

    public static function load(): ?array
    {
        if (config('app.env') !== 'preview' || getenv('SHD_PREVIEW_ISOLATED') !== '1'
            || config('app.url') !== 'https://mcp904-synthetic.preview.shd.guru') {
            return null;
        }
        $generation = getenv('SHD_PREVIEW_HEADLESS_GENERATION');
        clearstatcache(true);
        if (! is_string($generation) || preg_match('/\A[a-f0-9]{32}\z/D', $generation) !== 1
            || ! self::manifestPathTrusted(@lstat('/run'), @lstat(dirname(self::MANIFEST)), @lstat(self::MANIFEST))) {
            return null;
        }
        $raw = @file_get_contents(self::MANIFEST, false, null, 0, 1025);
        if (! is_string($raw) || strlen($raw) > 1024) {
            return null;
        }
        $fixture = json_decode($raw, true, 8);
        if (! is_array($fixture) || ($fixture['generation'] ?? null) !== $generation) {
            return null;
        }
        $policy = PreviewFixtureSmokePolicy::fromTrustedFixture($fixture);
        return $policy === null ? null : [$policy, $fixture];
    }

    public static function manifestPathTrusted(array|false $run, array|false $ingress, array|false $file): bool
    {
        return $run !== false && $run['uid'] === 0 && ($run['mode'] & 0170022) === 0040000
            && $ingress !== false && $ingress['uid'] === 0 && ($ingress['mode'] & 0170002) === 0040000
            && ($ingress['mode'] & 01000) !== 0
            && $file !== false && $file['uid'] === 0 && ($file['mode'] & 0170022) === 0100000;
    }

    public static function safeDatabaseConfig(array $fixture, array $mysql): bool
    {
        $generation = $fixture['generation'] ?? null;
        if (($fixture['name'] ?? null) !== self::NAME
            || ! is_string($generation) || preg_match('/\A[a-f0-9]{32}\z/D', $generation) !== 1) {
            return false;
        }
        $suffix = self::NAME.'-'.$generation;
        return ($mysql['driver'] ?? null) === 'mysql' && empty($mysql['url'])
            && ($mysql['host'] ?? null) === 'localhost' && ($mysql['database'] ?? null) === 'preview'
            && ($mysql['username'] ?? null) === 'preview_owner'
            && ! isset($mysql['read']) && ! isset($mysql['write'])
            && ($mysql['unix_socket'] ?? null) === '/var/lib/mysql/'.$suffix.'/mysql.sock';
    }

    private static function isPrivateUnixSocket(string $path, int $uid): bool
    {
        $directory = @lstat(dirname($path));
        $socket = @lstat($path);
        return $uid >= 20001 && $uid < 30000 && $directory !== false && $socket !== false
            && $directory['uid'] === $uid && ($directory['mode'] & 0170000) === 0040000
            && ($directory['mode'] & 0077) === 0 && $socket['uid'] === $uid
            && ($socket['mode'] & 0170000) === 0140000;
    }

    public static function lease(string $given, PreviewFixtureSmokePolicy $policy, array $fixture): ?McpOauthToken
    {
        if (config('database.default') !== 'mysql' || ! function_exists('posix_geteuid')) {
            return null;
        }
        $mysql = DB::connection('mysql');
        $mysqlConfig = $mysql->getConfig();
        $uid = posix_geteuid();
        if (! self::safeDatabaseConfig($fixture, $mysqlConfig)
            || ! self::isPrivateUnixSocket($mysqlConfig['unix_socket'], $uid)
            || ! McpOauthToken::tableAvailable()) {
            return null;
        }
        $token = McpOauthToken::query()->with('user')
            ->where('access_token_hash', hash('sha256', $given))
            ->where('client_id', $policy->clientId())
            ->where('resource', $policy->resource())
            ->whereNull('revoked_at')
            ->first();
        if (! $token || ! $token->user || ! $policy->matchesLease($given, [
            'access_token_hash' => $token->access_token_hash,
            'expires_at' => $token->access_token_expires_at?->getTimestamp(),
            'client_id' => $token->client_id,
            'resource' => $token->resource,
            'scope' => $token->scope,
            'revoked_at' => $token->revoked_at,
            'refresh_token_hash' => $token->refresh_token_hash,
            'actor_id' => (int) $token->user_id,
            'organization_id' => (int) $token->organization_id,
        ], now()->getTimestamp(), true)) {
            return null;
        }

        $org = $mysql->table('organizations')->where('id', $fixture['organization_id'])
            ->first(['id', 'code', 'type', 'status', 'owner_user_id', 'settings']);
        $project = $mysql->table('project_repos')->where('id', $fixture['project_id'])
            ->first(['id', 'organization_id', 'project_code', 'repo_uuid', 'project_env', 'owner_user_id', 'archived_at']);
        if (! $org || ! $project) {
            return null;
        }
        $tag = 'preview-mcp-smoke-'.$fixture['generation'];
        $publicActor = substr(hash('sha256', 'preview-mcp-smoke:user:'.$fixture['generation']), 0, 32);
        $repo = substr(hash('sha256', 'preview-mcp-smoke:project:'.$fixture['generation']), 0, 32);
        $memberPublicId = substr(hash('sha256', 'preview-mcp-smoke:member:'.$fixture['generation']), 0, 32);
        $membership = $mysql->table('organization_users')->where('organization_id', $fixture['organization_id'])
            ->where('user_id', $fixture['actor_id'])->first(['public_id','role','permissions']);
        $projectViewer = $mysql->table('project_user')->where('project_id', $fixture['project_id'])
            ->where('user_id', $fixture['actor_id'])->where('role', 'viewer')->exists();
        $actor = $token->user;
        $settings = json_decode((string) $org->settings, true, 8);
        $permissions = $membership ? json_decode((string) $membership->permissions, true, 8) : null;
        $modules = $settings['available_modules'] ?? null;
        $operations = $permissions['capabilities']['operations'] ?? null;
        if (is_array($modules)) {
            sort($modules);
        }
        if (is_array($operations)) {
            sort($operations);
        }
        if ($org->code !== $tag || $org->type !== 'external' || $org->status !== 'active' || $org->owner_user_id !== null
            || ($settings['preview_fixture_smoke_generation'] ?? null) !== $fixture['generation']
            || $modules !== ['api','mcp','projects']
            || ! $membership || $membership->public_id !== $memberPublicId || $membership->role !== 'member'
            || ! is_array($permissions) || ! is_array($permissions['capabilities'] ?? null) || count($permissions) !== 1
            || count($permissions['capabilities'] ?? []) !== 1
            || $operations !== ['api.read','mcp.read','projects-core.read']
            || $mysql->table('organization_users')->where('user_id', $fixture['actor_id'])->select('id')->limit(2)->get()->count() !== 1
            || $actor->email !== null || $actor->corp_email !== null || $actor->oidc_subject !== null || $actor->telegram_user_id !== null
            || $mysql->table('passkeys')->where('user_id', $fixture['actor_id'])->exists()) {
            return null;
        }
        $observed = [
            'name' => $fixture['name'], 'generation' => $fixture['generation'], 'organization_id' => (int) $org->id,
            'actor_id' => (int) $actor->id, 'project_id' => (int) $project->id, 'project_code' => $project->project_code,
            'project_organization_id' => (int) $project->organization_id,
            'project_code_match_count' => $mysql->table('project_repos')->where('project_code', $fixture['project_code'])->select('id')->limit(2)->get()->count(),
            'actor_fixture_origin_verified' => $actor->username === $tag && $actor->public_id === $publicActor,
            'project_fixture_origin_verified' => $project->repo_uuid === $repo && $project->project_env === 'dev' && $project->owner_user_id === null
                && $project->archived_at === null && $projectViewer
                && $mysql->table('project_user')->where('user_id', $fixture['actor_id'])->select('id')->limit(2)->get()->count() === 1,
        ];
        return $policy->matchesPrivateRows($observed) ? $token : null;
    }
}
