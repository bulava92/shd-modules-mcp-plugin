<?php

declare(strict_types=1);

namespace { require '/var/www/admin/vendor/autoload.php'; }

namespace App\Http\Controllers { class Controller {} }

namespace App\Models\Users {
    class ShdUser {
        public int $id = 1;
        public function getKey(): int { return $this->id; }
        public function accountAccessAllowed(): bool { return true; }
        public function organizationMemberships(): object {
            return new class {
                public function with(string $r): self { return $this; }
                public function get(): object { return collect(); }
            };
        }
    }
}

namespace App\Models\Organizations {
    class Organization {
        public int $id = 7;
        public function getKey(): int { return $this->id; }
    }
}

namespace App\Models\Projects {
    class ProjectRepo {
        public int $id = 10;
        public function getKey(): int { return $this->id; }
    }
}

namespace App\Mcp\Catalog {
    class OrganizationMcpAccess { public static function catalogModule(string $m): ?string { return $m === 'tasks' ? 'tasks' : null; } }
    class NativeCatalog {
        public function toolsForAccessibleModules(\Illuminate\Http\Request $r): array { return []; }
        public function resourcesForRequest(\Illuminate\Http\Request $r): array { return []; }
        public function promptsForRequest(\Illuminate\Http\Request $r): array { return []; }
    }
}

namespace App\Services\Access {
    class AccessDecisionService {
        public array $calls = [];
        public function allows(mixed $actor, string $op, mixed $subject = null, array $ctx = []): bool {
            $this->calls[] = [$op, $ctx];
            if (($ctx['transport'] ?? null) === 'mcp') {
                throw new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]: caller policy rejected request', 403);
            }
            return true;
        }
        public function projectOwnerDecision(mixed $actor, mixed $project, array $op, array $ctx = []): array {
            $this->calls[] = ['project_owner', $ctx];
            if (($ctx['transport'] ?? null) === 'mcp') {
                throw new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]: caller policy rejected request', 403);
            }
            return ['reason_code' => 'project_owner'];
        }
    }
    class CapabilityRegistry {
        public function canonicalModule(string $m): string { return $m; }
        public function isKnownOperation(string $op): bool { return true; }
    }
    class AccessTokenLifecycleAdapter {
        public ?\Throwable $nextListException = null;
        public array $nextTokens = [];
        public function listTokens(mixed $u, mixed $org, ?string $type = null, mixed $req = null): array {
            if ($this->nextListException !== null) throw $this->nextListException;
            return ['tokens' => $this->nextTokens];
        }
    }
}

namespace App\Services\Organizations {
    use App\Models\Organizations\Organization;
    class CurrentOrganizationResolver {
        public ?Organization $organization;
        public function __construct() { $this->organization = new Organization(); }
        public function currentOrganization(mixed $u, mixed $r = null): ?Organization { return $this->organization; }
        public function organizationById(int $id): ?Organization { return $this->organization; }
        public function userCanAccessProject(mixed $u, mixed $p): bool { return false; }
    }
    class OrganizationModuleAccess {
        public array $enabled = ['mcp' => true, 'tasks' => true];
        public function isEnabled(mixed $org, string $m): bool { return $this->enabled[$m] ?? true; }
    }
}

namespace App\Services\Mcp {
    class McpApiAccessBootstrapService {
        public function oauthPage(int $userId, int $organizationId, int $page): array { return ['oauth_connections' => [], 'oauth_page' => $page, 'oauth_has_more' => false]; }
        public function forMcpAccess(mixed $r, mixed $u, ?array $payload = null, ?array $catalogError = null): array {
            return ['initial' => $payload, 'catalog_error' => $catalogError];
        }
    }
}

namespace App\Support {
    class MailStyler { public static function brandName(array $ctx = []): string { return 'SHD Test'; } }
}

namespace App\Http\Controllers\Api {
    class McpHttpController {
        public int $allowedModulesCalls = 0;
        public ?\Throwable $nextAllowedModulesException = null;
        public ?bool $sawWebCatalogContext = null;
        public function allowedModulesForUser(\App\Models\Users\ShdUser $user): array {
            $this->allowedModulesCalls++;
            $this->sawWebCatalogContext = \request()->attributes->get('mcp_web_catalog_context');
            if ($this->nextAllowedModulesException !== null) throw $this->nextAllowedModulesException;
            return ['tasks'];
        }
    }
}

namespace {
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Http\Response;

    $GLOBALS['__c'] = [];
    function app(?string $abstract = null): mixed {
        static $c = null;
        $c ??= new class {
            public function bound(string $k): bool { return array_key_exists($k, $GLOBALS['__c']); }
            public function instance(string $k, mixed $v): mixed { return $GLOBALS['__c'][$k] = $v; }
            public function make(string $k): mixed { return $GLOBALS['__c'][$k] ??= new $k(); }
        };
        return $abstract === null ? $c : $c->make($abstract);
    }
    function request(): Request { return app('request'); }
    function report(\Throwable $e): void {}
    function tr(string $k): string { return $k; }
    function config(string $k, mixed $d = null): mixed { return $d; }
    function route(string $n, array $p = []): string { return '/'.$n; }
    function abort_unless(bool $c, int $code, string $m = ''): void { if (! $c) throw new \Symfony\Component\HttpKernel\Exception\HttpException($code, $m); }
    function abort_if(bool $c, int $code, string $m = ''): void { if ($c) throw new \Symfony\Component\HttpKernel\Exception\HttpException($code, $m); }
    function response(): object {
        return new class {
            public function json(array $d, int $s = 200): JsonResponse { return new JsonResponse($d, $s); }
            public function view(string $v, array $d = [], int $s = 200): Response { return new Response(json_encode(['view' => $v, 'data' => $d], JSON_THROW_ON_ERROR), $s); }
        };
    }

