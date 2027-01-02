<?php

declare(strict_types=1);

namespace Tests\ModuleMcp;

use App\Mcp\GoMcpInternalClient;
use App\Http\Controllers\Mcp\McpAccessController;
use App\Models\Api\McpOauthToken;
use App\Models\Organizations\Organization;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\AccessTokenLifecycleAdapter;
use App\Services\Audit\SystemActivityLogService;
use App\Services\Mcp\McpApiAccessBootstrapService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

require_once __DIR__.'/../backend/host/Services/Mcp/McpVisibleModulesReader.php';
require_once __DIR__.'/../backend/host/Services/Mcp/McpApiAccessBootstrapService.php';
require_once __DIR__.'/../backend/host/Http/Controllers/Mcp/McpAccessController.php';

final class McpAccessP1Test extends TestCase
{
    private ShdUser $actor;

    protected function setUp(): void
    {
        parent::setUp();
        // Never rely on a host-installed copy of the package or a real system DB.
        foreach ([McpApiAccessBootstrapService::class, McpAccessController::class] as $class) {
            $this->assertStringStartsWith(realpath(__DIR__.'/../backend').'/', (new \ReflectionClass($class))->getFileName());
        }
        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql');
        $db = DB::connection('mysql');
        $this->assertSame('sqlite', $db->getDriverName());
        $this->assertSame(':memory:', $db->getDatabaseName());
        $db->getPdo()->sqliteCreateFunction('SHA2', static fn (string $s, int $size): string => hash('sha'.$size, $s));
        $db->getPdo()->sqliteCreateFunction('CONCAT', static fn (...$parts): string => implode('', $parts));
        $db->statement('CREATE TABLE system_data_oauth_tokens (user_id INTEGER, organization_id INTEGER, client_id TEXT, resource TEXT, last_used_at TEXT, revoked_at TEXT, access_token_expires_at TEXT, refresh_token_expires_at TEXT)');
        $this->actor = (new ShdUser())->forceFill(['id' => 11, 'username' => 'fixture']);
        $bootstrap = app(McpApiAccessBootstrapService::class);
        $this->app->instance(McpApiAccessBootstrapService::class, $bootstrap);
        $org = (new Organization())->forceFill(['id' => 7]);
        $this->app->instance(CurrentOrganizationResolver::class, new class($org) {
            public function __construct(private Organization $org) {}
            public function currentOrganization(...$args): Organization { return $this->org; }
        });
        $this->app->instance(OrganizationModuleAccess::class, new class {
            public function isEnabled(...$args): bool { return true; }
        });
        $this->app->instance(AccessDecisionService::class, new class { public function allows(...$args): bool { return true; } });
    }

    private function row(int $actor, int $org, string $resource): void
    {
        DB::connection('mysql')->table('system_data_oauth_tokens')->insert([
            'user_id' => $actor, 'organization_id' => $org, 'client_id' => 'Client', 'resource' => $resource,
            'access_token_expires_at' => '2099-01-01', 'last_used_at' => '2026-01-01',
        ]);
    }

    private function request(string $method, array $body = []): Request
    {
        $request = Request::create('/fixture', $method, $body);
        $request->setUserResolver(fn () => $this->actor);
        return $request;
    }

    public function test_projection_groups_before_pagination_and_filters_actor_and_org(): void
    {
        for ($i = 0; $i < 21; $i++) $this->row(11, 7, "https://a.test/mcp/$i");
        $this->row(11, 7, 'https://a.test/mcp/1');
        $this->row(11, 8, 'https://a.test/foreign-org');
        $this->row(12, 7, 'https://a.test/foreign-user');
        $projection = app(McpApiAccessBootstrapService::class);
        $a = $projection->oauthPage(11, 7, 1);
        $b = $projection->oauthPage(11, 7, 2);
        $this->assertTrue($a['oauth_has_more']);
        $this->assertFalse($b['oauth_has_more']);
        $this->assertCount(20, $a['oauth_connections']);
        $this->assertCount(1, $b['oauth_connections']);
        $items = array_merge($a['oauth_connections'], $b['oauth_connections']);
        $this->assertCount(21, array_unique(array_column($items, 'key')));
        foreach ($items as $item) $this->assertStringStartsWith('a.test/mcp/', $item['resource']);
    }

