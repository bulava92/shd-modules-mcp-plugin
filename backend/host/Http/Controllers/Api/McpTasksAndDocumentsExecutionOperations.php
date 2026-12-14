<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Api\McpAccessToken;
use App\Models\Api\McpOauthToken;
use App\Models\Agents\ProjectControllerModel;
use App\Models\Crm\CrmActivity;
use App\Models\Crm\CrmCompany;
use App\Models\Crm\CrmContact;
use App\Models\Crm\CrmEntityLink;
use App\Models\Crm\CrmDeal;
use App\Models\Crm\CrmLead;
use App\Models\Crm\CrmNote;
use App\Models\Crm\CrmReminder;
use App\Models\Documents\DocumentContract;
use App\Models\Discussions\DiscussionAttachment;
use App\Models\Discussions\DiscussionChannel;
use App\Models\Discussions\DiscussionMessage;
use App\Models\Discussions\DiscussionTopic;
use App\Models\Finance\FinanceProject;
use App\Models\Finance\FinanceAttachment;
use App\Models\Finance\FinanceDocument;
use App\Models\Finance\FinancePayment;
use App\Models\Inventory\InventoryAsset;
use App\Models\Inventory\InventoryAssetAssignment;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryLocation;
use App\Models\Inventory\InventoryMovement;
use App\Models\Inventory\InventoryProcurementLine;
use App\Models\Inventory\InventoryProcurementRequest;
use App\Models\Inventory\InventoryProcurementShipment;
use App\Models\Inventory\InventoryReservation;
use App\Models\Inventory\InventoryStocktake;
use App\Models\Inventory\InventoryAssetMaintenance;
use App\Models\Notes\NoteAttachment;
use App\Models\Notes\NoteCollection;
use App\Models\Notes\NoteDatabase;
use App\Models\Notes\NoteDatabaseRecord;
use App\Models\Notes\NoteDatabaseProperty;
use App\Models\Notes\NoteDatabaseView;
use App\Models\Notes\NotePage;
use App\Models\Notes\NotePageRevision;
use App\Models\Notes\NotePublicLink;
use App\Models\Notes\NoteSpace;
use App\Models\Notes\NoteTemplate;
use App\Models\Projects\ProjectRepo;
use App\Models\Proposals\ProposalRequest;
use App\Models\Scheduling\SchedulingBooking;
use App\Models\Scheduling\SchedulingBookingLink;
use App\Models\Tasks\Task;
use App\Models\Tasks\TaskProject;
use App\Models\Users\ShdUser;
use App\Services\Audit\SystemActivityLogService;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\CapabilityRegistry;
use App\Services\AirBase\AirBaseAccessService;
use App\Services\AirBase\Infrastructure\AirBaseContextResolver;
use App\Services\AirBase\Runtime\AirBaseCatalogService;
use App\Services\Crm\CrmAccessService;
use App\Services\Discussions\DiscussionAccessService;
use App\Services\Discussions\EmbeddedDiscussionAccessResolver;
use App\Services\Finance\FinanceAccessService;
use App\Services\Files\FilesAccessService;
use App\Services\Inventory\InventoryAccessService;
use App\Services\Notes\NoteAccessService;
use App\Services\Proposals\ProposalAccessService;
use App\Services\Scheduling\SchedulingAccessService;
use App\Services\Services\ServicesAccessService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Tasks\TasksAccessService;
use App\Services\ShortLinks\ShortLinkRegistryService;
use App\Support\Api\ApiV1Envelope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

trait McpTasksAndDocumentsExecutionOperations
{

