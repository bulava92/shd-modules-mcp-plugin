<?php

declare(strict_types=1);

namespace App\Services\Mcp;

/**
 * Contract for the separate #904 synthetic fixture probe, not registered in the current server.
 * Every value passed as a trusted fixture or observed DB binding must come from the preview
 * authority/actual database, never from the HTTP request or bearer claims.
 */
final class PreviewFixtureSmokePolicy
{
    public const PREFIX = 'mcpps_';
    public const SCOPE = 'mcp shd_mcp_read';
    public const CLIENT = 'shd-dev-preview-smoke:';
    public const LEASE_SECONDS = 120;

    private const HOST = 'mcp904-synthetic.preview.shd.guru';
    private const PATH = '/mcp';
    private const ROOT_ROUTE = 'mcp.endpoint';
    private const MAX_REQUEST = 2048;

    private function __construct(private readonly array $fixture) {}

    public static function fromTrustedFixture(array $fixture): ?self
    {
        $keys = array_keys($fixture);
        sort($keys);
        if ($keys !== ['actor_id', 'generation', 'name', 'notes_space_id', 'organization_id', 'project_code', 'project_id']
            || $fixture['name'] !== 'mcp904-synthetic'
            || ! is_string($fixture['generation']) || preg_match('/\A[a-f0-9]{32}\z/D', $fixture['generation']) !== 1
            || $fixture['project_code'] !== 'mcp904-smoke-'.$fixture['generation']
            || ! is_int($fixture['organization_id']) || $fixture['organization_id'] <= 1
            || ! is_int($fixture['actor_id']) || $fixture['actor_id'] <= 1
            || ! is_int($fixture['project_id']) || $fixture['project_id'] <= 0
            || ! is_int($fixture['notes_space_id']) || $fixture['notes_space_id'] <= 0) {
            return null;
        }
        ksort($fixture);

        return new self($fixture);
    }

    public function resource(): string
    {
        return 'https://'.self::HOST.self::PATH;
    }

    public function clientId(): string
    {
        return self::CLIENT.$this->fixture['generation'].':'.hash('sha256', json_encode($this->fixture, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $observed Values independently resolved from private DB before dispatch. */
    public function matchesPrivateRows(array $observed): bool
    {
        $proof = $this->fixture + [
            'project_organization_id' => $this->fixture['organization_id'],
            'notes_space_organization_id' => $this->fixture['organization_id'],
            'notes_space_project_code' => $this->fixture['project_code'],
            'project_code_match_count' => 1,
            'notes_space_code_match_count' => 1,
            'actor_fixture_origin_verified' => true,
            'project_fixture_origin_verified' => true,
            'notes_fixture_origin_verified' => true,
            'notes_registration_verified' => true,
        ];
        ksort($proof);
        ksort($observed);

        return $observed === $proof;
    }

    public function matchesLease(string $bearer, array $row, int $now, bool $rootStateActive): bool
    {
        if (! $rootStateActive || preg_match('/\Amcpps_[A-Za-z0-9_-]{43}\z/D', $bearer) !== 1) {
            return false;
        }
        $hash = $row['access_token_hash'] ?? null;
        $expires = $row['expires_at'] ?? null;
        return is_string($hash) && hash_equals($hash, hash('sha256', $bearer))
            && ($row['resource'] ?? null) === $this->resource()
            && ($row['client_id'] ?? null) === $this->clientId()
            && ($row['scope'] ?? null) === self::SCOPE
            && ($row['actor_id'] ?? null) === $this->fixture['actor_id']
            && ($row['organization_id'] ?? null) === $this->fixture['organization_id']
            && array_key_exists('revoked_at', $row) && $row['revoked_at'] === null
            && array_key_exists('refresh_token_hash', $row) && $row['refresh_token_hash'] === null
            && is_int($expires) && $expires > $now && $expires - $now <= self::LEASE_SECONDS;
    }

    public function permits(string $body, string $origin, string $path, string $method, string $route,
        string $query, ?string $organizationHeader, string $environment, string $generation, bool $isolated): bool
    {
        if ($environment !== 'preview' || ! $isolated || $generation !== $this->fixture['generation']
            || $origin !== 'https://'.self::HOST || $path !== self::PATH || $method !== 'POST'
            || $route !== self::ROOT_ROUTE || $query !== '' || $organizationHeader !== null
            || strlen($body) > self::MAX_REQUEST) {
            return false;
        }
        try {
            $payload = json_decode($body, false, 12, JSON_THROW_ON_ERROR);
            // Only compact JSON from the dedicated CLI is supported. The round trip rejects
            // duplicate JSON keys, alternative encodings, batches and parser ambiguities.
            if (! $payload instanceof \stdClass
                || json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== $body
                || ($payload->jsonrpc ?? null) !== '2.0') {
                return false;
            }
        } catch (\JsonException) {
            return false;
        }
        $verb = $payload->method ?? null;
        if ($verb === 'notifications/initialized') {
            return self::keys($payload, ['jsonrpc', 'method']);
        }
        if (! self::keys($payload, ['id', 'jsonrpc', 'method', 'params'])
            || ! is_int($payload->id) || $payload->id < 1 || $payload->id > 32
            || ! $payload->params instanceof \stdClass) {
            return false;
        }
        if ($verb === 'initialize') {
            return self::keys($payload->params, ['capabilities', 'clientInfo', 'protocolVersion'])
                && $payload->params->protocolVersion === '2025-11-25'
                && $payload->params->capabilities instanceof \stdClass
                && self::keys($payload->params->capabilities, [])
                && $payload->params->clientInfo instanceof \stdClass
                && self::keys($payload->params->clientInfo, ['name', 'version'])
                && $payload->params->clientInfo->name === 'shd-preview-fixture-smoke'
                && $payload->params->clientInfo->version === '1';
        }
        if ($verb !== 'tools/call' || ! self::keys($payload->params, ['arguments', 'name'])
            || ! $payload->params->arguments instanceof \stdClass) {
            return false;
        }
        $args = $payload->params->arguments;
        if (($args->project_code ?? null) !== $this->fixture['project_code']) {
            return false;
        }

        return match ($payload->params->name) {
            'shd_get_project' => self::keys($args, ['project_code']),
            'shd_list_note_quick_notes' => self::keys($args, ['module', 'project_code'])
                && $args->module === 'notes',
            default => false,
        };
    }

    private static function keys(\stdClass $object, array $expected): bool
    {
        $actual = array_keys(get_object_vars($object));
        sort($actual);
        return $actual === $expected;
    }
}
