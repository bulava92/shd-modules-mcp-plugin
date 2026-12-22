<?php

declare(strict_types=1);

namespace {
    require '/var/www/admin/vendor/autoload.php';
}

namespace App\Http\Controllers {
    class Controller {}
}

namespace App\Models\Users {
    class ShdUser {
        public int $id = 1;
        public string $username = 'tester';
        public bool $accountAllowed = true;
        public array $capabilityCalls = [];

        public function getKey(): int { return $this->id; }
        public function accountAccessAllowed(): bool { return $this->accountAllowed; }
        public function organizationMemberships(): object {
            return new class {
                public function with(string $rel): self { return $this; }
                public function get(): object { return collect(); }
            };
        }
        public function hasOrganizationCapability(string $operation, mixed $org, mixed $subject = null, array $context = []): bool {
            $this->capabilityCalls[] = [$operation, $context];
            return true;
        }
    }
}

namespace App\Models\Organizations {
    class Organization {
        public int $id = 7;
        public bool $protectedSystem = false;
        public function getKey(): int { return $this->id; }
        public function isProtectedSystemOrganization(): bool { return $this->protectedSystem; }
    }
}

namespace App\Models\Agents {
    class ProjectControllerModel {}
}

namespace App\Models\Projects {
    class ProjectRepo {
        public int $id = 10;
        public string $project_code = 'PRJ-1';
        public function getKey(): int { return $this->id; }
    }
}

namespace App\Models\Api {
    class McpAccessToken {}
    class McpOauthToken {}
}

namespace App\Mcp\Catalog {
    class OrganizationMcpAccess {
        public static function catalogModule(string $module): ?string { return $module === 'tasks' ? 'tasks' : null; }
    }
    class NativeCatalog {
        public function toolsForAccessibleModules(\Illuminate\Http\Request $request): array { return []; }
        public function resourcesForRequest(\Illuminate\Http\Request $request): array { return []; }
        public function promptsForRequest(\Illuminate\Http\Request $request): array { return []; }
    }
    class NativeCatalogPrompt { public function name(): string { return ''; } }
    class NativeCatalogResource { public function uri(): string { return ''; } }
    class NativeCatalogResourceTemplate extends NativeCatalogResource {}
}

namespace App\Services\Access {
    class AccessDecisionService {
        /** @var list<array{operation: string, context: array<string, mixed>}> */
        public array $calls = [];
        public bool $allowAll = true;
        public bool $throwOnMcpTransport = true;

        public function allows(mixed $actor, string $operation, mixed $subject = null, array $context = []): bool {
            $this->calls[] = ['operation' => $operation, 'context' => $context];
            if ($this->throwOnMcpTransport && ($context['transport'] ?? null) === 'mcp') {
                throw new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]: caller policy rejected request', 403);
            }
            return $this->allowAll;
        }

        public function projectOwnerDecision(mixed $actor, mixed $project, array $ownerOperation, array $context = []): ?array {
            $this->calls[] = ['operation' => 'project_owner', 'context' => $context];
            if ($this->throwOnMcpTransport && ($context['transport'] ?? null) === 'mcp') {
                throw new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]: caller policy rejected request', 403);
            }
            return ['reason_code' => 'project_owner'];
        }
    }

    class CapabilityRegistry {
        public function canonicalModule(string $module): string { return $module; }
        public function isKnownOperation(string $operation): bool { return true; }
    }

    class AccessTokenLifecycleAdapter {
        public ?\Throwable $nextListException = null;
        /** @var list<array<string, mixed>> */
        public array $nextTokens = [];
        public int $listCalls = 0;

        public function listTokens(mixed $user, mixed $organization, ?string $tokenType = null, mixed $request = null): array {
            $this->listCalls++;
            if ($this->nextListException !== null) {
                throw $this->nextListException;
            }
            return ['tokens' => $this->nextTokens];
        }
    }

    class ProjectEditMcpAccessService {}
}

namespace App\Services\Organizations {
    use App\Models\Organizations\Organization;
    class CurrentOrganizationResolver {
        public ?Organization $organization;
        public function __construct() { $this->organization = new Organization(); }
        public function currentOrganization(mixed $user, mixed $request = null): ?Organization { return $this->organization; }
        public function organizationById(int $id): ?Organization { return $this->organization; }
        public function userCanAccessProject(mixed $user, mixed $project): bool { return false; }
    }