    foreach ([
        'Http/Controllers/Api/McpHttpAccessAuthorization.php',
        'Http/Controllers/Api/McpTasksAndDocumentsExecutionOperations.php',
        'Http/Controllers/Api/McpDomainExecutionAccessOperations.php',
        'Services/Mcp/McpVisibleModulesReader.php',
        'Http/Controllers/Mcp/McpAccessController.php',
    ] as $file) {
        require __DIR__.'/../backend/host/'.$file;
    }

    function ok(bool $cond, string $msg): void { if (! $cond) throw new RuntimeException('FAIL: '.$msg); }
    function same(mixed $exp, mixed $act, string $msg): void {
        if ($exp !== $act) throw new RuntimeException("FAIL ($msg): expected ".var_export($exp, true).', got '.var_export($act, true));
    }

    $access = app()->instance(\App\Services\Access\AccessDecisionService::class, new \App\Services\Access\AccessDecisionService());
    $orgAccess = app()->instance(\App\Services\Organizations\OrganizationModuleAccess::class, new \App\Services\Organizations\OrganizationModuleAccess());
    $httpStub = app()->instance(\App\Http\Controllers\Api\McpHttpController::class, new \App\Http\Controllers\Api\McpHttpController());
    $tokensAdapter = app()->instance(\App\Services\Access\AccessTokenLifecycleAdapter::class, new \App\Services\Access\AccessTokenLifecycleAdapter());
    $user = new \App\Models\Users\ShdUser();
    $makeReq = static function (string $uri, string $accept = 'application/json') use ($user): Request {
        $req = Request::create($uri, 'GET', [], [], [], ['HTTP_ACCEPT' => $accept]);
        $req->setUserResolver(static fn () => $user);
        return app()->instance('request', $req);
    };

    // 1. LIVE-03: web catalog context uses transport='web', respects org mcp toggle, and never overrides authenticated MCP transport
    $auth = new class {
        use \App\Http\Controllers\Api\McpHttpAccessAuthorization;
        use \App\Http\Controllers\Api\McpTasksAndDocumentsExecutionOperations;
        use \App\Http\Controllers\Api\McpDomainExecutionAccessOperations;
        private ?string $validatedOauthScope = null;
        private ?\App\Models\Users\ShdUser $validatedMcpUser = null;
        public function read(\App\Models\Users\ShdUser $u, string $m = ''): bool { return $this->userCanReadMcp($u, $m); }
        public function feature(\App\Models\Users\ShdUser $u, string $f): bool { return $this->userCanReadMcpFeature($u, $f); }
        public function project(\App\Models\Users\ShdUser $u, \App\Models\Projects\ProjectRepo $p): bool { return $this->userCanAccessProject($u, $p); }
    };

    $makeReq('/mcp/access')->attributes->set('mcp_web_catalog_context', true);
    ok($auth->read($user, '') && $auth->read($user, 'tasks') && $auth->read($user, 'organizations')
        && $auth->read($user, 'search') && $auth->feature($user, 'dashboards')
        && $auth->project($user, new \App\Models\Projects\ProjectRepo()), 'web catalog checks must succeed');
    ok(count($access->calls) >= 6, 'AccessDecisionService must be called');
    foreach ($access->calls as $i => [$op, $ctx]) {
        same('web', $ctx['transport'] ?? null, "#$i $op transport");
        same(false, $ctx['transport_authenticated'] ?? null, "#$i $op transport_authenticated");
    }

    $orgAccess->enabled['mcp'] = false;
    same(false, $auth->read($user, 'tasks'), 'disabled mcp org module must fail closed');
    $orgAccess->enabled['mcp'] = true;

    $mcpReq = $makeReq('/mcp');
    $mcpReq->attributes->set('mcp_web_catalog_context', true);
    $mcpReq->attributes->set('mcp_transport_authenticated', true);
    $threw = false;
    try { $auth->read($user, ''); } catch (\RuntimeException $e) { $threw = str_contains($e->getMessage(), 'caller_transport_forbidden'); }
    ok($threw, 'mcp_transport_authenticated must stay transport=mcp');

    // 2. McpVisibleModulesReader sets and restores mcp_web_catalog_context
    $reader = app()->instance(\App\Services\Mcp\McpVisibleModulesReader::class, new \App\Services\Mcp\McpVisibleModulesReader());
    $readerReq = $makeReq('/profile');
    $counts = $reader->countsForCurrentActor($readerReq, 1, 7);
    same(true, $httpStub->sawWebCatalogContext, 'reader sets mcp_web_catalog_context');
    same(false, $readerReq->attributes->has('mcp_web_catalog_context'), 'reader cleans up mcp_web_catalog_context');
    same(1, $counts['modules'], 'reader module count');

