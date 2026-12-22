<?php

namespace App\Http\Controllers\Api;

use App\Services\Discussions\EmbeddedDiscussionAccessResolver;

trait McpToolProjectScope
{
    /** @return array{project:string,controller?:string,module?:string,feature?:string,tool?:string,project_id?:string,project_ids?:list<string>,project_reference_module?:string,project_required?:bool,modules?:list<string>}|null */
    private function mcpToolProjectScope(string $tool, array $arguments): ?array
    {
        if (str_starts_with(strtolower(trim($tool)), 'shd_calls_')) {
            // Calls owns session visibility and applies each export destination's ACL.
            return null;
        }

        $projectKeys = ['project_code', 'project'];
        $projectArgument = $this->mcpScopeArgument(
            $arguments,
            $projectKeys,
            ! str_starts_with(strtolower($tool), 'shd_render_'),
        );
        if ($tool === 'shd_create_file_action' && ! $projectArgument['present']) {
            $fileActionPayload = is_array($arguments['payload'] ?? null) ? $arguments['payload'] : [];
            if (array_key_exists('project_code', $fileActionPayload) || array_key_exists('project', $fileActionPayload)) {
                $projectArgument = [
                    'present' => true,
                    'value' => trim((string) ($fileActionPayload['project_code'] ?? $fileActionPayload['project'] ?? '')),
                ];
            }
        }
        if ($projectArgument['present']
            && ctype_digit(trim((string) $projectArgument['value']))
            && ! array_key_exists('project_code', $arguments)
            && $this->mcpToolModule($tool, $arguments) === 'tasks') {
            // Forwarded Tasks tools address a task project by numeric id in `project`;
            // it is a task project reference, not an SHD project code.
            $arguments['task_project_id'] ??= (int) $projectArgument['value'];
            $projectArgument = ['present' => false, 'value' => ''];
        }
        $entityScope = $this->mcpEntityProjectScope($tool, $arguments);
        $entityScopePresent = is_array($entityScope);
        $entityScopeConflict = false;
        if (is_array($entityScope)) {
            $entityProject = trim((string) ($entityScope['project'] ?? ''));
            $argumentProject = trim((string) ($projectArgument['value'] ?? ''));
            if ($argumentProject !== '' && $entityProject !== '' && strcasecmp($argumentProject, $entityProject) !== 0) {
                $entityScopeConflict = true;
            } elseif ($entityProject !== '') {
                $projectArgument = ['present' => true, 'value' => $entityProject];
            } elseif ((bool) ($entityScope['project_required'] ?? false)) {
                $projectArgument = ['present' => true, 'value' => ''];
            }
        }
        $isGiteaTool = str_contains($tool, 'gitea');
        // Finance settings use project_id for a standalone Finance row, not a
        // ProjectRepo reference. Docker Compose tools use project_id for the
        // Compose stack identifier while passing the SHD project in `project`.
        $ignoreProjectIdArgument = in_array($tool, [
            'shd_save_finance_project',
            'shd_delete_finance_project',
            'shd_agents_docker_compose_status',
            'shd_agents_docker_compose_validate',
            'shd_agents_docker_compose_action',
        ], true);
        $projectIds = $isGiteaTool
            ? []
            : $this->mcpScopeValues($arguments, [
                ...($ignoreProjectIdArgument ? [] : ['project_id']),
                'project_ids',
                'target_project_id',
                'target_project_ids',
                'linked_project_ids',
            ]);
        $dashboardsProjectTool = app(\App\Services\Dashboards\DashboardsMcpToolPolicy::class)->isProjectScoped($tool);
        $scopeModules = [];
        $projectReferenceModule = '';
        // These commissioning workflow routes use the Tasks project identifier,
        // not the numeric identifier of the enclosing SHD project.
        if (in_array($tool, [
            'shd_list_task_qc_templates', 'shd_create_task_qc_template',
            'shd_list_field_review_queue', 'shd_get_field_plan_fact_summary',
            'shd_list_commissioning_scopes', 'shd_preview_commissioning_scope',
            'shd_create_commissioning_scope',
        ], true)) {
            $projectReferenceModule = 'tasks';
        }
        $taskProjectIds = $this->mcpScopeValues($arguments, ['task_project_id']);
        if ($taskProjectIds !== []) {
            $projectIds = array_values(array_unique([...$projectIds, ...$taskProjectIds]));
            $projectReferenceModule = 'tasks';
            $scopeModules[] = 'tasks';
        }
        $controllerArgument = strtolower(trim($tool)) === 'shd_agents_create_controller' ? ['present' => false, 'value' => ''] : $this->mcpScopeArgument($arguments, ['controller', 'controller_id']);
        $hasProjectArgument = $projectArgument['present'];
        $project = $projectArgument['value'];
        $unknownScopedContext = $entityScopeConflict;
        $noteSpaceIds = $this->mcpScopeValues($arguments, ['note_space_id']);
        if ($noteSpaceIds !== []) {
            $noteScope = $this->mcpNoteSpaceProjectScope((int) $noteSpaceIds[0]);
            $scopeModules[] = 'notes';
            if (! (bool) ($noteScope['known'] ?? false)) {
                $unknownScopedContext = true;
            } elseif (trim((string) ($noteScope['project'] ?? '')) !== '') {
                $noteProject = trim((string) $noteScope['project']);
                if ($project !== '' && strcasecmp($project, $noteProject) !== 0) {
                    $unknownScopedContext = true;
                } elseif ($project === '') {
                    $project = $noteProject;
                    $hasProjectArgument = true;
                }
            }
        }
        $controller = $controllerArgument['value'];
        if ($project === '' && $controller !== '') {
            $project = trim((string) ($arguments['project'] ?? ''));
        }
        $sourceTool = in_array($tool, [
            'shd_get_controller_source_inventory',
            'shd_get_controller_source_capabilities',
            'shd_get_controller_live_state',
            'shd_get_home_topology',
            'shd_get_controller_source_history',
            'shd_get_controller_state_statistics',
            'shd_get_controller_history_capabilities',
            'shd_get_controller_series_comparison',
            'shd_get_controller_telemetry_health',
            'shd_get_project_telemetry_health',
            'shd_get_controller_audit',
            'shd_get_home_live_state',
            'shd_execute_controller_command',
            'shd_preview_controller_command',
            'shd_execute_controller_batch_command',
            'shd_get_controller_device_profile',
            'shd_update_controller_device_profile',
            'shd_get_controller_health',
            'shd_get_controller_system_health',
            'shd_get_controller_expert_settings_schema',
            'shd_get_controller_expert_settings',
            'shd_update_controller_expert_settings',
        ], true) || str_contains($tool, 'wb_rule') || str_contains($tool, 'loxone') || str_contains($tool, 'stations') || str_contains($tool, 'alice_wb_') || str_contains($tool, 'alice_notify');
        $integrationModule = $sourceTool
            || str_contains($tool, 'dashboards')
            || str_contains($tool, 'voice_agent')
            || str_contains($tool, 'homekit')
            || str_contains($tool, 'alice');
        $controllerModule = is_array($entityScope)
            ? trim((string) ($entityScope['module'] ?? ''))
            : $this->mcpToolModule($tool, $arguments);
        if (! $entityScopePresent && $controllerModule === 'discussions') {
            $discussionModule = app(EmbeddedDiscussionAccessResolver::class)
                ->moduleForName((string) ($arguments['module'] ?? ''));
            if ($discussionModule !== null) {
                $controllerModule = $discussionModule;
            }
        }
        $feature = match (true) {
            str_contains($tool, 'dashboards') => 'dashboards',
            str_contains($tool, 'voice_agent') => 'voice_agent',
            str_contains($tool, 'homekit') => 'homekit',
            str_contains($tool, 'alice') => 'alice',
            default => '',
        };
        if ($sourceTool) {
            $controllerModule = 'controller-integrations';
        } elseif ($feature !== '') {
            $controllerModule = match ($feature) {
                'voice_agent' => 'voice-agent',
                default => $feature,
            };
        }
        $globalScopeTool = in_array($tool, ['shd_get_audit_history', 'shd_mcp_health_check', 'shd_search', 'shd_search_universal'], true);
        if (! $sourceTool && ! $hasProjectArgument && $projectIds === [] && $scopeModules === [] && ($project === '' || $controller === '') && ! $globalScopeTool && ! $entityScopePresent && ! $dashboardsProjectTool) {
            return null;
        }
        if ($project === '' && ! $sourceTool && ! $hasProjectArgument && $projectIds === [] && $scopeModules === [] && ! $globalScopeTool && ! $entityScopePresent && ! $dashboardsProjectTool) {
            return null;
        }
        if (($hasProjectArgument || $projectIds !== []) && $controllerModule === '' && ! $globalScopeTool) {
            // Project-scoped tools must have an explicit canonical module
            // boundary. Failing closed here prevents an unregistered
            // forwarded tool from reaching an API provider with only
            // global MCP authorization.
            $controllerModule = self::UNKNOWN_PROJECT_MODULE;
        }
        if ($unknownScopedContext) {
            $controllerModule = self::UNKNOWN_PROJECT_MODULE;
        }

        if ($tool === 'shd_search') {
            $scopeModules = [...$scopeModules, ...$this->mcpSearchModules($arguments)];
        }
        $projectRequired = $sourceTool || $hasProjectArgument || $projectIds !== [] || $controller !== '' || $dashboardsProjectTool;

        return [
            'project' => $project,
            ...($projectIds !== [] ? ['project_ids' => $projectIds] : []),
            ...($projectIds !== [] ? ['project_id' => $projectIds[0]] : []),
            ...($projectReferenceModule !== '' ? ['project_reference_module' => $projectReferenceModule] : []),
            'project_required' => $projectRequired,
            ...($controller !== '' ? ['controller' => $controller] : []),
            ...($controllerModule !== '' ? ['module' => $controllerModule] : []),
            ...($scopeModules !== [] ? ['modules' => $scopeModules] : []),
            ...($feature !== '' ? ['feature' => $feature] : []),
            'tool' => $tool,
        ];
    }

}