    class OrganizationModuleAccess {
        /** @var array<string, bool> */
        public array $enabled = ['mcp' => true, 'tasks' => true];
        public function isEnabled(mixed $organization, string $module): bool {
            return $this->enabled[$module] ?? true;
        }
        public static function forgetCache(): void {}
    }
}

namespace App\Services\Audit {
    class SystemActivityLogService {
        public function log(string $event, array $payload = []): void {}
    }
}

namespace App\Services\Media {
    class McpLogoDownloadService {}
}

namespace App\Services\Mcp {
    class McpApiAccessBootstrapService {
        public function forMcpAccess(mixed $request, mixed $user, ?array $payload = null, ?array $catalogError = null): array {
            return ['initial' => $payload, 'catalog_error' => $catalogError];
        }
    }
    class McpBatchAccessService {}
}

namespace App\Support {
    class MailStyler {
        public static function brandName(array $ctx = []): string { return 'SHD Test'; }
    }
}

namespace App\Services\AirBase { class AirBaseAccessService {} }
namespace App\Services\Crm { class CrmAccessService {} }
namespace App\Services\Discussions { class DiscussionAccessService {} }
namespace App\Services\Files { class FilesAccessService {} }
namespace App\Services\Finance { class FinanceAccessService {} }
namespace App\Services\Inventory { class InventoryAccessService {} }
namespace App\Services\Notes { class NoteAccessService {} }
namespace App\Services\Proposals { class ProposalAccessService {} }
namespace App\Services\Scheduling { class SchedulingAccessService {} }
namespace App\Services\Services { class ServicesAccessService {} }

namespace App\Http\Controllers\Api {
    class McpHttpController {
        public int $allowedModulesCalls = 0;
        public ?\Throwable $nextAllowedModulesException = null;
        /** @var list<string> */
        public array $nextAllowedModules = ['tasks'];
        public ?bool $sawWebCatalogContext = null;
        public function allowedModulesForUser(\App\Models\Users\ShdUser $user): array {
            $this->allowedModulesCalls++;
            $this->sawWebCatalogContext = \request()->attributes->get('mcp_web_catalog_context');
            if ($this->nextAllowedModulesException !== null) {
                throw $this->nextAllowedModulesException;
            }
            return $this->nextAllowedModules;
        }
    }
}

namespace {
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;

    $GLOBALS['__shd_container'] = [];
    $GLOBALS['__shd_reported'] = [];

    class MiniContainer {
        public function bound(string $abstract): bool {
            return array_key_exists($abstract, $GLOBALS['__shd_container']);
        }
        public function instance(string $abstract, mixed $instance): mixed {
            $GLOBALS['__shd_container'][$abstract] = $instance;
            return $instance;
        }
        public function make(string $abstract): mixed {
            if (! array_key_exists($abstract, $GLOBALS['__shd_container'])) {
                $GLOBALS['__shd_container'][$abstract] = new $abstract();
            }
            return $GLOBALS['__shd_container'][$abstract];
        }
    }

    function app(?string $abstract = null): mixed {
        static $container = null;
        $container ??= new MiniContainer();
        return $abstract === null ? $container : $container->make($abstract);
    }

    function request(): Request {
        return app('request');
    }

    function report(\Throwable $e): void {
        $GLOBALS['__shd_reported'][] = $e;
    }

    function tr(string $key): string {
        return $key;
    }

    function config(string $key, mixed $default = null): mixed {
        return $default;
    }

    function route(string $name, array $params = []): string {
        return '/'.$name;
    }

