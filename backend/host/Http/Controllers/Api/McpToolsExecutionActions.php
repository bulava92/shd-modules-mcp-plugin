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
use App\Services\ShortLinks\ShortLinkRegistryService;
use App\Support\Api\ApiV1Envelope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
trait McpToolsExecutionActions
{
    /** AirBase widget tools render caller-supplied items and are not bound to one base. */
    private const MCP_AIRBASE_WIDGET_TOOLS = ['shd_render_airbase_widget', 'shd_render_airbase_grid_widget', 'shd_render_airbase_preview_widget'];

    use McpDomainExecutionAccessOperations;
    use McpTasksAndDocumentsExecutionOperations;
    use McpNotesAndFilesExecutionOperations;

    /**
     * Object/domain-only AirBase preconditions (production maintenance, known action,
     * canonical base_public_id) without repeating general ACL checks.
     *
     * @return array{status:int,body:string}|null
     */
    private function mcpAirBaseDomainError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operations = $this->mcpAirBaseOperations($tool, $arguments);
        if ($operations === null && $this->mcpToolModule($tool, $arguments) !== 'airbase') {
            return null;
        }
        if ($tool === 'shd_airbase_action' && $operations === []) {
            return $this->jsonRpcError($payload, -32602, 'Unknown AirBase action. Use shd_airbase_action_schema for the allowed actions.', 422);
        }
        if ($operations === null || $operations === []) {
            return $this->jsonRpcError($payload, -32003, 'MCP AirBase operation is not registered.', 403);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $scope = is_array($scope) ? $scope : [];
        $baseSubject = $this->mcpAirBaseSubject($arguments, $scope);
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

        $baseExemptTools = [
            'shd_airbase_catalog', 'shd_airbase_project_catalog', 'shd_airbase_create', 'shd_airbase_create_project_base',
            ...self::MCP_AIRBASE_WIDGET_TOOLS,
        ];
        if (! in_array($tool, $baseExemptTools, true)) {
            $basePublicId = trim((string) ($arguments['base'] ?? ''));
            if ($basePublicId === '') {
                return $this->jsonRpcError($payload, -32602, 'A canonical AirBase base_public_id is required.', 422);
            }
            $base = app(AirBaseCatalogService::class)->find($basePublicId);
            if (! $base || ! hash_equals((string) $base->public_id, $basePublicId)) {
                return $this->jsonRpcError($payload, -32602, 'The base must be a canonical base_public_id returned by shd_airbase_project_catalog or shd_airbase_catalog.', 422);
            }
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpAirBaseOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operations = $this->mcpAirBaseOperations($tool, $arguments);
        if ($operations === null && $this->mcpToolModule($tool, $arguments) !== 'airbase') {
            return null;
        }
        $domainError = $this->mcpAirBaseDomainError($payload);
        if ($domainError !== null) {
            return $domainError;
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $scope = is_array($scope) ? $scope : [];
        $access = app(AirBaseAccessService::class);
        $project = $access->projectSubject(array_merge($arguments, $scope));
        $subject = $this->mcpAirBaseSubject($arguments, $scope);
        foreach ($operations as $operation) {
            $allowed = match ($tool) {
                'shd_airbase_create' => $access->canCreateBaseForUser($user, request(), $project),
                'shd_airbase_project_catalog' => $access->canReadAnyProjectBaseForUser($user, request()),
                'shd_render_airbase_widget', 'shd_render_airbase_grid_widget', 'shd_render_airbase_preview_widget' => $access->canAccessTransportForUser($user),
                default => $access->canOperationForUser($user, $operation, $subject),
            };
            if (! $allowed) {
                return $this->jsonRpcError($payload, -32003, 'MCP AirBase operation access denied.', 403);
            }
        }

        return null;
    }

    /** @return list<string>|null */
    private function mcpAirBaseOperations(string $tool, array $arguments): ?array
    {
        return match ($tool) {
            'shd_airbase_catalog' => ['airbase.custom.read'],
            'shd_airbase_project_catalog' => ['airbase.read'],
            'shd_airbase_metadata',
            'shd_airbase_query',
            'shd_airbase_tables',
            'shd_airbase_schema',
            'shd_airbase_records',
            'shd_airbase_view_details',
            'shd_airbase_dali_backlinks',
            'shd_airbase_dali_backlinks_record',
            'shd_airbase_download_attachment',
            'shd_airbase_attachment_thumbnail',
            'shd_airbase_provisioning_status',
            'shd_airbase_members',
            'shd_airbase_action_schema',
            'shd_airbase_list_attachments',
            'shd_airbase_dashboard_list',
            'shd_airbase_dashboard_widget_catalog',
            'shd_airbase_dashboard_get',
            'shd_airbase_dashboard_query',
            'shd_airbase_dashboard_query_draft',
            'shd_airbase_dashboard_export_pdf',
            'shd_airbase_ai_field_preview',
            'shd_airbase_ai_field_status',
            'shd_airbase_ai_assistant_analyze',
            'shd_airbase_ai_assistant_history',
            'shd_airbase_ai_assistant_conversation_create',
            'shd_airbase_ai_assistant_conversation_delete',
            'shd_airbase_ai_assistant_turn_status',
            'shd_airbase_ai_assistant_turn_cancel',
            'shd_airbase_deep_match_linked_records',
            'shd_render_airbase_widget',
            'shd_render_airbase_grid_widget',
            'shd_render_airbase_preview_widget' => ['airbase.read'],
            'shd_airbase_ai_assistant_chat',
            'shd_airbase_ai_assistant_turn_undo' => ['airbase.comment'],
            'shd_airbase_add_select_options',
            'shd_airbase_restore_field_options' => ['airbase.manage'],
            'shd_airbase_dashboard_create',
            'shd_airbase_dashboard_update',
            'shd_airbase_dashboard_delete',
            'shd_airbase_omni_agent_devices',
            'shd_airbase_omni_agent_run',
            'shd_airbase_omni_agent_status',
            'airbase_sync_base_env',
            'airbase_refresh_seeders' => ['airbase.manage'],
            'airbase_sync_template_projects' => ['system-base.manage'],
            'shd_airbase_ai_field_start',
            'shd_airbase_ai_field_cancel' => ['airbase.edit'],
            'shd_airbase_omni_scenarios',
            'shd_airbase_omni_scenario',
            'shd_airbase_omni_scenario_records',
            'shd_airbase_omni_scenario_record',
            'shd_airbase_omni_scenario_csv',
            'shd_airbase_omni_scenario_batch',
            'shd_airbase_omni_structures',
            'shd_airbase_omni_structure',
            'shd_airbase_omni_group',
            'shd_airbase_omni_group_csv',
            'shd_airbase_omni_room_placement',
            'shd_airbase_omni_records',
            'shd_airbase_omni_record' => ['airbase.read'],
            'shd_airbase_omni_records_create',
            'shd_airbase_omni_records_update',
            'shd_airbase_omni_record_update' => ['airbase.edit'],
            'shd_airbase_omni_structure_create',
            'shd_airbase_omni_structure_update',
            'shd_airbase_omni_structure_save',
            'shd_airbase_omni_structure_delete' => $this->mcpAirBaseOmniTemplateOperations($arguments),
            'shd_airbase_archive' => ['airbase.manage'],
            'shd_airbase_restore' => ['airbase.manage'],
            'shd_airbase_create' => ['airbase.custom.create_base'],
            'shd_airbase_create_template' => ['airbase.custom.manage'],
            'shd_airbase_create_project_base' => ['airbase.create_base'],
            'shd_airbase_member_candidates' => ['airbase.manage'],
            'shd_airbase_create_record' => ['airbase.edit'],
            'shd_airbase_update_cell',
            'shd_airbase_bulk_update_cells',
            'shd_airbase_bulk_update_records',
            'shd_airbase_update_record' => ['airbase.edit'],
            'shd_airbase_update' => ['airbase.manage'],
            'shd_airbase_owner_update' => ['airbase.manage'],
            'shd_airbase_delete' => ['airbase.delete_base'],
            'shd_airbase_provisioning_retry' => ['airbase.manage'],
            'shd_airbase_attach', 'shd_airbase_detach' => ['airbase.manage'],
            'shd_airbase_member_grant', 'shd_airbase_member_update', 'shd_airbase_member_revoke',
            'shd_airbase_invites', 'shd_airbase_invite', 'shd_airbase_invite_revoke' => ['airbase.manage'],
            'shd_airbase_public_link_get', 'shd_airbase_public_link', 'shd_airbase_public_link_revoke' => ['airbase.public_link'],
            'shd_airbase_delete_record' => ['airbase.delete'],
            'shd_preview_airbase_csv_import' => [
                trim((string) ($arguments['target'] ?? 'new_table')) === 'new_table'
                    ? 'airbase.manage'
                    : 'airbase.edit',
            ],
            'shd_airbase_import_csv' => $this->mcpAirBaseCsvImportOperations($arguments),
            'shd_airbase_record_history' => ['airbase.manage'],
            'shd_airbase_restore_record_version', 'shd_airbase_batch_rollback' => ['airbase.manage'],
            'shd_airbase_upload_attachment', 'shd_airbase_attach_file', 'shd_airbase_remove_attachment' => ['airbase.edit'],
            'shd_airbase_validate_records' => ['airbase.read'],
            'shd_airbase_bulk_create_records' => ! empty($arguments['dry_run'])
                ? ['airbase.read']
                : array_values(array_unique(array_filter([
                    'airbase.read',
                    'airbase.edit',
                    ! empty($arguments['recalculate']) ? 'airbase.edit' : null,
                ]))),
            'shd_airbase_bulk_upsert_records' => $this->mcpAirBaseBulkUpsertOperations($arguments),
            'shd_airbase_resolve_linked_records' => ! empty($arguments['write'])
                ? ['airbase.read', 'airbase.edit']
                : ['airbase.read'],
            'shd_airbase_action' => array_values(array_filter([
                app(AirBaseAccessService::class)->operationForAction(
                    (string) ($arguments['action'] ?? ''),
                    is_array($arguments['payload'] ?? null) ? $arguments['payload'] : [],
                ),
            ])),
            default => null,
        };
    }

    /** @return list<string> */
    private function mcpAirBaseOmniTemplateOperations(array $arguments): array
    {
        $base = trim((string) ($arguments['base'] ?? ''));
        if ($base === '') {
            return [];
        }

        $context = app(AirBaseContextResolver::class)->resolve(request(), $base);
        $operation = $context->templateAccessPermission();

        return $operation === null ? [] : [$operation];
    }

    /** @return list<string> */
    private function mcpAirBaseCsvImportOperations(array $arguments): array
    {
        $target = trim((string) ($arguments['target'] ?? 'new_table'));
        $operations = [$target === 'new_table' ? 'airbase.manage' : 'airbase.edit'];
        if ($target !== 'new_table'
            && (! array_key_exists('create_missing_fields', $arguments) || ! empty($arguments['create_missing_fields']))) {
            $operations[] = 'airbase.manage';
        }

        return array_values(array_unique($operations));
    }

    /** @return list<string> */
    private function mcpAirBaseBulkUpsertOperations(array $arguments): array
    {
        if (! empty($arguments['dry_run'])) {
            return ['airbase.read'];
        }

        $operations = ['airbase.read', 'airbase.edit'];
        if (! empty($arguments['recalculate'])) {
            $operations[] = 'airbase.edit';
        }

        return array_values(array_unique($operations));
    }

    private function mcpAirBaseSubject(array $arguments, array $scope = []): mixed
    {
        $payload = is_array($arguments['payload'] ?? null) ? $arguments['payload'] : [];
        $params = is_array($arguments['params'] ?? null) ? $arguments['params'] : [];
        $base = trim((string) (
            $arguments['base']
            ?? $payload['base']
            ?? $params['base']
            ?? $scope['base_code']
            ?? ''
        ));
        if ($base !== '') {
            return $base;
        }

        $project = trim((string) (
            $arguments['project_code']
            ?? $arguments['project']
            ?? $payload['project_code']
            ?? $payload['project']
            ?? $scope['project']
            ?? ''
        ));

        return $project !== '' ? $project : null;
    }

}