    // 3. McpAccessController::show() — LIVE-03 catalog catch + MCP-06 token isolation & section=tokens
    $controller = new \App\Http\Controllers\Mcp\McpAccessController();

    // 3a. Catalog failure caught with 503 + no-store and restores original request
    $httpStub->nextAllowedModulesException = new \RuntimeException('Access HTTP 403 [caller_transport_forbidden]', 403);
    $req = $makeReq('/mcp/access');
    $resp = $controller->show($req, $httpStub);
    same(503, $resp->getStatusCode(), 'catalog failure status');
    ok(str_contains((string) $resp->headers->get('Cache-Control'), 'no-store'), 'catalog failure no-store');
    same($req, app('request'), 'original request restored');
    $httpStub->nextAllowedModulesException = null;

    // 3b. Token listing forbidden (code_login code 0) retains valid catalog + maps to 403 non-retryable tokens_error
    $tokensAdapter->nextListException = new \RuntimeException('Access fail-closed [token_operation_forbidden]: code_login cannot manage tokens.');
    $resp = $controller->show($req, $httpStub);
    $data = $resp->getData(true);
    same(200, $resp->getStatusCode(), 'forbidden tokens JSON show status');
    ok(str_contains((string) $resp->headers->get('Cache-Control'), 'no-store'), 'JSON show no-store');
    same(['tasks'], $data['capabilities']['modules'] ?? null, 'catalog retained on token 403');
    same([], $data['tokens'], 'tokens empty on error');
    same(['mcp_tokens_forbidden', 'forbidden', 403, false], [
        $data['tokens_error']['code'] ?? null, $data['tokens_error']['kind'] ?? null,
        $data['tokens_error']['status'] ?? null, $data['tokens_error']['retryable'] ?? null,
    ], 'code_login tokens_error shape');
    same(true, $httpStub->sawWebCatalogContext, 'show sets mcp_web_catalog_context');

    // 3c. HTML show with 503 token failure retains valid catalog + retryable tokens_error + no-store
    $tokensAdapter->nextListException = new \RuntimeException('Access backend unavailable', 503);
    $htmlResp = $controller->show($makeReq('/mcp/access', 'text/html'), $httpStub);
    $initial = json_decode((string) $htmlResp->getContent(), true, 512, JSON_THROW_ON_ERROR)['data']['mcpApiBootstrap']['initial'] ?? [];
    same(200, $htmlResp->getStatusCode(), 'HTML show status');
    ok(str_contains((string) $htmlResp->headers->get('Cache-Control'), 'no-store'), 'HTML show no-store');
    same(['tasks'], $initial['capabilities']['modules'] ?? null, 'HTML bootstrap retains catalog');
    same(['service_unavailable', 503, true], [
        $initial['tokens_error']['kind'] ?? null, $initial['tokens_error']['status'] ?? null, $initial['tokens_error']['retryable'] ?? null,
    ], 'HTML 503 tokens_error');

    // 3d-3f. section=tokens retries ONLY tokens (503 -> 403 -> 200 recovery) without rebuilding catalog
    $callsBefore = $httpStub->allowedModulesCalls;
    $tokensReq = $makeReq('/mcp/access?section=tokens');

    $failResp = $controller->show($tokensReq, $httpStub);
    same($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens 503 skips catalog');
    same(503, $failResp->getStatusCode(), 'section=tokens 503 status');
    ok(str_contains((string) $failResp->headers->get('Cache-Control'), 'no-store'), 'section=tokens 503 no-store');
    same([false, 'mcp_tokens_unavailable'], [$failResp->getData(true)['success'], $failResp->getData(true)['tokens_error']['code'] ?? null], 'section=tokens 503 payload');

    $tokensAdapter->nextListException = new \RuntimeException('Access fail-closed [token_operation_forbidden]: code_login cannot manage tokens.');
    same(403, $controller->show($tokensReq, $httpStub)->getStatusCode(), 'section=tokens 403 status');
    same($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens 403 skips catalog');

    $tokensAdapter->nextListException = null;
    $tokensAdapter->nextTokens = [['token_id' => 'tok_mcp_42', 'token_type' => 'mcp', 'name' => 'Recovered', 'mask' => 'shd_mcp_1234', 'status' => 'active']];
    $okResp = $controller->show($tokensReq, $httpStub);
    $okData = $okResp->getData(true);
    same(200, $okResp->getStatusCode(), 'section=tokens recovery status');
    ok(str_contains((string) $okResp->headers->get('Cache-Control'), 'no-store'), 'section=tokens recovery no-store');
    same($callsBefore, $httpStub->allowedModulesCalls, 'section=tokens recovery skips catalog');
    same([true, null, 'tok_mcp_42'], [$okData['success'], $okData['tokens_error'], $okData['tokens'][0]['id'] ?? null], 'section=tokens recovery payload');

    echo "MCP web transport & token recovery: OK\n";
}
