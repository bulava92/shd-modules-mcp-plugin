<?php

namespace App\Http\Controllers\Api;

use App\Models\Agents\ProjectControllerModel;
use App\Models\Projects\ProjectRepo;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\ControllerModules\ControllerSourceAccessService;
use Illuminate\Support\Facades\Log;

trait McpProjectScopeAuthorization
{
    /**
     * Project/controller authorization is deliberately performed at the
     * native MCP boundary before a PHP provider is invoked. The API endpoint
     * repeats the same check, but a successful handshake or tools/list must
     * never be treated as project authorization.
     *
     * @return array{status:int,body:string}|null
     */
    private function mcpProjectScopeError(array $payload, string $module): ?array
    {
        $method = $this->payloadMethod($payload);
        $scope = null;
        if ($method === 'tools/call') {
            $tool = trim((string) ($payload['params']['name'] ?? ''));
            if ($tool === 'shd_list_short_links'
                && array_key_exists('project_code', (array) ($payload['params']['arguments'] ?? []))) {
                // The canonical Short Links catalog endpoint checks the exact project ACL.
                // Do not add the generic transport project-owner gate for this project filter.
                return null;
            }
            if ($tool === 'shd_get_knowledge_context') {
                // This tool accepts multiple independent explicit scopes. Its canonical handler
                // returns unavailable for an inaccessible project while preserving other scopes.
                return null;
            }
            $arguments = $payload['params']['arguments'] ?? [];
            $scope = $this->mcpToolProjectScope(
                $tool,
                is_array($arguments) ? $arguments : [],
            );
        } elseif (in_array($method, ['resources/read', 'resources/subscribe', 'resources/unsubscribe'], true)) {
            $scope = $this->mcpResourceProjectScope(trim((string) ($payload['params']['uri'] ?? '')));
        }
        if ($scope === null) {
            return null;
        }

        if (trim((string) ($scope['module'] ?? '')) === '' && trim($module) !== '') {
            $scope['module'] = trim($module);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }
        $requiredModule = trim((string) ($scope['module'] ?? ''));
        $requiredAccess = $this->mcpScopeAccess($payload, $scope);
        $requiredModules = array_values(array_unique(array_filter([
            ...array_values(array_filter(
                (array) ($scope['modules'] ?? []),
                static fn (mixed $item): bool => trim((string) $item) !== '',
            )),
            $requiredModule,
        ], static fn (mixed $item): bool => trim((string) $item) !== '')));
        $scopeTool = trim((string) ($scope['tool'] ?? ($payload['params']['name'] ?? '')));
        $projectNotificationTool = in_array($scopeTool, [
            'shd_get_project_notification_settings',
            'shd_update_project_notification_settings',
        ], true);
        $projectNotificationManage = $scopeTool === 'shd_update_project_notification_settings';
        foreach ($requiredModules as $scopeModule) {
            $scopeModule = trim((string) $scopeModule);
            if ($scopeModule === 'shared') {
                continue;
            }
            $tool = trim((string) ($scope['tool'] ?? ($payload['params']['name'] ?? '')));
            $arguments = $payload['params']['arguments'] ?? [];
            $scopeArguments = is_array($arguments) ? $arguments : [];
            if ($scopeModule === 'airbase') {
                $baseSubject = $this->mcpAirBaseSubject($scopeArguments, $scope);
                if (is_string($baseSubject) && trim($baseSubject) !== '') {
                    $context = app(\App\Services\AirBase\Infrastructure\AirBaseContextResolver::class)
                        ->resolve(request(), trim($baseSubject));
                    if (app(\App\Services\AirBase\Runtime\AirBaseProductionMaintenanceService::class)
                        ->unavailableInProduction($context)) {
                        return $this->jsonRpcError(
                            $payload,
                            -32003,
                            \App\Support\LegacyI18n::t('AirBase_ProductionMaintenanceUnavailable'),
                            503,
                        );
                    }
                }
            }
            $isFinanceTool = $this->payloadMethod($payload) === 'tools/call'
                && $this->mcpToolModule($tool, is_array($arguments) ? $arguments : []) === 'finance';
            if ($scopeModule === 'finance' && $isFinanceTool) {
                continue;
            }
            $isCrmTool = $this->payloadMethod($payload) === 'tools/call'
                && $this->mcpToolModule($tool, is_array($arguments) ? $arguments : []) === 'crm';
            if ($scopeModule === 'crm' && $isCrmTool) {
                continue;
            }
            if ($scopeModule === 'airbase'
                && $this->payloadMethod($payload) === 'tools/call'
                && $this->mcpAirBaseOperations($tool, $scopeArguments) !== null) {
                // AirBase tool calls are checked against their exact registered operation below.
                continue;
            }
            if ($scopeModule === 'inventory'
                && $this->payloadMethod($payload) === 'tools/call'
                && $this->mcpInventoryOperation($tool, $scopeArguments) !== null) {
                // The Inventory gate checks the exact registered operation below.
                continue;
            }
            $discussionOperation = $this->mcpToolModule($tool, $scopeArguments) === 'discussions'
                ? $this->mcpDiscussionOperation($tool, $scopeArguments)
                : null;
            if ($discussionOperation === 'discussions.comment'
                && $scopeModule !== 'discussions'
                && $scopeModule !== self::UNKNOWN_PROJECT_MODULE) {
                // The canonical discussion endpoint checks the embedded module's exact *.comment
                // capability; don't also require that module's read capability here.
                continue;
            }
            $scopeSubject = match ($scopeModule) {
                'notes' => $this->mcpNotesSubject($tool, $scopeArguments, $scope),
                'discussions' => $this->mcpDiscussionSubject($tool, $scopeArguments, $scope),
                'files' => $this->mcpFilesSubject($scopeArguments, $scope),
                'tasks' => $this->mcpTasksSubject($scopeArguments, $scope),
                'documents' => $this->mcpDocumentsSubject($scopeArguments, $scope),
                'airbase' => $this->mcpAirBaseSubject($scopeArguments, $scope),
                default => $this->mcpGenericProjectSubject($scopeModule, $scope),
            };
            $projectNotificationAccess = false;
            if ($projectNotificationTool) {
                $projectNotificationAccess = $scopeSubject instanceof ProjectRepo
                    && $this->userCanReadMcp($user, '', $projectNotificationManage ? 'edit' : 'read')
                    && app(\App\Services\Projects\ProjectNotificationMcpAccessService::class)->allows(
                        $user,
                        $scopeSubject,
                        request(),
                        $projectNotificationManage,
                    );
                if (! $projectNotificationAccess) {
                    return $this->jsonRpcError($payload, -32003, 'Project notification access denied.', 403);
                }
            }
            $ownerOperation = $this->mcpProjectOwnerOperation($tool, $scopeModule, $requiredAccess);
            $ownerDecision = null;
            if (! $projectNotificationTool && is_array($ownerOperation) && $scopeSubject instanceof ProjectRepo) {
                $ownerDecision = app(AccessDecisionService::class)->projectOwnerDecision(
                    $user,
                    $scopeSubject,
                    $ownerOperation,
                    [
                        'transport' => 'mcp',
                        'request' => request(),
                        'transport_authenticated' => true,
                    ],
                );
                if (is_array($ownerDecision) && ! (bool) ($ownerDecision['allowed'] ?? false)) {
                    return $this->jsonRpcError($payload, -32003, 'Project owner policy denied this MCP operation.', 403);
                }
            }
            $ownerPolicyBypass = is_array($ownerDecision)
                && (bool) ($ownerDecision['allowed'] ?? false)
                && in_array((string) ($ownerDecision['reason_code'] ?? ''), [
                    'project_owner',
                    'system_admin_project_access',
                    'project_owner_grant',
                    'project_owner_existing_only_use',
                ], true);
            $projectUpdateAuthorizationDelegated = $scopeModule === 'projects-core'
                && $tool === 'shd_update_project';
            if (! $projectNotificationAccess
                && ! $this->userCanReadMcp(
                    $user,
                    $scopeModule,
                    $requiredAccess,
                    $scopeSubject,
                    false,
                    $ownerPolicyBypass,
                    $projectUpdateAuthorizationDelegated,
                )) {
                Log::warning('mcp_project_scope_access_denied', [
                    'method' => $method,
                    'tool' => $payload['facade'] ?? ($tool !== '' ? $tool : null),
                    'module' => $scopeModule,
                    'required_access' => $requiredAccess,
                    ...(isset($payload['facade_shape']) ? ['facade_shape' => $payload['facade_shape']] : [
                        'project' => trim((string) ($scope['project'] ?? '')) ?: null,
                        'user_id' => (int) $user->getKey(),
                    ]),
                ]);

                return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
            }
        }
        $requiredFeature = trim((string) ($scope['feature'] ?? ''));
        if ($requiredFeature !== '' && ! $this->userCanReadMcpFeature(
            $user,
            $requiredFeature,
            $requiredAccess,
            $this->mcpGenericProjectSubject('controller-integrations', $scope),
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP integration access denied.', 403);
        }

        $projectReferences = [];
        $projectCode = trim((string) ($scope['project'] ?? ''));
        if ($projectCode !== '') {
            $projectReferences[] = ['kind' => 'code', 'value' => $projectCode];
        }
        $projectId = trim((string) ($scope['project_id'] ?? ''));
        if ($projectId !== '') {
            $projectReferences[] = ['kind' => 'id', 'value' => $projectId];
        }
        foreach ((array) ($scope['project_ids'] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                $projectReferences[] = ['kind' => 'id', 'value' => $value];
            }
        }
        $projectReferences = array_values(array_unique($projectReferences, SORT_REGULAR));
        if ($projectReferences === [] && (bool) ($scope['project_required'] ?? false)) {
            Log::warning('mcp_project_scope_denied', [
                'user_id' => $user->id,
                'project_code' => $projectCode !== '' ? $projectCode : null,
                'controller_id' => $scope['controller'] ?? null,
                'tool' => $scope['tool'] ?? null,
                'resource' => $scope['resource'] ?? null,
            ]);

            return $this->jsonRpcError($payload, -32003, 'Project access denied.', 403);
        }

        $project = null;
        $referenceModule = trim((string) ($scope['project_reference_module'] ?? $requiredModule));
        $transportOwnerOperation = $this->mcpProjectOwnerOperation(
            trim((string) ($scope['tool'] ?? ($payload['params']['name'] ?? ''))),
            $requiredModule,
            $requiredAccess,
        );
        foreach ($projectReferences as $reference) {
            // Personal agent namespaces are authorized by the exact controller ACL;
            // terminal and SFTP operations additionally validate their browser binding.
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && $this->authorizePersonalSshCredentialTarget(
                    $user,
                    (string) ($reference['value'] ?? ''),
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                )) {
                continue;
            }
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && app(\App\Mcp\Catalog\AgentMcpTerminalToolCatalogProvider::class)->authorizePersonalTarget(
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                    request(),
                )) {
                continue;
            }
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && app(\App\Mcp\Catalog\AgentNetworkDiagnosticsToolCatalogProvider::class)->authorizePersonalTarget(
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                    request(),
                )) {
                continue;
            }
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && app(\App\Mcp\Catalog\AgentRemoteAccessToolCatalogProvider::class)->authorizePersonalTarget(
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                    request(),
                )) {
                continue;
            }
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && app(\App\Mcp\Catalog\AgentDockerToolCatalogProvider::class)->authorizePersonalTarget(
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                    request(),
                )) {
                continue;
            }
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && app(\App\Mcp\Catalog\AgentControllerConfigToolCatalogProvider::class)->authorizePersonalTarget(
                    trim((string) ($payload['params']['name'] ?? '')),
                    (array) ($payload['params']['arguments'] ?? []),
                    request(),
                )) {
                continue;
            }
            $organizationTaskProject = in_array($referenceModule, ['tasks', 'time-tracking'], true)
                ? $this->mcpOrganizationTaskProjectReference($user, $reference, $referenceModule === 'time-tracking')
                : null;
            if ($organizationTaskProject === true) {
                // A standalone, company or personal task project the user can see:
                // it has no SHD project, the Tasks gate authorizes it.
                continue;
            }
            $candidate = $organizationTaskProject === false ? null : $this->mcpProjectReference(
                (string) ($reference['kind'] ?? ''),
                (string) ($reference['value'] ?? ''),
                $referenceModule,
            );
            $projectNotificationAccess = $projectNotificationTool
                && $candidate instanceof ProjectRepo
                && $this->userCanReadMcp($user, '', $projectNotificationManage ? 'edit' : 'read')
                && app(\App\Services\Projects\ProjectNotificationMcpAccessService::class)->allows(
                    $user,
                    $candidate,
                    request(),
                    $projectNotificationManage,
                );
            if (! $candidate instanceof ProjectRepo
                || (! $this->userCanAccessProject($user, $candidate) && ! $projectNotificationAccess)) {
                Log::warning('mcp_project_scope_denied', [
                    'user_id' => $user->id,
                    'project_code' => $projectCode !== '' ? $projectCode : null,
                    'project_reference' => $reference,
                    'controller_id' => $scope['controller'] ?? null,
                    'tool' => $scope['tool'] ?? null,
                    'resource' => $scope['resource'] ?? null,
                ]);

                return $this->jsonRpcError($payload, -32003, 'Project access denied.', 403);
            }
            if (! $project instanceof ProjectRepo || ($reference['kind'] ?? '') === 'code') {
                $project = $candidate;
            }

            // Notes has an operation-specific project/space/page ACL above; applying the
            // generic project-owner transport policy would reject ordinary Notes project members.
            if ($referenceModule !== 'notes' && ! $projectNotificationAccess) {
                $transportPolicy = app(AccessDecisionService::class)->projectOwnerDecision(
                    $user,
                    $candidate,
                    [
                        'function_id' => 'transport.mcp_operations',
                        'operation_class' => is_array($transportOwnerOperation)
                            ? (string) $transportOwnerOperation['operation_class']
                            : ($requiredAccess === 'read' ? 'read' : 'manage'),
                        ...((is_array($transportOwnerOperation)
                            && (string) ($transportOwnerOperation['operation_class'] ?? '') === 'use')
                            ? ['context' => [
                                'action_id' => 'mcp.use_existing_project_operation',
                                'existing_resource' => true,
                                'persistent_change' => false,
                            ]]
                            : []),
                    ],
                    [
                        'transport' => 'mcp',
                        'request' => request(),
                        'transport_authenticated' => true,
                    ],
                );
                if (is_array($transportPolicy) && ! (bool) ($transportPolicy['allowed'] ?? false)) {
                    return $this->jsonRpcError($payload, -32003, 'MCP project transport access denied.', 403);
                }
            }
        }

        $controllerId = trim((string) ($scope['controller'] ?? ''));
        if ($controllerId !== '' && $project instanceof ProjectRepo) {
            $controller = ProjectControllerModel::query()
                ->where('project_code', (string) $project->project_code)
                ->where('controller_id', $controllerId)
                ->first();
            if (! $controller instanceof ProjectControllerModel) {
                return $this->jsonRpcError($payload, -32003, 'Controller access denied.', 403);
            }
            $controllerAccess = app(ControllerSourceAccessService::class);
            $managesControllerMcpAccess = in_array($scopeTool, [
                'shd_agents_get_controller_mcp_access',
                'shd_agents_set_controller_mcp_access',
            ], true);
            if (! $managesControllerMcpAccess && $controllerAccess->mcpAccessControlled($controller)) {
                if ($controllerAccess->isAiAgentRequest()) {
                    if (! $controllerAccess->aiAgentAccessAllowed($controller)) {
                        return $this->jsonRpcError(
                            $payload,
                            -32003,
                            'SHD AI agents access is disabled for this controller.',
                            403,
                            ['error' => \App\Services\Agent\AgentRemoteAccessError::errorObject('ai_agent_access_disabled')],
                        );
                    }
                } elseif (! $controllerAccess->mcpAccessAllowed($controller)) {
                    return $this->jsonRpcError(
                        $payload,
                        -32003,
                        'MCP access is disabled for this controller.',
                        403,
                        ['error' => \App\Services\Agent\AgentRemoteAccessError::errorObject('mcp_access_disabled')],
                    );
                }
            }
        }

        return null;
    }

}
