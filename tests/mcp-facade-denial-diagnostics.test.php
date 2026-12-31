<?php

namespace App\Models\Users {
    class ShdUser { public function getKey(): int { return 1; } }
}
namespace Illuminate\Support\Facades {
    class Log {
        public static array $entries = [];
        public static function warning(string $message, array $context): void { self::$entries[] = [$message, $context]; }
    }
}
namespace {
    require __DIR__.'/../backend/host/Http/Controllers/Api/McpProjectScopeAuthorization.php';

    require __DIR__.'/../backend/host/Http/Controllers/Api/McpHttpAccessAuthorization.php';

    class ScopeHarness {
        use \App\Http\Controllers\Api\McpHttpAccessAuthorization;
        public function unwrap(array $payload): ?array { return $this->mcpAuthorizationPayload($payload); }
        use \App\Http\Controllers\Api\McpProjectScopeAuthorization;
        private const UNKNOWN_PROJECT_MODULE = '__unknown_project_module__';
        private $validatedMcpUser;
        public function __construct() { $this->validatedMcpUser = new \App\Models\Users\ShdUser(); }
        public function check(array $payload): ?array { return $this->mcpProjectScopeError($payload, ''); }
        private function payloadMethod(array $payload): string { return $payload['method']; }
        private function mcpToolProjectScope(string $tool, array $arguments): array { return ['module' => self::UNKNOWN_PROJECT_MODULE, 'tool' => $tool]; }
        private function mcpScopeAccess(array $payload, array $scope): string { return 'edit'; }
        private function mcpToolModule(string $tool, array $arguments): string { return ''; }
        private function mcpGenericProjectSubject(string $module, array $scope): mixed { return null; }
        private function mcpProjectOwnerOperation(string $tool, string $module, string $access): mixed { return null; }
        private function userCanReadMcp(...$args): bool { return false; }
        private function jsonRpcError(array $payload, int $code, string $message, int $status): array { return compact('status', 'message'); }
    }

    $harness = new ScopeHarness();
    $payload = ['method' => 'tools/call', 'params' => ['name' => 'shd_mcp_write', 'arguments' => [
        'tool_name' => 'secret-target', 'arguments' => ['project' => 'secret-project', 'secret-key' => 'secret-value'],
        'project_code' => 23,
    ]]];
    $unwrapped = $harness->unwrap($payload);
    if ($unwrapped['params']['name'] !== 'secret-target'
        || $unwrapped['params']['arguments'] !== $payload['params']['arguments']['arguments']) {
        throw new RuntimeException('Authorization must use the inner tool and its original arguments');
    }
    $result = $harness->check($unwrapped);
    $context = \Illuminate\Support\Facades\Log::$entries[0][1];
    $expected = ['arguments_type' => 'array', 'tool_name_type' => 'string', 'inner_arguments_type' => 'array',
        'outer_project_type' => 'absent', 'outer_project_code_type' => 'integer', 'inner_project_type' => 'string',
        'inner_project_code_type' => 'absent'];
    if ($result['status'] !== 403 || $context['facade_shape'] !== $expected
        || str_contains(json_encode($context), 'secret')) {
        throw new \RuntimeException('Denial diagnostics leaked data or reported incorrect shape');
    }
    $payload['params']['arguments'] = ['tool_name' => null, 'arguments' => 'secret-value'];
    if ($harness->unwrap($payload) !== null) {
        throw new RuntimeException('Malformed arguments reached project ACL');
    }
    $shape = \Illuminate\Support\Facades\Log::$entries[1][1]['facade_shape'];
    if ($shape['tool_name_type'] !== 'NULL' || $shape['inner_arguments_type'] !== 'string'
        || $shape['inner_project_type'] !== 'absent') {
        throw new \RuntimeException('Malformed facade shape was not reported safely');
    }
    $payload['params']['name'] = 'other_tool';
    $harness->check($payload);
    if (isset(\Illuminate\Support\Facades\Log::$entries[2][1]['facade_shape'])) {
        throw new \RuntimeException('Non-facade denial unexpectedly included facade diagnostics');
    }
    $payload['params']['name'] = 'shd_mcp_write';
    $payload['params']['arguments'] = [
        'tool_name' => 'shd_mcp_write', 'confirm' => true,
        'arguments' => ['tool_name' => 'shd_create_folder', 'arguments' => ['project' => 'secret-project']],
    ];
    if ($harness->unwrap($payload) !== null
        || \Illuminate\Support\Facades\Log::$entries[3][1]['reason'] !== 'nested_facade'
        || str_contains(json_encode(\Illuminate\Support\Facades\Log::$entries), 'secret')) {
        throw new RuntimeException('Nested facade must fail before project ACL without leaking values');
    }
    $payload['params'] = ['name'=>'shd_mcp_read', 'arguments'=>[
        'tool_name'=>'shd_get_project', 'arguments'=>['project_code'=>['secret-project']],
    ]];
    if ($harness->unwrap($payload) !== null || str_contains(json_encode(\Illuminate\Support\Facades\Log::$entries), 'secret')) {
        throw new RuntimeException('Invalid inner project selector must fail before project ACL without leaking values');
    }

    require __DIR__.'/../backend/host/Http/Controllers/Api/McpResourcesPromptsActions.php';
    require __DIR__.'/../backend/host/Http/Controllers/Api/McpDomainExecutionAccessOperations.php';
    function app(string $class): object {
        if ($class === \App\Mcp\Catalog\NativeCatalog::class) {
            return new class { public function isReadOnlyTool(string $tool): bool { return $tool === 'shd_tech_specs_list'; } };
        }
        if ($class !== \App\Services\Dashboards\DashboardsMcpToolPolicy::class) throw new RuntimeException($class);
        return new class { public function isProjectScoped(string $tool): bool { return false; } };
    }
    $scopeProbe = new class {
        use \App\Http\Controllers\Api\McpResourcesPromptsActions;
        use \App\Http\Controllers\Api\McpDomainExecutionAccessOperations;
        private const UNKNOWN_PROJECT_MODULE = '__unknown_project_module__';
        private function payloadMethod(array $payload): string { return $payload['method']; }
        private function mcpTimeTrackingOperations(string $tool): ?array { return null; }
        private function mcpRootMediaTransportAccess(string $tool): ?string { return null; }
        public function scope(array $payload): array {
            $scope = $this->mcpToolProjectScope($payload['params']['name'], $payload['params']['arguments']);
            return [$scope['module'], $scope['project'], $scope['project_required'], $this->mcpScopeAccess($payload, $scope)];
        }
    };
    foreach (['shd_resources_get', 'shd_prompt_get'] as $name) {
        $payload['params'] = ['name'=>$name, 'arguments'=>['arguments'=>['project_code'=>'visible-project']]];
        if ($scopeProbe->scope($harness->unwrap($payload)) !== ['shared', 'visible-project', true, 'read']) {
            throw new RuntimeException('Shared facade must preserve the read-only project boundary');
        }
    }
    foreach (['shd_tech_specs_list' => 'read', 'shd_tech_specs_update' => 'edit'] as $name => $access) {
        $payload['params'] = ['name' => $name, 'arguments' => ['project' => 'visible-project']];
        if ($scopeProbe->scope($payload) !== ['tech-specs', 'visible-project', true, $access]) {
            throw new RuntimeException("Incorrect Tech Specs project scope for $name");
        }
    }
    echo "MCP facade denial diagnostics: OK\n";
}