    function abort_unless(bool $condition, int $code, string $message = ''): void {
        if (! $condition) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException($code, $message);
        }
    }

    function abort_if(bool $condition, int $code, string $message = ''): void {
        if ($condition) {
            throw new \Symfony\Component\HttpKernel\Exception\HttpException($code, $message);
        }
    }

    function response(): object {
        return new class {
            public function json(array $data, int $status = 200): JsonResponse {
                return new JsonResponse($data, $status);
            }
            public function view(string $view, array $data = [], int $status = 200): Response {
                return new Response(json_encode(['view' => $view, 'data' => $data], JSON_THROW_ON_ERROR), $status);
            }
        };
    }

    require __DIR__.'/../backend/host/Http/Controllers/Api/McpHttpAccessAuthorization.php';
    require __DIR__.'/../backend/host/Http/Controllers/Api/McpTasksAndDocumentsExecutionOperations.php';
    require __DIR__.'/../backend/host/Http/Controllers/Api/McpDomainExecutionAccessOperations.php';
    require __DIR__.'/../backend/host/Services/Mcp/McpVisibleModulesReader.php';
    require __DIR__.'/../backend/host/Http/Controllers/Mcp/McpAccessController.php';

    function assertTrue(bool $cond, string $message): void {
        if (! $cond) {
            throw new RuntimeException('Assertion failed: '.$message);
        }
    }

    function assertSame(mixed $expected, mixed $actual, string $message): void {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                'Assertion failed (%s): expected %s, got %s',
                $message,
                var_export($expected, true),
                var_export($actual, true),
            ));
        }
    }

    // --- 1. LIVE-03: McpHttpAccessAuthorization uses transport='web' in mcp_web_catalog_context ---
    $authHarness = new class {
        use \App\Http\Controllers\Api\McpHttpAccessAuthorization;
        use \App\Http\Controllers\Api\McpTasksAndDocumentsExecutionOperations;
        use \App\Http\Controllers\Api\McpDomainExecutionAccessOperations;
        private ?string $validatedOauthScope = null;
        private ?\App\Models\Users\ShdUser $validatedMcpUser = null;

        public function checkRead(\App\Models\Users\ShdUser $user, string $module = '', string $access = 'read'): bool {
            return $this->userCanReadMcp($user, $module, $access);
        }
        public function checkFeature(\App\Models\Users\ShdUser $user, string $feature): bool {
            return $this->userCanReadMcpFeature($user, $feature);
        }
        public function checkProject(\App\Models\Users\ShdUser $user, \App\Models\Projects\ProjectRepo $project): bool {
            return $this->userCanAccessProject($user, $project);
        }
    };

    $access = new \App\Services\Access\AccessDecisionService();
    $orgAccess = new \App\Services\Organizations\OrganizationModuleAccess();
    app()->instance(\App\Services\Access\AccessDecisionService::class, $access);
    app()->instance(\App\Services\Organizations\OrganizationModuleAccess::class, $orgAccess);
    app()->instance(\App\Services\Organizations\CurrentOrganizationResolver::class, new \App\Services\Organizations\CurrentOrganizationResolver());
    app()->instance(\App\Services\Access\CapabilityRegistry::class, new \App\Services\Access\CapabilityRegistry());

    $user = new \App\Models\Users\ShdUser();

    // 1a. Web catalog context -> uses 'web' transport and transport_authenticated=false (never 'mcp')
    $webReq = Request::create('/mcp/access', 'GET');
    $webReq->attributes->set('mcp_web_catalog_context', true);
    app()->instance('request', $webReq);

    assertTrue($authHarness->checkRead($user, ''), 'root mcp.read must succeed in web catalog context');
    assertTrue($authHarness->checkRead($user, 'tasks'), 'canonical module tasks must succeed in web catalog context');
    assertTrue($authHarness->checkRead($user, 'organizations'), 'organizations must succeed in web catalog context');
    assertTrue($authHarness->checkRead($user, 'search'), 'generic module search must succeed in web catalog context');
    assertTrue($authHarness->checkFeature($user, 'dashboards'), 'feature check must succeed in web catalog context');
    assertTrue($authHarness->checkProject($user, new \App\Models\Projects\ProjectRepo()), 'project check must succeed in web catalog context');

    assertTrue(count($access->calls) >= 6, 'AccessDecisionService must have been called');
    foreach ($access->calls as $idx => $call) {
        assertSame('web', $call['context']['transport'] ?? null, "call #{$idx} ({$call['operation']}) must use transport=web");
        assertSame(false, $call['context']['transport_authenticated'] ?? null, "call #{$idx} ({$call['operation']}) must have transport_authenticated=false");
    }

    // 1b. Security invariant: disabled 'mcp' org module denies even in web catalog context
    $orgAccess->enabled['mcp'] = false;
    assertSame(false, $authHarness->checkRead($user, 'tasks'), 'disabled mcp org module must fail closed in web catalog context');
    $orgAccess->enabled['mcp'] = true;

    // 1c. Authenticated MCP transport request MUST stay transport='mcp' even if web catalog flag were present
    $mcpReq = Request::create('/mcp', 'POST');
    $mcpReq->attributes->set('mcp_web_catalog_context', true);
    $mcpReq->attributes->set('mcp_transport_authenticated', true);
    app()->instance('request', $mcpReq);
    $threw = false;
    try {
        $authHarness->checkRead($user, '');
    } catch (\RuntimeException $e) {
        $threw = str_contains($e->getMessage(), 'caller_transport_forbidden');
    }
    assertTrue($threw, 'mcp_transport_authenticated request must still use transport=mcp');

    // --- 2. McpVisibleModulesReader sets and restores mcp_web_catalog_context ---
    $httpStub = new \App\Http\Controllers\Api\McpHttpController();
    app()->instance(\App\Http\Controllers\Api\McpHttpController::class, $httpStub);
    $readerReq = Request::create('/profile', 'GET');
    $readerReq->setUserResolver(static fn () => $user);
    app()->instance('request', $readerReq);
    $reader = new \App\Services\Mcp\McpVisibleModulesReader();
    $counts = $reader->countsForCurrentActor($readerReq, 1, 7);
    assertSame(true, $httpStub->sawWebCatalogContext, 'McpVisibleModulesReader must set mcp_web_catalog_context');
    assertSame(false, $readerReq->attributes->has('mcp_web_catalog_context'), 'McpVisibleModulesReader must clean up mcp_web_catalog_context');
    assertSame(1, $counts['modules'], 'McpVisibleModulesReader must count visible modules');

    // --- 3. McpAccessController::show() LIVE-03 catalog catch + MCP-06 token isolation & section=tokens ---
    $controller = new \App\Http\Controllers\Mcp\McpAccessController();
    $tokensAdapter = new \App\Services\Access\AccessTokenLifecycleAdapter();
    app()->instance(\App\Services\Access\AccessTokenLifecycleAdapter::class, $tokensAdapter);
    app()->instance(\App\Mcp\Catalog\NativeCatalog::class, new \App\Mcp\Catalog\NativeCatalog());
    app()->instance(\App\Services\Mcp\McpVisibleModulesReader::class, $reader);
    app()->instance(\App\Services\Mcp\McpApiAccessBootstrapService::class, new \App\Services\Mcp\McpApiAccessBootstrapService());

    // 3a. Catalog failure during allowedModulesForUser() is caught inside recovery envelope (503 + no-store)
    $httpStub->nextAllowedModulesException = new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]: caller policy rejected request', 403);
    $req = Request::create('/mcp/access', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $req->setUserResolver(static fn () => $user);
    app()->instance('request', $req);
    $resp = $controller->show($req, $httpStub);
    assertSame(503, $resp->getStatusCode(), 'catalog failure must return 503');
    assertTrue(str_contains((string) $resp->headers->get('Cache-Control'), 'no-store'), 'catalog failure must set no-store');
    assertSame($req, app('request'), 'original request must be restored after catalog error');
    $httpStub->nextAllowedModulesException = null;

    // 3b. MCP-06: token listing forbidden (code_login throws RuntimeException code 0 with token_operation_forbidden)
    $tokensAdapter->nextListException = new \RuntimeException('Access fail-closed [token_operation_forbidden]: code_login cannot manage tokens.');
    $resp = $controller->show($req, $httpStub);
    assertSame(200, $resp->getStatusCode(), 'valid catalog must still render when token listing is forbidden');
    assertTrue(str_contains((string) $resp->headers->get('Cache-Control'), 'no-store'), 'JSON show must set Cache-Control: no-store');
    $data = $resp->getData(true);
    assertSame(true, $data['success'], 'catalog response must succeed');
    assertSame(['tasks'], $data['capabilities']['modules'], 'valid allowed catalog must be retained');
    assertSame([], $data['tokens'], 'tokens must be empty array on error');
    assertSame('mcp_tokens_forbidden', $data['tokens_error']['code'] ?? null, 'code_login must map to mcp_tokens_forbidden');
    assertSame('forbidden', $data['tokens_error']['kind'] ?? null, 'code_login must map to forbidden kind');
    assertSame(403, $data['tokens_error']['status'] ?? null, 'code_login must map to HTTP 403 status');
    assertSame(false, $data['tokens_error']['retryable'] ?? null, 'forbidden token error must not be retryable');
    assertSame(true, $httpStub->sawWebCatalogContext, 'McpAccessController::show must set mcp_web_catalog_context');

    // 3c. MCP-06: token listing unavailable (503) on HTML response retains catalog & sets no-store
    $tokensAdapter->nextListException = new \RuntimeException('Access backend unavailable', 503);
    $htmlReq = Request::create('/mcp/access', 'GET', [], [], [], ['HTTP_ACCEPT' => 'text/html']);
    $htmlReq->setUserResolver(static fn () => $user);
    app()->instance('request', $htmlReq);
    $htmlResp = $controller->show($htmlReq, $httpStub);
    assertSame(200, $htmlResp->getStatusCode(), 'HTML show must render page shell with valid catalog');
    assertTrue(str_contains((string) $htmlResp->headers->get('Cache-Control'), 'no-store'), 'HTML show must set Cache-Control: no-store');
    $htmlDecoded = json_decode((string) $htmlResp->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $initial = $htmlDecoded['data']['mcpApiBootstrap']['initial'] ?? [];
    assertSame(['tasks'], $initial['capabilities']['modules'] ?? null, 'HTML bootstrap must retain valid catalog');
    assertSame('service_unavailable', $initial['tokens_error']['kind'] ?? null, '503 token failure must map to service_unavailable');
    assertSame(503, $initial['tokens_error']['status'] ?? null, '503 token failure must carry status 503');
    assertSame(true, $initial['tokens_error']['retryable'] ?? null, '503 token failure must be retryable');

    // 3d. MCP-06: section=tokens retries ONLY tokens dependency (does not rebuild catalog)
    $callsBefore = $httpStub->allowedModulesCalls;
    $tokensOnlyReq = Request::create('/mcp/access?section=tokens', 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $tokensOnlyReq->setUserResolver(static fn () => $user);
    app()->instance('request', $tokensOnlyReq);
    $failTokensResp = $controller->show($tokensOnlyReq, $httpStub);
    assertSame($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens must NOT rebuild catalog');
    assertSame(503, $failTokensResp->getStatusCode(), 'section=tokens failure must return dependency HTTP status 503');
    assertTrue(str_contains((string) $failTokensResp->headers->get('Cache-Control'), 'no-store'), 'section=tokens failure must set no-store');
    $failData = $failTokensResp->getData(true);
    assertSame(false, $failData['success'], 'section=tokens failure must return success=false');
    assertSame('mcp_tokens_unavailable', $failData['tokens_error']['code'] ?? null, 'section=tokens failure must include tokens_error');

    // 3e. MCP-06: section=tokens forbidden returns 403
    $tokensAdapter->nextListException = new \RuntimeException('Access fail-closed [token_operation_forbidden]: code_login cannot manage tokens.');
    $forbiddenTokensResp = $controller->show($tokensOnlyReq, $httpStub);
    assertSame(403, $forbiddenTokensResp->getStatusCode(), 'section=tokens forbidden must return HTTP 403');
    assertSame($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens forbidden must NOT rebuild catalog');

    // 3f. MCP-06: section=tokens succeeds once Access recovers
    $tokensAdapter->nextListException = null;
    $tokensAdapter->nextTokens = [[
        'token_id' => 'tok_mcp_42',
        'token_type' => 'mcp',
        'name' => 'Recovered',
        'mask' => 'shd_mcp_1234',
        'status' => 'active',
    ]];
    $okTokensResp = $controller->show($tokensOnlyReq, $httpStub);
    assertSame(200, $okTokensResp->getStatusCode(), 'section=tokens recovery must return 200');
    assertTrue(str_contains((string) $okTokensResp->headers->get('Cache-Control'), 'no-store'), 'section=tokens recovery must set no-store');
    assertSame($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens recovery must NOT rebuild catalog');
    $okData = $okTokensResp->getData(true);
    assertSame(true, $okData['success'], 'section=tokens recovery must return success=true');
    assertSame(null, $okData['tokens_error'], 'section=tokens recovery must clear tokens_error');
    assertSame('tok_mcp_42', $okData['tokens'][0]['id'] ?? null, 'section=tokens recovery must return tokens');

    echo "MCP web transport & token recovery: OK\n";
}
