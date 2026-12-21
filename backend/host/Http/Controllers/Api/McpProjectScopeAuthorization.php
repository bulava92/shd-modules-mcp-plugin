<?php

namespace App\Http\Controllers\Api;

use App\Models\Agents\ProjectControllerModel;
use App\Models\Notes\NoteAttachment;
use App\Models\Notes\NoteCollection;
use App\Models\Notes\NoteDatabase;
use App\Models\Notes\NotePage;
use App\Models\Notes\NotePageMember;
use App\Models\Notes\NotePageRevision;
use App\Models\Notes\NotePublicLink;
use App\Models\Notes\NoteSpace;
use App\Models\Notes\NoteTemplate;
use App\Models\Projects\ProjectRepo;
use App\Models\Tasks\TaskProject;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\ControllerModules\ControllerSourceAccessService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Tasks\TasksAccessService;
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
            return $this->mcpControllerToggleErrorForProject($payload, $scopeTool, $controllerId, $project);
        }

        return null;
    }

    /**
     * Full object/domain/ownership validation for Access-verified tool calls without re-entering general ACL.
     * Enforces AirBase maintenance/canonical base, Tasks personal project ownership & visibility,
     * Notes personal space/page ownership & org isolation, Files domain invariants, user-bound external
     * connections, project/entity scope consistency, personal agent targets, and controller MCP toggles.
     *
     * @return array{status:int,body:string}|null
     */
    private function mcpNativeToolObjectDomainError(array $payload, string $module): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }
        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];

        if ($error = $this->mcpAirBaseDomainError($payload)) {
            return $error;
        }
        if ($error = $this->mcpTasksObjectDomainError($payload, $user, $tool, $arguments, $module)) {
            return $error;
        }
        if ($error = $this->mcpNotesObjectDomainError($payload, $user, $tool, $arguments, $module)) {
            return $error;
        }
        if ($error = $this->mcpFilesObjectDomainError($payload, $tool, $arguments)) {
            return $error;
        }
        if (($module === 'zulip' || str_starts_with($tool, 'shd_zulip_'))
            && ! app(\App\Services\Mcp\ZulipMcpService::class)->isConnected($user)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Profile_ZulipMcp_ConnectionRequired'), 403);
        }
        if (($module === 'gitea' || str_starts_with($tool, 'shd_gitea_'))
            && ! request()->headers->has('X-Gitea-Token')
            && ! app(\App\Services\Mcp\GiteaMcpUserConnectionService::class)->isConnected($user)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Common_Shared_711A28D6F52A'), 403);
        }

        if ($tool === 'shd_list_short_links' && array_key_exists('project_code', $arguments)) {
            return null;
        }
        if ($tool === 'shd_get_knowledge_context') {
            return null;
        }
        $scope = $this->mcpToolProjectScope($tool, $arguments);
        if ($scope === null) {
            return null;
        }

        return $this->mcpScopeObjectDomainError($payload, $user, $scope, $module, $tool, $arguments);
    }

    /**
     * Object/domain/ownership validation for Access-verified resource reads (URI level).
     *
     * @return array{status:int,body:string}|null
     */
    private function mcpNativeResourceObjectDomainError(array $payload, string $uri, string $module): ?array
    {
        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpResourceProjectScope($uri);
        if ($scope === null) {
            return null;
        }
        if (($scope['module'] ?? '') === self::UNKNOWN_PROJECT_MODULE) {
            return $this->jsonRpcError($payload, -32003, 'MCP resource access denied.', 403);
        }

        // Notes resource space/page ownership & org isolation.
        $noteSpaceId = (int) ($scope['note_space_id'] ?? 0);
        if ($noteSpaceId < 1 && preg_match('~\Ashd://notes/spaces/(\d+)(?:/|\z)~i', $uri, $m) === 1) {
            $noteSpaceId = (int) $m[1];
        }
        if ($noteSpaceId > 0) {
            $space = NoteSpace::query()->find($noteSpaceId);
            $notePageId = (int) ($scope['note_page_id'] ?? 0);
            $page = $notePageId > 0 ? NotePage::query()->find($notePageId) : null;
            if (! $space instanceof NoteSpace || ($notePageId > 0 && (! $page instanceof NotePage || (int) $page->space_id !== (int) $space->id))) {
                return $this->jsonRpcError($payload, -32003, 'MCP resource access denied.', 403);
            }
            if ($error = $this->mcpValidateNoteSpaceOwnership($payload, $user, $space, $page, 'notes.read')) {
                return $error;
            }
        }

        // Tasks realtime/resource project ownership & visibility.
        if (($scope['project_reference_module'] ?? '') === 'tasks' && ! empty($scope['project_id'])) {
            $taskProjectId = trim((string) $scope['project_id']);
            if (! ctype_digit($taskProjectId) || (int) $taskProjectId < 1) {
                return $this->jsonRpcError($payload, -32003, 'MCP resource access denied.', 403);
            }
            $taskProject = TaskProject::query()->find((int) $taskProjectId);
            if (! $taskProject instanceof TaskProject) {
                return $this->jsonRpcError($payload, -32003, 'MCP resource access denied.', 403);
            }
            if ($error = $this->mcpValidateTaskProjectOwnership($payload, $user, $taskProject)) {
                return $error;
            }
        }

        // AirBase resource maintenance gate.
        $airBaseIdentifier = trim((string) ($scope['base_code'] ?? ''));
        if ($airBaseIdentifier === '' && ($scope['module'] ?? '') === 'airbase') {
            $airBaseIdentifier = trim((string) ($scope['project'] ?? ''));
        }
        if ($airBaseIdentifier !== '') {
            $context = app(\App\Services\AirBase\Infrastructure\AirBaseContextResolver::class)
                ->resolve(request(), $airBaseIdentifier);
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

        return $this->mcpScopeObjectDomainError($payload, $user, $scope, $module, '', []);
    }

    /** @return array{status:int,body:string}|null */
    private function mcpTasksObjectDomainError(array $payload, ShdUser $user, string $tool, array $arguments, string $module): ?array
    {
        if ($tool === 'shd_task_action' && in_array(($arguments['action'] ?? null), ['timer-start', 'time-entry-create'], true)) {
            return $this->jsonRpcError($payload, -32602, 'Use the Time Tracking tools with an intent ID.', 422);
        }
        $isTasksTool = trim($module) === 'tasks' || $this->mcpToolModule($tool, $arguments) === 'tasks';
        if (! $isTasksTool) {
            return null;
        }
        $taskProject = $this->mcpTaskProjectFromArguments($arguments);
        if ($taskProject === false) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }
        if ($taskProject instanceof TaskProject) {
            return $this->mcpValidateTaskProjectOwnership($payload, $user, $taskProject);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpValidateTaskProjectOwnership(array $payload, ShdUser $user, TaskProject $taskProject): ?array
    {
        $organizationId = (int) (app(CurrentOrganizationResolver::class)->currentOrganizationId($user, request()) ?? 0);
        if ($organizationId < 1 || (int) ($taskProject->organization_id ?? 0) !== $organizationId) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }
        $tasksAccess = app(TasksAccessService::class);
        if ($taskProject->isPersonal()) {
            return $tasksAccess->isPersonalProjectOwner($user, $taskProject)
                ? null
                : $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }
        if (! $tasksAccess->canViewProjectForUser($taskProject, $user)) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpNotesObjectDomainError(array $payload, ShdUser $user, string $tool, array $arguments, string $module): ?array
    {
        $operation = $this->mcpNotesOperation($tool, $arguments);
        $isNotesTool = $operation !== null || trim($module) === 'notes' || $this->mcpToolModule($tool, $arguments) === 'notes';
        $hasNoteSpaceArg = (int) ($arguments['note_space_id'] ?? 0) > 0;
        if (! $isNotesTool && ! $hasNoteSpaceArg) {
            return null;
        }

        $idKeys = ['space_id', 'note_space_id', 'space', 'page_id', 'source_page_id', 'page', 'collection_id', 'collection', 'database_id', 'database', 'revision_id', 'revision', 'template_id', 'template', 'attachment_id', 'attachment', 'link_id', 'link'];
        $hasExplicitObjectId = false;
        foreach ($idKeys as $key) {
            if ((int) ($arguments[$key] ?? 0) > 0) {
                $hasExplicitObjectId = true;
                break;
            }
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpNotesSubject($tool, $arguments, is_array($scope) ? $scope : []);
        if ($hasExplicitObjectId && $subject === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }
        if (in_array($tool, ['shd_get_note_audio_transcription', 'shd_retry_note_audio_transcription', 'shd_delete_note_audio_transcription'], true) && ! $subject instanceof NoteSpace) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }

        $page = null;
        $space = null;
        if ($subject instanceof NoteSpace) {
            $space = $subject;
        } elseif ($subject instanceof NotePage) {
            $page = $subject;
            $space = $subject->space;
        } elseif ($subject instanceof NotePageRevision || $subject instanceof NoteAttachment) {
            $page = $subject->page;
            $space = $page?->space;
        } elseif ($subject instanceof NoteCollection || $subject instanceof NoteDatabase || $subject instanceof NoteTemplate || $subject instanceof NotePublicLink) {
            $space = $subject->space;
        }

        if ($space instanceof NoteSpace) {
            return $this->mcpValidateNoteSpaceOwnership($payload, $user, $space, $page, $operation ?? 'notes.read');
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpValidateNoteSpaceOwnership(array $payload, ShdUser $user, NoteSpace $space, ?NotePage $page, string $operation): ?array
    {
        $organizations = app(CurrentOrganizationResolver::class);
        $organizationId = (int) ($organizations->currentOrganizationId($user, request()) ?? 0);
        if ($organizationId < 1 || (int) $space->organization_id !== $organizationId) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }
        if ((string) $space->scope === 'project' && trim((string) ($space->project_code ?? '')) !== ''
            && ! $organizations->userCanAccessProject($user, (string) $space->project_code)) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }
        if ((string) $space->scope === 'personal') {
            $isOwner = (int) ($space->owner_user_id ?? 0) === (int) $user->getKey();
            if ($isOwner) {
                return null;
            }
            if ($page instanceof NotePage && $page->exists && (int) $page->space_id === (int) $space->id) {
                $role = (string) NotePageMember::query()
                    ->where('page_id', $page->id)
                    ->where('user_id', $user->getKey())
                    ->value('role');
                $allowed = match ($operation) {
                    'notes.edit', 'notes.delete' => $role === 'editor',
                    'notes.read' => in_array($role, NotePageMember::ROLES, true),
                    default => false,
                };
                if ($allowed) {
                    return null;
                }
            }

            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpFilesObjectDomainError(array $payload, string $tool, array $arguments): ?array
    {
        if ($tool === 'shd_delete_personal_files' && ($arguments['confirm'] ?? false) !== true) {
            return $this->jsonRpcError($payload, -32602, 'Confirmation is required.', 422);
        }
        if (in_array($tool, [
            'shd_list_entity_media_references', 'shd_attach_entity_media_reference', 'shd_detach_entity_media_reference',
            'shd_list_entity_root_media_references', 'shd_attach_entity_root_media_reference', 'shd_detach_entity_root_media_reference',
        ], true)) {
            $scope = $this->mcpToolProjectScope($tool, $arguments);
            $ownerProject = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
            if ($ownerProject === '') {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
            request()->attributes->set('mcp_media_reference_owner_project', $ownerProject);
        }

        return null;
    }

    /**
     * Validate project/entity existence, org/project isolation, personal agent namespaces,
     * and controller MCP toggles without repeating general RBAC/ACL evaluation.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $arguments
     * @return array{status:int,body:string}|null
     */
    private function mcpScopeObjectDomainError(array $payload, ShdUser $user, array $scope, string $module, string $tool, array $arguments): ?array
    {
        if (($scope['module'] ?? '') === self::UNKNOWN_PROJECT_MODULE) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        $requiredModule = trim((string) ($scope['module'] ?? '')) ?: trim($module);
        $referenceModule = trim((string) ($scope['project_reference_module'] ?? $requiredModule));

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
            return $this->jsonRpcError($payload, -32003, 'Project access denied.', 403);
        }

        $project = null;
        $organizations = app(CurrentOrganizationResolver::class);
        $currentOrgId = (int) ($organizations->currentOrganizationId($user, request()) ?? 0);
        foreach ($projectReferences as $reference) {
            if ($referenceModule === 'agents' && ($reference['kind'] ?? '') === 'code'
                && \App\Services\Agent\AgentAclService::isPersonalProjectCode((string) ($reference['value'] ?? ''))) {
                $personalAllowed = $this->authorizePersonalSshCredentialTarget($user, (string) $reference['value'], $tool, $arguments)
                    || app(\App\Mcp\Catalog\AgentMcpTerminalToolCatalogProvider::class)->authorizePersonalTarget($tool, $arguments, request())
                    || app(\App\Mcp\Catalog\AgentNetworkDiagnosticsToolCatalogProvider::class)->authorizePersonalTarget($tool, $arguments, request())
                    || app(\App\Mcp\Catalog\AgentRemoteAccessToolCatalogProvider::class)->authorizePersonalTarget($tool, $arguments, request())
                    || app(\App\Mcp\Catalog\AgentDockerToolCatalogProvider::class)->authorizePersonalTarget($tool, $arguments, request())
                    || app(\App\Mcp\Catalog\AgentControllerConfigToolCatalogProvider::class)->authorizePersonalTarget($tool, $arguments, request());
                if (! $personalAllowed) {
                    return $this->jsonRpcError($payload, -32003, 'Project access denied.', 403);
                }
                continue;
            }

            $organizationTaskProject = in_array($referenceModule, ['tasks', 'time-tracking'], true)
                ? $this->mcpOrganizationTaskProjectReference($user, $reference, $referenceModule === 'time-tracking')
                : null;
            if ($organizationTaskProject === true) {
                continue;
            }
            $candidate = $organizationTaskProject === false ? null : $this->mcpProjectReference(
                (string) ($reference['kind'] ?? ''),
                (string) ($reference['value'] ?? ''),
                $referenceModule,
            );
            if (! $candidate instanceof ProjectRepo
                || ($currentOrgId > 0 && (int) $candidate->organization_id !== $currentOrgId)
                || ! $organizations->userCanAccessProject($user, $candidate)) {
                return $this->jsonRpcError($payload, -32003, 'Project access denied.', 403);
            }
            if (! $project instanceof ProjectRepo || ($reference['kind'] ?? '') === 'code') {
                $project = $candidate;
            }
        }

        $controllerId = trim((string) ($scope['controller'] ?? ''));
        if ($controllerId !== '') {
            if (! $project instanceof ProjectRepo) {
                return $this->jsonRpcError($payload, -32003, 'Controller access denied.', 403);
            }

            return $this->mcpControllerToggleErrorForProject($payload, trim((string) ($scope['tool'] ?? $tool)), $controllerId, $project);
        }

        return null;
    }

    /**
     * Object/domain-only controller MCP toggle check (no general ACL re-entry).
     *
     * @return array{status:int,body:string}|null
     */
    private function mcpControllerToggleError(array $payload, string $module): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }
        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $scope = $this->mcpToolProjectScope($tool, is_array($arguments) ? $arguments : []);
        if ($scope === null) {
            return null;
        }
        $controllerId = trim((string) ($scope['controller'] ?? ''));
        if ($controllerId === '') {
            return null;
        }
        $requiredModule = trim((string) ($scope['module'] ?? '')) ?: trim($module);
        $referenceModule = trim((string) ($scope['project_reference_module'] ?? $requiredModule));
        $project = null;
        $projectCode = trim((string) ($scope['project'] ?? ''));
        if ($projectCode !== '') {
            $project = $this->mcpProjectReference('code', $projectCode, $referenceModule);
        } elseif (($projectId = trim((string) ($scope['project_id'] ?? ''))) !== '') {
            $project = $this->mcpProjectReference('id', $projectId, $referenceModule);
        }
        if (! $project instanceof ProjectRepo) {
            return null;
        }

        $scopeTool = trim((string) ($scope['tool'] ?? $tool));

        return $this->mcpControllerToggleErrorForProject($payload, $scopeTool, $controllerId, $project);
    }

    /** @return array{status:int,body:string}|null */
    private function mcpControllerToggleErrorForProject(array $payload, string $scopeTool, string $controllerId, ProjectRepo $project): ?array
    {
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

        return null;
    }

}