    /** @return array{status:int,body:string}|null */
    private function mcpTasksOperationError(array $payload, string $module = ''): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($tool === 'shd_task_action' && in_array(($arguments['action'] ?? null), ['timer-start', 'time-entry-create'], true)) {
            return $this->jsonRpcError($payload, -32602, 'Use the Time Tracking tools with an intent ID.', 422);
        }
        $operation = $this->mcpTasksOperation($tool, $arguments);
        $isTasksTool = trim($module) === 'tasks'
            || $this->mcpToolModule($tool, $arguments) === 'tasks';
        if (! $isTasksTool) {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $taskProject = $this->mcpTaskProjectFromArguments($arguments);
        if ($taskProject instanceof TaskProject && $taskProject->isPersonal()) {
            // Personal task projects are owner-only, like personal Notes spaces:
            // module access is enough for the owner, nobody else passes.
            return app(TasksAccessService::class)->isPersonalProjectOwner($user, $taskProject)
                && $this->mcpCanonicalOperationAllowed($user, 'tasks.read')
                ? null
                : $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpTasksSubject($arguments, is_array($scope) ? $scope : []);
        if (! $this->mcpCanonicalOperationAllowed($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        return null;
    }

    private function mcpTasksOperation(string $tool, array $arguments): ?string
    {
        if ($tool === 'shd_create_task_project'
            && (string) ($arguments['project_type'] ?? '') === TaskProject::TYPE_PERSONAL) {
            // A personal project is owner-only; module access is enough to create one.
            return 'tasks.read';
        }
        if ($tool === 'shd_task_action') {
            return match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'delete' => 'tasks.delete',
                'archive' => 'tasks.manage',
                'restore' => 'tasks.manage',
                'comment' => 'tasks.comment',
                default => 'tasks.edit',
            };
        }
        if ($tool === 'shd_bulk_update_tasks') {
            return match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'delete' => 'tasks.delete',
                'archive' => 'tasks.manage',
                default => 'tasks.edit',
            };
        }

        $operationGroups = [
            'tasks.edit' => [
                'shd_create_task_project',
                'shd_create_task_goal',
                'shd_update_task_goal',
                'shd_delete_task_goal',
                'shd_create_task_portfolio',
                'shd_update_task_portfolio',
                'shd_sync_task_portfolio_projects',
                'shd_save_task_import_template',
                'shd_upload_task_attachment',
                'shd_delete_task_attachment',
                'shd_update_task_form',
                'shd_assign_task_to_sprint',
                'shd_delete_task_template',
                'shd_publish_task_form',
                'shd_revoke_task_form',
                'shd_update_task_project_presence',
                'shd_leave_task_project_presence',
                'shd_create_task_project_status_update',
                'shd_create_task_portfolio_status_update',
                'shd_submit_task_form',
                'shd_retry_task_form_submission',
                'shd_submit_task_timesheet',
                'shd_review_task_timesheet',
                'shd_reassign_task_resource',
                'shd_run_task_portfolio_automation_rule',
                'shd_retry_task_portfolio_automation_log',
                'shd_run_task_automation_rule',
                'shd_retry_task_automation_log',
                'shd_request_task_approval',
                'shd_resolve_task_approval',
                'shd_start_time_tracker',
                'shd_pause_time_tracker',
                'shd_stop_time_tracker',
                'shd_log_time_entry',
                'shd_update_my_time_entry',
                'shd_delete_my_time_entry',
                'shd_create_task',
                'shd_tasks_create_from_form',
                'shd_create_task_form',
                'shd_update_task',
                'shd_update_task_status',
                'shd_duplicate_task',
                'shd_move_task',
                'shd_create_task_checklist_item',
                'shd_update_task_checklist_item',
                'shd_reorder_task_checklists',
                'shd_create_task_checklist_group',
                'shd_update_task_checklist_group',
                'shd_create_task_checklist_template',
                'shd_update_task_checklist_template',
                'shd_apply_task_checklist_template',
                'shd_add_task_dependency',
                'shd_create_task_work_report',
                'shd_update_task_work_report',
                'shd_submit_task_work_report',
                'shd_withdraw_task_work_report',
                'shd_record_task_qc_check',
            ],
            'tasks.comment' => [
                'shd_add_task_comment',
                'shd_create_task_attachment_annotation',
                'shd_update_task_attachment_annotation',
                'shd_resolve_task_attachment_annotation',
                'shd_delete_task_attachment_annotation',
            ],
            'tasks.delete' => [
                'shd_delete_task_import_template',
                'shd_delete_task',
                'shd_delete_task_checklist_item',
                'shd_delete_task_checklist_group',
                'shd_delete_task_checklist_template',
                'shd_delete_task_dependency',
            ],
            'tasks.manage' => [
                'shd_update_task_project_settings',
                'shd_archive_task_project',
                'shd_restore_task_project',
                'shd_delete_task_project',
                'shd_create_task_status',
                'shd_update_task_status_definition',
                'shd_delete_task_status',
                'shd_add_task_project_member',
                'shd_remove_task_project_member',
                'shd_create_task_custom_field',
                'shd_update_task_custom_field',
                'shd_delete_task_custom_field',
                'shd_create_task_sprint',
                'shd_update_task_sprint',
                'shd_create_task_template',
                'shd_create_task_view',
                'shd_update_task_view',
                'shd_delete_task_view',
                'shd_create_task_tag',
                'shd_delete_task_tag',
                'shd_archive_task',
                'shd_archive_task_form',
                'shd_archive_task_automation_rule',
                'shd_archive_task_portfolio_automation_rule',
                'shd_create_task_project_member',
                'shd_update_task_project_member',
                'shd_delete_task_project_member',
                'shd_create_task_project_announcement',
                'shd_delete_task_project_announcement',
                'shd_update_task_project_workload_settings',
                'shd_update_task_portfolio_workload_settings',
                'shd_create_task_portfolio_member',
                'shd_update_task_portfolio_member',
                'shd_delete_task_portfolio_member',
                'shd_create_task_portfolio_automation_rule',
                'shd_update_task_portfolio_automation_rule',
                'shd_duplicate_task_portfolio_automation_rule',
                'shd_create_task_automation_rule',
                'shd_update_task_automation_rule',
                'shd_duplicate_task_automation_rule',
                'shd_install_task_automation_template',
                'shd_install_task_automation_bundle',
                'shd_create_task_approval_route',
                'shd_review_task_work_report',
                'shd_create_task_qc_template',
            ],
            'tasks.audit' => [
                'shd_list_task_activity',
                'shd_list_task_audit',
                'shd_list_task_automation_logs',
                'shd_list_task_portfolio_automation_logs',
                'shd_export_task_time_report',
            ],
            'tasks.read' => [
                'shd_render_tasks_widget',
                'shd_render_task_kanban_widget',
                'shd_list_tasks',
                'shd_list_my_tasks',
                'shd_list_task_inbox',
                'shd_list_task_projects',
                'shd_list_task_project_announcements',
                'shd_list_task_project_members',
                'shd_list_task_project_status_updates',
                'shd_list_task_forms',
                'shd_get_task_form',
                'shd_list_task_form_submissions',
                'shd_get_task_project_meta',
                'shd_get_task',
                'shd_list_task_comments',
                'shd_list_task_attachments',
                'shd_download_task_attachment',
                'shd_list_task_attachment_annotations',
                'shd_list_task_time_entries',
                'shd_get_task_timer',
                'shd_get_time_tracking_state',
                'shd_list_my_time_entries',
                'shd_search_time_targets',
                'shd_get_my_activity_summary',
                'shd_get_task_workload',
                'shd_get_task_capacity',
                'shd_get_task_utilization',
                'shd_get_task_time_report',
                'shd_list_task_timesheets',
                'shd_get_task_budget_summary',
                'shd_list_task_checklists',
                'shd_list_task_checklist_templates',
                'shd_list_task_dependencies',
                'shd_list_task_templates',
                'shd_list_task_portfolios',
                'shd_list_task_portfolio_members',
                'shd_list_task_portfolio_status_updates',
                'shd_list_task_portfolio_automation_rules',
                'shd_preview_task_portfolio_automation_rule',
                'shd_list_task_goals',
                'shd_list_task_automation_templates',
                'shd_list_task_automation_bundles',
                'shd_list_task_automation_rules',
                'shd_list_task_approval_routes',
                'shd_preview_task_automation_rule',
                'shd_list_task_view_shares',
                'shd_list_task_work_reports',
                'shd_get_task_work_report',
                'shd_list_task_qc_templates',
                'shd_list_field_review_queue',
                'shd_get_field_plan_fact_summary',
            ],
        ];
        foreach ($operationGroups as $operation => $tools) {
            if (in_array($tool, $tools, true)) {
                return $operation;
            }
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpTimeTrackingOperationError(array $payload, string $module = ''): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operations = $this->mcpTimeTrackingOperations($tool);
        $isTimeTrackingTool = trim($module) === 'time-tracking'
            || $this->mcpToolModule($tool, $arguments) === 'time-tracking';
        if (! $isTimeTrackingTool) {
            return null;
        }
        if ($operations === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        foreach ($operations as $operation) {
            if ($this->mcpCanonicalOperationAllowed($user, $operation)) {
                return null;
            }
        }

        return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
    }

    /** @return list<string>|null */
    private function mcpTimeTrackingOperations(string $tool): ?array
    {
        $readOps = [
            'time-tracking.read',
            'time-tracking.edit',
            'time-tracking.approve',
            'time-tracking.rates',
            'time-tracking.billing',
            'time-tracking.reports',
            'tasks.read',
        ];
        $editOps = [
            'time-tracking.edit',
            'time-tracking.approve',
            'tasks.edit',
        ];

        return match (strtolower(trim($tool))) {
            'shd_get_time_tracking_state',
            'shd_list_my_time_entries',
            'shd_search_time_targets',
            'shd_get_my_activity_summary',
            'shd_get_my_day_time_overview',
            'shd_get_weekly_timesheet',
            'shd_get_time_budgets',
            'shd_get_time_report',
            'shd_get_live_team_timers',
            'shd_get_estimate_time_fact',
            'shd_get_my_activity_settings',
            'shd_channel_time_day' => $readOps,
            'shd_start_time_tracker',
            'shd_pause_time_tracker',
            'shd_stop_time_tracker',
            'shd_log_time_entry',
            'shd_update_my_time_entry',
            'shd_delete_my_time_entry',
            'shd_find_time_operation',
            'shd_channel_time_preview',
            'shd_channel_time_apply',
            'shd_upsert_timesheet_cell',
            'shd_submit_weekly_timesheet',
            'shd_set_my_activity_tracking',
            'shd_clear_my_activity' => $editOps,
            'shd_list_team_timesheets' => ['time-tracking.approve', 'time-tracking.reports'],
            'shd_review_weekly_timesheet' => ['time-tracking.approve'],
            'shd_save_time_budget' => ['time-tracking.rates', 'time-tracking.approve', 'time-tracking.billing'],
            'shd_list_time_rates',
            'shd_save_time_rate' => ['time-tracking.rates'],
            'shd_preview_time_billing',
            'shd_handoff_time_billing' => ['time-tracking.billing'],
            'shd_hr_workday_action' => ['hr.self', 'time-tracking.read'],
            default => null,
        };
    }

    /**
     * Resolves the task project addressed by a Tasks tool call: task_id/task,
     * project_id/task_project_id, or a numeric `project` (forwarded Tasks tools
     * address task projects by id). Returns false for an invalid or unknown
     * reference and null when the call is not scoped to a task project.
     */
    private function mcpTaskProjectFromArguments(array $arguments): TaskProject|false|null
    {
        $taskIdentifier = $this->mcpScopeArgument($arguments, ['task_id', 'task']);
        if ($taskIdentifier['present']) {
            $taskId = trim((string) $taskIdentifier['value']);
            if ($taskId === '' || ! ctype_digit($taskId) || (int) $taskId < 1) {
                return false;
            }
            $task = Task::query()->with('project')->find((int) $taskId);

            return $task instanceof Task && $task->project instanceof TaskProject ? $task->project : false;
        }

        $projectIdentifier = $this->mcpScopeArgument($arguments, ['project_id', 'task_project_id']);
        if (! $projectIdentifier['present']) {
            $projectIdentifier = $this->mcpScopeArgument($arguments, ['project']);
            if (! $projectIdentifier['present'] || ! ctype_digit(trim((string) $projectIdentifier['value']))) {
                // Forwarded configuration tools address a project-owned record instead.
                foreach ([
                    'status' => \App\Models\Tasks\TaskStatus::class,
                    'tag' => \App\Models\Tasks\TaskTag::class,
                    'field' => \App\Models\Tasks\TaskCustomField::class,
                    'sprint' => \App\Models\Tasks\TaskSprint::class,
                    'view' => \App\Models\Tasks\TaskView::class,
                    'member' => \App\Models\Tasks\TaskProjectMember::class,
                ] as $key => $modelClass) {
                    $recordIdentifier = $this->mcpScopeArgument($arguments, [$key], false);
                    if (! $recordIdentifier['present']) {
                        continue;
                    }
                    $recordId = trim((string) $recordIdentifier['value']);
                    if ($recordId === '' || ! ctype_digit($recordId) || (int) $recordId < 1) {
                        // `status` and `view` are also plain values (status update state, presence view).
                        continue;
                    }
                    $projectId = (int) ($modelClass::query()->whereKey((int) $recordId)->value('project_id') ?? 0);
                    if ($projectId < 1) {
                        // Organization-level views have no task project.
                        return $key === 'view' ? null : false;
                    }

                    return TaskProject::query()->find($projectId) ?: false;
                }

                return null;
            }
        }
        $projectId = trim((string) $projectIdentifier['value']);
        if ($projectId === '' || ! ctype_digit($projectId) || (int) $projectId < 1) {
            return false;
        }

        return TaskProject::query()->find((int) $projectId) ?: false;
    }

    /**
     * Site task projects are authorized against their SHD project. Standalone,
     * company and personal task projects belong to the organization: like the web
     * guard, the transport checks the organization capability and the Tasks
     * controllers enforce the task project role.
     */
    private function mcpTaskProjectSubject(TaskProject $taskProject): mixed
    {
        $user = $this->validatedMcpUser;
        $organizationId = (int) (app(CurrentOrganizationResolver::class)->currentOrganizationId($user, request()) ?? 0);
        if (! $user instanceof ShdUser
            || $organizationId < 1
            || (int) ($taskProject->organization_id ?? 0) !== $organizationId
            || ! app(TasksAccessService::class)->canViewProjectForUser($taskProject, $user)) {
            return false;
        }
        if ($taskProject->isSiteProject()) {
            return $this->mcpProjectSubject((string) ($taskProject->project_code ?? ''));
        }

        return null;
    }

    private function mcpTasksSubject(array $arguments, array $scope = []): mixed
    {
        $taskProject = $this->mcpTaskProjectFromArguments($arguments);
        if ($taskProject === false) {
            return false;
        }
        if ($taskProject instanceof TaskProject) {
            return $this->mcpTaskProjectSubject($taskProject);
        }

        $projectIdentifier = $this->mcpScopeArgument($arguments, ['project_code', 'project']);
        $projectCode = trim((string) ($projectIdentifier['value'] ?? ''));
        if ($projectCode === '') {
            $projectCode = trim((string) ($scope['project'] ?? ''));
        }

        return $projectCode !== '' ? $this->mcpProjectSubject($projectCode) : null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpDocumentsOperationError(array $payload, string $module = ''): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpDocumentsOperation($tool, $arguments);
        $isDocumentsTool = trim($module) === 'documents'
            || $this->mcpToolModule($tool, $arguments) === 'documents'
            || in_array($tool, [
                'shd_list_contracts',
                'shd_get_contract',
                'shd_generate_contract_from_template',
            ], true);
        if (! $isDocumentsTool) {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpDocumentsSubject($arguments, is_array($scope) ? $scope : []);
        if (! $this->mcpCanonicalOperationAllowed($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP module access denied.', 403);
        }

        return null;
    }

    private function mcpDocumentsOperation(string $tool, array $arguments): ?string
    {
        if (in_array($tool, ['shd_document_contract_workflow', 'shd_bulk_document_contracts'], true)) {
            return match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'archive' => 'documents.manage',
                'approve', 'reject', 'accept' => 'documents.approve',
                'revoke-public-link' => 'documents.public_link',
                default => 'documents.edit',
            };
        }

        $operationGroups = [
            'documents.public_link' => [
                'shd_publish_document_public_link',
                'shd_create_document_public_link',
                'shd_revoke_document_public_link',
                'shd_send_document',
            ],
            'documents.publish' => [
                'shd_issue_document_to_client',
                'shd_revoke_document_client_issue',
            ],
            'documents.edit' => [
                'shd_generate_document_pdf',
                'shd_create_document_external_link',
                'shd_delete_document_external_link',
                'shd_save_document_contract',
                'shd_generate_contract_from_template',
            ],
            'documents.comment' => [
                'shd_create_document_comment',
                'shd_update_document_comment',
                'shd_resolve_document_comment',
                'shd_delete_document_comment',
            ],
            'documents.manage' => [
                'shd_create_document_template',
                'shd_update_document_template',
                'shd_duplicate_document_template',
                'shd_delete_document_template',
            ],
            'documents.read' => [
                'shd_list_contracts',
                'shd_get_contract',
                'shd_list_document_revisions',
                'shd_get_document_contract_config',
                'shd_download_document_pdf',
                'shd_list_document_templates',
                'shd_list_document_comments',
                'shd_list_document_external_links',
                'shd_list_document_public_links',
                'shd_get_document_render_preview',
            ],
        ];
        foreach ($operationGroups as $operation => $tools) {
            if (in_array($tool, $tools, true)) {
                return $operation;
            }
        }

        return null;
    }

    private function mcpDocumentsSubject(array $arguments, array $scope = []): mixed
    {
        $contractIdentifier = $this->mcpScopeArgument($arguments, [
            'contract_id',
            'contract',
            'document_id',
            'document',
        ]);
        if ($contractIdentifier['present']) {
            $contractId = trim((string) $contractIdentifier['value']);
            if ($contractId === '' || ! ctype_digit($contractId) || (int) $contractId < 1) {
                return false;
            }
            $contract = DocumentContract::query()->find((int) $contractId);
            if (! $contract instanceof DocumentContract) {
                return false;
            }

            $projectCode = trim((string) ($contract->project_code ?? ''));

            return $projectCode !== '' ? $this->mcpProjectSubject($projectCode) : null;
        }

        $projectIdentifier = $this->mcpScopeArgument($arguments, ['project_code', 'project']);
        $projectCode = trim((string) ($projectIdentifier['value'] ?? ''));
        if ($projectCode === '') {
            $projectCode = trim((string) ($scope['project'] ?? ''));
        }

        return $projectCode !== '' ? $this->mcpProjectSubject($projectCode) : null;
    }

    private function mcpProjectSubject(string $projectCode): mixed
    {
        $projectCode = trim($projectCode);
        if ($projectCode === '') {
            return false;
        }

        return ProjectRepo::query()
            ->whereRaw('LOWER(project_code) = ?', [mb_strtolower($projectCode)])
            ->first() ?: false;
    }

    private function mcpCanonicalOperationAllowed(
        ShdUser $user,
        string $operation,
        mixed $subject = null,
        bool $scopeProbe = false,
    ): bool {
        if ($subject === false) {
            return false;
        }

        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
        if ($organization === null) {
            return false;
        }

        $panelModule = trim((string) request()->attributes->get('ai_panel_mcp_module', ''));
        $transport = $panelModule !== '' ? 'web' : 'mcp';
        return app(AccessDecisionService::class)->allows(
            $user,
            $operation,
            $scopeProbe ? null : ($subject ?? $organization),
            [
                'organization' => $organization,
                'transport' => $transport,
                'request' => request(),
                'transport_authenticated' => $panelModule === '',
                'scope_probe' => $scopeProbe,
            ],
        );
    }

}