    public function test_scoped_key_drives_revoke_and_zero_is_a_conflict(): void
    {
        $resource = 'https://a.test/mcp/Case';
        $this->row(11, 7, $resource);
        $this->row(11, 8, 'https://a.test/private');
        $adapter = new class {
            public array $calls = [];
            public int $count = 1;
            public function revokeOauthConnection($user, $organization, string $clientId, string $resource, $request): array {
                $this->calls[] = [$user->getKey(), $organization->getKey(), $clientId, $resource];
                return ['client_id' => $clientId, 'resource' => $resource, 'revoked_tokens' => $this->count, 'consumed_codes' => 0];
            }
        };
        $this->app->instance(AccessTokenLifecycleAdapter::class, $adapter);
        $log = Mockery::mock(SystemActivityLogService::class);
        $log->shouldReceive('log')->once()->with('mcp_oauth_connection.revoke', Mockery::on(static fn (array $payload): bool => ($payload['organization_id'] ?? null) === 7 && ($payload['meta']['source'] ?? null) === 'mcp_access' && ($payload['meta']['token_count'] ?? null) === 1 && ($payload['meta']['consumed_codes'] ?? null) === 0))->andReturn(true);
        $this->app->instance(SystemActivityLogService::class, $log);
        $ctrl = app(McpAccessController::class);
        $key = McpOauthToken::connectionKey('Client', $resource);
        $req = $this->request('DELETE', ['client_id' => 'ignored', 'resource' => 'ignored']);
        $actual = $ctrl->revokeOauthConnection($req, $key);
        $this->assertSame($key, $actual->getData(true)['key']);
        $this->assertSame([11, 7, 'Client', $resource], $adapter->calls[0]);
        $adapter->count = 0;
        $this->assertSame(409, $ctrl->revokeOauthConnection($req, $key)->getStatusCode());
        try {
            $ctrl->revokeOauthConnection($req, McpOauthToken::connectionKey('Client', 'https://a.test/private'));
            $this->fail('unowned connection was resolved');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
        $this->assertCount(2, $adapter->calls);
    }

    public function test_issue_replay_never_rediscloses_a_secret_and_is_not_logged_as_a_new_issue(): void
    {
        $adapter = new class {
            public bool $replayed = false;
            public array $keys = [];
            public function issueToken($user, $organization, $tokenType, $name, $scopes, $idempotencyKey, $request): array {
                $this->keys[] = $idempotencyKey;
                return ['result' => ['replayed' => $this->replayed, 'plain_secret' => 'fixture-only', 'token' => ['token_id' => 'tok_mcp_7', 'token_type' => 'mcp']]];
            }
        };
        $this->app->instance(AccessTokenLifecycleAdapter::class, $adapter);
        $log = Mockery::mock(SystemActivityLogService::class);
        $log->shouldReceive('log')->once()->with('mcp_token.create', Mockery::on(static fn (array $payload): bool => ($payload['organization_id'] ?? null) === 7 && ($payload['meta']['source'] ?? null) === 'mcp_access' && ($payload['meta']['token_id'] ?? null) === 'tok_mcp_7'))->andReturn(true);
        $this->app->instance(SystemActivityLogService::class, $log);
        $ctrl = app(McpAccessController::class);
        $req = $this->request('POST', ['name' => 'fixture', 'idempotency_key' => 'attempt-1']);
        $first = $ctrl->createToken($req);
        $this->assertTrue($first->headers->hasCacheControlDirective('no-store'));
        $firstData = $first->getData(true);
        $this->assertSame('fixture-only', $firstData['token']);
        $this->assertSame('issued', $firstData['outcome']);
        $this->assertSame([
            'status' => 'issued',
            'idempotency_key' => 'attempt-1',
            'token_id' => 'tok_mcp_7',
            'replayed' => false,
        ], $firstData['receipt']);
        $adapter->replayed = true;
        $repeat = $ctrl->createToken($req);
        $this->assertTrue($repeat->headers->hasCacheControlDirective('no-store'));
        $repeatData = $repeat->getData(true);
        $this->assertNull($repeatData['token']);
        $this->assertTrue($repeatData['replayed']);
        $this->assertSame('replayed', $repeatData['outcome']);
        $this->assertSame([
            'status' => 'replayed',
            'idempotency_key' => 'attempt-1',
            'token_id' => 'tok_mcp_7',
            'replayed' => true,
        ], $repeatData['receipt']);
        $this->assertSame(['attempt-1', 'attempt-1'], $adapter->keys);
    }

    public function test_internal_diagnostic_accepts_only_an_exact_active_mcp_token(): void
    {
        $adapter = new class {
            public string $type = 'mcp';
            public function tokenUsage($user, $organization, $tokenId, $request): array {
                return ['token' => ['token_id' => 'tok_mcp_8', 'token_type' => $this->type, 'organization_id' => 7, 'status' => 'active']];
            }
        };
        $this->app->instance(AccessTokenLifecycleAdapter::class, $adapter);
        $goMcp = new GoMcpInternalClient();
        $ctrl = app(McpAccessController::class);
        $req = $this->request('POST', ['token_id' => 'tok_mcp_8', 'action' => 'ping']);
        $response = $ctrl->diagnostics($req, $goMcp);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $data = $response->getData(true);
        $this->assertSame('internal_catalog_ok', $data['status']);
        $this->assertFalse($data['checks_tool_invocation']);
        $this->assertFalse($data['checks_external_ingress']);
        $adapter->type = 'api';
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $ctrl->diagnostics($req, $goMcp);
    }
}
