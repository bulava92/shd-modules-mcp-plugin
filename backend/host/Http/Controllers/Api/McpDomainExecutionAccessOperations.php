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

trait McpDomainExecutionAccessOperations
{

    /** @return array{status:int,body:string}|null */
    private function mcpZulipOperationError(array $payload, string $module): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        if ($module !== 'zulip' && ! str_starts_with($tool, 'shd_zulip_')) {
            return null;
        }

        $registeredTools = [
            'shd_zulip_send_message',
            'shd_zulip_send_direct_message',
            'shd_zulip_edit_message',
            'shd_zulip_delete_message',
            'shd_zulip_add_reaction',
            'shd_zulip_remove_reaction',
            'shd_zulip_list_streams',
            'shd_zulip_get_subscribed_streams',
            'shd_zulip_get_stream_topics',
            'shd_zulip_get_stream_members',
            'shd_zulip_get_messages',
            'shd_zulip_search_messages',
            'shd_zulip_get_message',
            'shd_zulip_get_user_info',
            'shd_zulip_show_image',
            'shd_zulip_get_attachment',
            'shd_zulip_invite_by_email',
            'shd_zulip_create_invite_link',
            'shd_zulip_list_invites',
            'shd_zulip_revoke_invite',
            'shd_zulip_resend_invite',
            'shd_zulip_list_users',
            'shd_zulip_get_current_user',
            'shd_zulip_get_user_subscriptions',
            'shd_zulip_subscribe_users',
            'shd_zulip_unsubscribe_users',
            'shd_zulip_get_subscription_status',
            'shd_zulip_get_user_groups',
            'shd_zulip_get_stream',
            'shd_zulip_create_stream',
            'shd_zulip_update_stream',
            'shd_zulip_archive_stream',
            'shd_zulip_get_stream_email',
            'shd_zulip_resolve_topic',
            'shd_zulip_unresolve_topic',
            'shd_zulip_move_topic',
            'shd_zulip_mute_topic',
            'shd_zulip_unmute_topic',
            'shd_zulip_mark_read',
            'shd_zulip_mark_unread',
            'shd_zulip_get_message_history',
            'shd_zulip_get_read_receipts',
            'shd_zulip_upload_file',
            'shd_zulip_get_user_status',
            'shd_zulip_set_own_status',
            'shd_zulip_schedule_message',
            'shd_zulip_list_scheduled_messages',
            'shd_zulip_cancel_scheduled_message',
        ];
        if (! in_array($tool, $registeredTools, true)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Zulip_OperationNotRegistered'), 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, (string) tr('Common_Shared_A17718D8C0FA'), 401);
        }

        if (! app(\App\Services\Mcp\ZulipMcpService::class)->isConnected($user)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Profile_ZulipMcp_ConnectionRequired'), 403);
        }

        $readTools = [
            'shd_zulip_list_streams',
            'shd_zulip_get_subscribed_streams',
            'shd_zulip_get_stream_topics',
            'shd_zulip_get_stream_members',
            'shd_zulip_get_messages',
            'shd_zulip_search_messages',
            'shd_zulip_get_message',
            'shd_zulip_get_user_info',
            'shd_zulip_show_image',
            'shd_zulip_get_attachment',
            'shd_zulip_list_invites',
            'shd_zulip_list_users',
            'shd_zulip_get_current_user',
            'shd_zulip_get_user_subscriptions',
            'shd_zulip_get_subscription_status',
            'shd_zulip_get_user_groups',
            'shd_zulip_get_stream',
            'shd_zulip_get_stream_email',
            'shd_zulip_get_message_history',
            'shd_zulip_get_read_receipts',
            'shd_zulip_get_user_status',
            'shd_zulip_list_scheduled_messages',
        ];
        $operation = in_array($tool, $readTools, true) ? 'mcp.read' : 'mcp.manage';
        if (! $this->mcpCanonicalOperationAllowed($user, $operation)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Zulip_AccessDenied'), 403);
        }

        $organizationAdminTools = [
            'shd_zulip_invite_by_email',
            'shd_zulip_create_invite_link',
            'shd_zulip_list_invites',
            'shd_zulip_revoke_invite',
            'shd_zulip_resend_invite',
            'shd_zulip_list_users',
            'shd_zulip_get_user_subscriptions',
            'shd_zulip_get_user_groups',
            'shd_zulip_get_stream_members',
            'shd_zulip_create_stream',
            'shd_zulip_update_stream',
            'shd_zulip_archive_stream',
            'shd_zulip_get_stream_email',
        ];
        $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
        $managesOtherSubscriptions = in_array($tool, ['shd_zulip_subscribe_users', 'shd_zulip_unsubscribe_users'], true)
            && is_array($arguments['principals'] ?? null)
            && $arguments['principals'] !== [];
        if (in_array($tool, $organizationAdminTools, true) || $managesOtherSubscriptions) {
            $organization = app(\App\Services\Organizations\CurrentOrganizationResolver::class)
                ->currentOrganization($user, request());
            if (! $organization instanceof \App\Models\Organizations\Organization
                || ! $user->canManageOrganization($organization)) {
                return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Zulip_AccessDenied'), 403);
            }
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpGrafanaOperationError(array $payload, string $module): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $operation = app(\App\Services\Grafana\GrafanaMcpToolPolicy::class)->operationFor($tool);
        if ($module !== 'grafana' && ! str_starts_with($tool, 'shd_grafana_') && $operation === null) {
            return null;
        }

        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Grafana_OperationNotRegistered'), 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, (string) tr('Common_Shared_A17718D8C0FA'), 401);
        }

        if (! $this->mcpCanonicalOperationAllowed($user, $operation, null, true)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Grafana_AccessDenied'), 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpGiteaOperationError(array $payload, string $module): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        if ($module !== 'gitea' && ! str_starts_with($tool, 'shd_gitea_')) {
            return null;
        }

        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = app(\App\Services\Mcp\GiteaMcpToolPolicy::class)->operationFor($tool, $arguments);
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Gitea_OperationNotRegistered'), 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, (string) tr('Common_Shared_A17718D8C0FA'), 401);
        }

        if (! request()->headers->has('X-Gitea-Token')
            && ! app(\App\Services\Mcp\GiteaMcpUserConnectionService::class)->isConnected($user)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Common_Shared_711A28D6F52A'), 403);
        }

        if (! $this->mcpCanonicalOperationAllowed($user, $operation, null, true)) {
            return $this->jsonRpcError($payload, -32003, (string) tr('Mcp_Gitea_AccessDenied'), 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpDiscussionOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpDiscussionOperation($tool, $arguments);
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'discussions') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Discussions operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $scope = is_array($scope) ? $scope : [];
        $subject = $this->mcpDiscussionSubject($tool, $arguments, $scope);
        $channel = $this->mcpDiscussionChannel($subject);
        $embeddedAccess = app(EmbeddedDiscussionAccessResolver::class);
        $hasDiscussionSubject = $subject instanceof DiscussionChannel
            || $subject instanceof DiscussionTopic
            || $subject instanceof DiscussionMessage
            || $subject instanceof DiscussionAttachment;
        $embeddedModule = $hasDiscussionSubject
            ? ($channel instanceof DiscussionChannel ? $embeddedAccess->moduleForChannel($channel) : null)
            : $embeddedAccess->moduleForName((string) ($arguments['module'] ?? ''));
        if ($embeddedModule !== null) {
            // The canonical API route resolves the topic/channel and applies
            // that module's access service. Do not preempt it with the generic
            // Discussions permission, which is unrelated to embedded content.
            return null;
        }

        if (! app(DiscussionAccessService::class)->canOperationForUser($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP Discussions operation access denied.', 403);
        }

        return null;
    }

    private function mcpDiscussionOperation(string $tool, array $arguments): ?string
    {
        return match ($tool) {
            'shd_list_discussion_channels',
            'shd_list_discussion_topics',
            'shd_list_discussion_messages',
            'shd_render_discussions_widget',
            'shd_list_discussion_mention_users',
            'shd_download_discussion_attachment' => 'discussions.read',
            'shd_search_discussions' => 'discussions.read',
            'shd_list_discussion_audit_log' => 'discussions.audit',
            'shd_add_discussion_message',
            'shd_update_discussion_message',
            'shd_react_to_discussion_message',
            'shd_star_discussion_message',
            'shd_save_discussion_topic_draft',
            'shd_delete_discussion_topic_draft',
            'shd_upload_discussion_attachment' => 'discussions.comment',
            'shd_create_discussion_channel',
            'shd_create_discussion_topic' => 'discussions.edit',
            'shd_create_linked_discussion_topic' => 'discussions.comment',
            'shd_archive_discussion_topic',
            'shd_archive_discussion_channel' => 'discussions.manage',
            'shd_restore_discussion_topic',
            'shd_restore_discussion_channel' => 'discussions.manage',
            'shd_delete_discussion_topic' => 'discussions.delete',
            'shd_resolve_discussion_topic',
            'shd_delete_discussion_message',
            'shd_move_discussion_message',
            'shd_pin_discussion_message',
            'shd_unpin_discussion_message',
            'shd_update_discussion_topic',
            'shd_update_discussion_channel_state',
            'shd_hide_discussion_channel',
            'shd_unhide_discussion_channel',
            'shd_schedule_discussion_message',
            'shd_update_scheduled_discussion_message',
            'shd_cancel_scheduled_discussion_message',
            'shd_set_discussion_message_reminder',
            'shd_cancel_discussion_message_reminder' => 'discussions.edit',
            'shd_update_discussion_members' => 'discussions.manage',
            default => null,
        };
    }

    private function mcpDiscussionSubject(string $tool, array $arguments, array $scope = []): mixed
    {
        $definitions = [
            ['keys' => ['channel_id', 'channel'], 'model' => DiscussionChannel::class, 'relation' => ''],
            ['keys' => ['topic_id', 'topic'], 'model' => DiscussionTopic::class, 'relation' => 'channel'],
            ['keys' => ['message_id', 'message'], 'model' => DiscussionMessage::class, 'relation' => 'topic.channel'],
            ['keys' => ['attachment_id', 'attachment'], 'model' => DiscussionAttachment::class, 'relation' => 'topic.channel'],
        ];
        foreach ($definitions as $definition) {
            foreach ($definition['keys'] as $key) {
                $id = (int) ($arguments[$key] ?? 0);
                if ($id < 1) {
                    continue;
                }

                $query = $definition['model']::query();
                if ((string) $definition['relation'] !== '') {
                    $query->with((string) $definition['relation']);
                }
                $subject = $query->find($id);
                if ($subject !== null) {
                    return $subject;
                }
            }
        }

        $resource = trim((string) ($scope['resource'] ?? ''));
        if (preg_match('~(?:Ashd|shd)://projects/([^/]+)/discussions(?:/|$)~i', $resource, $matches) === 1) {
            return rawurldecode((string) $matches[1]);
        }

        $projectCode = trim((string) ($arguments['project_code'] ?? $arguments['project'] ?? $scope['project'] ?? ''));

        return $projectCode !== '' ? $projectCode : null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpFinanceOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($this->mcpToolModule($tool, $arguments) !== 'finance') {
            return null;
        }

        $operation = $this->mcpFinanceOperation($tool, $arguments);
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Finance operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $project = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
        if (! app(FinanceAccessService::class)->canFinanceOperationForUser(
            $user,
            $operation,
            request(),
            $project !== '' ? $project : null,
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP Finance operation access denied.', 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpCrmOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($this->mcpToolModule($tool, $arguments) !== 'crm') {
            return null;
        }

        $operation = $this->mcpCrmOperation($tool, $arguments);
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP CRM operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $project = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
        if (! app(CrmAccessService::class)->canCrmOperationForUser(
            $user,
            $operation,
            $project !== '' ? $project : null,
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP CRM operation access denied.', 403);
        }

        return null;
    }

    private function mcpCrmOperation(string $tool, array $arguments): ?string
    {
        return match ($tool) {
            'shd_render_crm_widget',
            'shd_render_crm_funnel_widget',
            'shd_list_crm',
            'shd_get_crm_entity',
            'shd_list_crm_activities',
            'shd_list_crm_notes',
            'shd_list_crm_pipelines',
            'shd_list_crm_reminders',
            'shd_list_crm_entity_links',
            'shd_list_crm_custom_fields',
            'shd_list_crm_custom_field_values',
            'shd_list_crm_saved_views',
            'shd_list_crm_loss_reasons',
            'shd_list_crm_surveys',
            'shd_get_crm_survey',
            'shd_preview_crm_survey_audience',
            'shd_get_crm_survey_results' => 'crm.read',
            'shd_list_crm_audit_log' => 'crm.audit',
            'shd_create_crm_lead',
            'shd_create_crm_reminder' => 'crm.edit',
            'shd_create_crm_note',
            'shd_add_crm_note',
            'shd_update_crm_note' => 'crm.comment',
            'shd_update_crm_lead',
            'shd_update_crm_reminder',
            'shd_bulk_update_crm_entities' => 'crm.edit',
            'shd_add_crm_activity',
            'shd_create_crm_activity',
            'shd_update_crm_activity',
            'shd_complete_crm_activity' => 'crm.edit',
            'shd_archive_crm_entity',
            'shd_mark_crm_lead_lost',
            'shd_create_crm_survey',
            'shd_publish_crm_survey',
            'shd_suppress_crm_survey' => 'crm.manage',
            'shd_convert_crm_lead',
            'shd_move_crm_deal_stage',
            'shd_bulk_move_crm_stage',
            'shd_bulk_assign_crm_responsible',
            'shd_complete_crm_reminder',
            'shd_link_crm_entities',
            'shd_invite_crm_survey',
            'shd_manage_crm_survey_follow_up' => 'crm.edit',
            'shd_delete_crm_reminder',
            'shd_unlink_crm_entities' => 'crm.delete',
            'shd_save_crm_entity' => 'crm.edit',
            'shd_crm_workflow' => match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'activity' => 'crm.edit',
                'archive' => 'crm.manage',
                'view' => 'crm.edit',
                default => 'crm.edit',
            },
            default => null,
        };
    }

    /** @return array{status:int,body:string}|null */
    private function mcpInventoryOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpInventoryOperation($tool, $arguments);
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'inventory') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Inventory operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $project = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
        if (! app(InventoryAccessService::class)->canOperationForUser(
            $user,
            $operation,
            $project !== '' ? $project : null,
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP Inventory operation access denied.', 403);
        }

        return null;
    }

    private function mcpInventoryOperation(string $tool, array $arguments = []): ?string
    {
        if ($tool === 'shd_inventory_action') {
            return match ([$arguments['resource'] ?? '', $arguments['action'] ?? '']) {
                ['stocktakes', 'lines'], ['stocktakes', 'close'] => 'inventory.stocktake',
                ['procurement-lines', 'shipments'], ['shipments', 'accept'] => 'inventory.receive',
                default => 'inventory.edit',
            };
        }

        if ($tool === 'shd_create_inventory_resource') {
            return match ($arguments['resource'] ?? '') {
                'stocktakes' => 'inventory.stocktake',
                'movements' => match ($arguments['movement_type'] ?? '') {
                    'receipt' => 'inventory.receive',
                    'write_off' => 'inventory.writeoff',
                    default => 'inventory.edit',
                },
                default => 'inventory.edit',
            };
        }

        return match ($tool) {
            'shd_list_inventory_items',
            'shd_get_inventory_item',
            'shd_list_inventory_assets',
            'shd_get_inventory_asset',
            'shd_list_inventory_procurement',
            'shd_get_inventory_procurement',
            'shd_list_inventory_locations',
            'shd_list_inventory_movements',
            'shd_list_inventory_lots',
            'shd_list_inventory_reservations',
            'shd_list_inventory_receipts',
            'shd_list_inventory_stocktakes',
            'shd_list_inventory_labels',
            'shd_list_inventory_asset_assignments',
            'shd_list_inventory_asset_maintenance',
            'shd_list_inventory_procurement_shipments',
            'shd_render_inventory_widget',
            'shd_get_inventory_public_status_pdf',
            'shd_render_inventory_warnings_widget' => 'inventory.read',
            'shd_list_inventory_public_links',
            'shd_update_inventory_public_link' => 'inventory.manage',
            'shd_list_inventory_audit_log' => 'inventory.audit',
            'shd_delete_inventory_item' => 'inventory.delete',
            'shd_create_procurement_request',
            'shd_create_inventory_label_print_job',
            'shd_create_procurement_shipment' => 'inventory.edit',
            'shd_update_inventory_resource',
            'shd_add_procurement_items',
            'shd_bulk_upsert_inventory_items' => 'inventory.edit',
            'shd_reserve_inventory_stock',
            'shd_release_inventory_stock',
            'shd_reserve_inventory_items',
            'shd_release_inventory_reservation' => 'inventory.edit',
            'shd_receive_inventory_stock',
            'shd_receive_inventory_items',
            'shd_receive_procurement_shipment' => 'inventory.receive',
            'shd_write_off_inventory_stock',
            'shd_write_off_inventory_items' => 'inventory.writeoff',
            'shd_create_stocktake',
            'shd_add_stocktake_results',
            'shd_close_inventory_stocktake',
            'shd_complete_stocktake',
            'shd_apply_stocktake_adjustments' => 'inventory.stocktake',
            'shd_move_inventory_stock',
            'shd_adjust_inventory_balance',
            'shd_approve_procurement_request',
            'shd_assign_inventory_asset',
            'shd_return_inventory_asset',
            'shd_add_asset_maintenance',
            'shd_close_asset_maintenance' => 'inventory.edit',
            default => null,
        };
    }

    /** @return array{status:int,body:string}|null */
    private function mcpServicesOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($this->mcpToolModule($tool, $arguments) !== 'services') {
            return null;
        }

        $operation = $this->mcpServicesOperation($tool);
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Services operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        if (! app(ServicesAccessService::class)->canOperationForUser($user, $operation)) {
            return $this->jsonRpcError($payload, -32003, 'MCP Services operation access denied.', 403);
        }

        return null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpSchedulingOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpSchedulingOperation($tool);
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'scheduling') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Scheduling operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $project = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
        if (! app(SchedulingAccessService::class)->canOperationForUser(
            $user,
            $operation,
            $project !== '' ? $project : null,
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP Scheduling operation access denied.', 403);
        }

        return null;
    }

    private function mcpSchedulingOperation(string $tool): ?string
    {
        return match ($tool) {
            'shd_get_scheduling_overview',
            'shd_list_scheduling_event_types',
            'shd_list_scheduling_bookings',
            'shd_list_scheduling_booking_links',
            'shd_list_scheduling_availability',
            'shd_list_scheduling_slots',
            'shd_list_scheduling_integrations',
            'shd_get_scheduling_oauth_status',
            'shd_render_scheduling_widget',
            'shd_render_schedule_calendar_widget' => 'scheduling.read',
            'shd_get_scheduling_oauth_links',
            'shd_disconnect_scheduling_calendar',
            'shd_disconnect_scheduling_meeting_account' => 'scheduling.manage',
            'shd_reschedule_scheduling_booking',
            'shd_update_scheduling_booking',
            'shd_update_scheduling_event_type',
            'shd_update_scheduling_availability_rule' => 'scheduling.edit',
            'shd_confirm_scheduling_booking' => 'scheduling.edit',
            'shd_cancel_scheduling_booking' => 'scheduling.edit',
            'shd_hold_scheduling_slot',
            'shd_release_scheduling_slot_hold' => 'scheduling.edit',
            'shd_create_scheduling_booking',
            'shd_create_scheduling_event_type',
            'shd_create_scheduling_availability_rule' => 'scheduling.edit',
            'shd_create_scheduling_booking_link' => 'scheduling.public_link',
            'shd_set_scheduling_event_type_active',
            'shd_set_scheduling_availability_active' => 'scheduling.manage',
            'shd_set_scheduling_availability_paused',
            'shd_update_scheduling_settings' => 'scheduling.manage',
            'shd_delete_scheduling_event_type',
            'shd_delete_scheduling_availability_rule' => 'scheduling.delete',
            default => null,
        };
    }

    /** @return array{status:int,body:string}|null */
    private function mcpProposalOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpProposalOperation($tool, $arguments);
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'proposal') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Proposal operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $project = is_array($scope) ? trim((string) ($scope['project'] ?? '')) : '';
        if (! app(ProposalAccessService::class)->canOperationForUser(
            $user,
            $operation,
            $project !== '' ? $project : null,
        )) {
            return $this->jsonRpcError($payload, -32003, 'MCP Proposal operation access denied.', 403);
        }

        return null;
    }

    private function mcpProposalOperation(string $tool, array $arguments): ?string
    {
        return match ($tool) {
            'shd_list_proposals',
            'shd_get_proposal',
            'shd_list_proposal_templates',
            'shd_get_proposal_template',
            'shd_list_proposal_template_versions',
            'shd_get_proposal_template_version',
            'shd_calculate_proposal_template_version',
            'shd_preview_proposal_template',
            'shd_get_proposal_template_capabilities',
            'shd_get_proposal_template_migration_report',
            'shd_list_proposal_template_library',
            'shd_list_proposal_versions',
            'shd_download_proposal_pdf',
            'shd_list_proposal_variants',
            'shd_get_proposal_approval',
            'shd_get_proposal_public_links',
            'shd_render_proposals_widget',
            'shd_render_proposal_approvals_widget' => 'proposal.read',
            'shd_get_proposal_public_analytics',
            'shd_get_proposal_analytics',
            'shd_get_proposal_analytics_projection' => 'proposal.read',
            'shd_create_proposal',
            'shd_create_proposal_variant',
            'shd_create_proposal_template_version' => 'proposal.edit',
            'shd_save_proposal_template_library_item',
            'shd_delete_proposal_template_library_item' => 'proposal.template_library',
            'shd_update_proposal',
            'shd_replace_proposal_items',
            'shd_apply_proposal_template_migration_batch',
            'shd_apply_proposal_template_migration',
            'shd_upload_proposal_template_logo' => 'proposal.edit',
            'shd_save_proposal_template' => 'proposal.edit',
            'shd_duplicate_proposal',
            'shd_proposal_template_workflow' => strtolower(trim((string) ($arguments['action'] ?? ''))) === 'delete'
                ? 'proposal.delete'
                : 'proposal.edit',
            'shd_delete_proposal' => 'proposal.delete',
            'shd_restore_proposal_version' => 'proposal.manage',
            'shd_proposal_template_version_workflow' => match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'rollback' => 'proposal.manage',
                'publish' => 'proposal.approve',
                default => null,
            },
            'shd_proposal_workflow',
            'shd_create_proposal_documents_contract',
            'shd_activate_proposal_variant',
            'shd_request_proposal_approval' => 'proposal.edit',
            'shd_decide_proposal_approval' => 'proposal.approve',
            'shd_publish_proposal',
            'shd_send_proposal' => 'proposal.edit',
            'shd_revoke_proposal_public_link' => 'proposal.public_link',
            'shd_get_proposal_settings',
            'shd_update_proposal_branding_settings' => 'proposal.manage',
            'shd_update_proposal_access_settings',
            'shd_update_proposal_notification_settings' => 'proposal.manage',
            default => null,
        };
    }

    private function mcpServicesOperation(string $tool): ?string
    {
        return match ($tool) {
            'shd_list_services_catalog',
            'shd_get_service',
            'shd_list_service_versions',
            'shd_get_service_usage',
            'shd_get_service_reference_snapshot',
            'shd_list_services_inventory_items',
            'shd_search_services',
            'shd_list_service_categories' => 'services.read',
            'shd_get_service_audit' => 'services.audit',
            'shd_upload_service_catalog_images',
            'shd_create_service',
            'shd_create_service_version' => 'services.edit',
            'shd_update_service',
            'shd_update_service_version' => 'services.edit',
            'shd_create_service_category',
            'shd_update_service_category' => 'services.manage',
            'shd_discard_service_version' => 'services.delete',
            'shd_archive_service' => 'services.archive',
            'shd_restore_service' => 'services.restore',
            'shd_publish_service_version' => 'services.publish',
            'shd_publish_service_to_site' => 'services.publish',
            'shd_retry_service_publication' => 'services.publish',
            'shd_revoke_service_publication' => 'services.publish',
            'shd_approve_service_version' => 'services.manage',
            default => null,
        };
    }

    private function mcpFinanceOperation(string $tool, array $arguments): ?string
    {
        return match ($tool) {
            'shd_render_finance_widget',
            'shd_render_finance_dashboard_widget',
            'shd_list_finance_documents',
            'shd_get_finance_document',
            'shd_list_finance_payments',
            'shd_get_finance_payment',
            'shd_get_finance_account_balance',
            'shd_get_finance_aging_report',
            'shd_preview_finance_reconciliation_candidates',
            'shd_get_finance_reconciliation_statement',
            'shd_list_finance_public_links',
            'shd_list_finance_import_jobs',
            'shd_get_finance_import_errors',
            'shd_find_finance_operation',
            'shd_list_finance_billing_plans',
            'shd_get_finance_billing_plan',
            'shd_preview_finance_billing_plan',
            'shd_download_finance_attachment' => 'finance.read',
            'shd_create_finance_billing_plan',
            'shd_finance_billing_plan_action' => 'finance.edit',
            'shd_settle_finance_advance' => ! empty($arguments['preview']) ? 'finance.read' : 'finance.edit',
            'shd_verify_finance_fiscal_receipt' => ! empty($arguments['persist']) ? 'finance.edit' : 'finance.read',
            'shd_calculate_finance_agency_commission' => strtolower(trim((string) ($arguments['action'] ?? 'preview'))) === 'accrue' ? 'finance.edit' : 'finance.read',
            'shd_list_finance_refs',
            'shd_get_finance_settings',
            'shd_update_finance_public_link_settings',
            'shd_save_finance_account',
            'shd_delete_finance_account',
            'shd_save_finance_counterparty',
            'shd_delete_finance_counterparty',
            'shd_save_finance_category',
            'shd_delete_finance_category',
            'shd_save_finance_legal_entity',
            'shd_delete_finance_legal_entity',
            'shd_save_exchange_rate',
            'shd_delete_exchange_rate',
            'shd_save_finance_project',
            'shd_delete_finance_project',
            'shd_list_finance_exchange_rates' => 'finance.manage',
            'shd_import_finance_specification' => 'finance.edit',
            'shd_list_finance_audit_log' => 'finance.audit',
            'shd_finance_presence_upsert',
            'shd_finance_presence_leave',
            'shd_list_finance_realtime_events' => 'finance.read',
            'shd_upload_finance_document_attachment',
            'shd_delete_finance_attachment' => 'finance.edit',
            'shd_export_finance_csv',
            'shd_export_finance_document_pdf' => 'finance.export',
            'shd_allocate_finance_payment',
            'shd_remove_finance_payment_allocation' => 'finance.edit',
            'shd_add_finance_document_item',
            'shd_update_finance_document_item',
            'shd_bulk_replace_finance_document_items' => 'finance.edit',
            'shd_delete_finance_document_item' => 'finance.delete',
            'shd_preview_finance_import',
            'shd_start_finance_import',
            'shd_retry_finance_import' => 'finance.edit',
            'shd_save_finance_document' => 'finance.edit',
            'shd_finance_document_action' => match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'publish', 'revoke-public-link' => 'finance.edit',
                'archive' => 'finance.manage',
                'duplicate' => 'finance.edit',
                'delete' => 'finance.delete',
                'add-item' => 'finance.edit',
                'allocate', 'remove-allocation' => 'finance.edit',
                default => 'finance.edit',
            },
            'shd_save_finance_payment' => 'finance.edit',
            'shd_delete_finance_payment' => 'finance.delete',
            'shd_list_finance_time_rates',
            'shd_preview_finance_time_billing' => 'finance.read',
            'shd_save_finance_time_rate' => 'finance.manage',
            'shd_confirm_finance_time_billing' => ! empty($arguments['preview_only']) ? 'finance.read' : 'finance.edit',
            'shd_reconcile_finance_time_billing' => ! empty($arguments['action']) ? 'finance.manage' : 'finance.read',
            default => null,
        };
    }

    private function userCanReadMcpFeature(ShdUser $user, string $feature, string $access = 'read', mixed $subject = null): bool
    {
        $access = $access === 'edit' ? 'edit' : 'read';
        if (! in_array($feature, ['alice', 'stations', 'homekit', 'voice_agent', 'grafana'], true)) {
            return false;
        }
        $operation = match ($feature) {
            'alice' => 'alice.'.($access === 'edit' ? 'manage' : 'read'),
            'stations' => 'stations.'.($access === 'edit' ? 'manage' : 'read'),
            'homekit' => 'homekit.'.($access === 'edit' ? 'manage' : 'read'),
            'voice_agent' => 'voice-agent.'.($access === 'edit' ? 'manage' : 'read'),
            'grafana' => 'grafana.'.($access === 'edit' ? 'manage' : 'read'),
            default => null,
        };
        if ($operation === null) {
            return false;
        }
        if (! app(CapabilityRegistry::class)->isKnownOperation($operation)) {
            return false;
        }
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());

        return app(AccessDecisionService::class)->allows(
            $user,
            $operation,
            $subject ?? $organization,
            [
                'organization' => $organization,
                'transport' => 'mcp',
                'request' => request(),
                'transport_authenticated' => true,
            ],
        );
    }

    /**
     * Project scope checks transport and visibility access before the bridge
     * invokes a provider; each tool's exact module operation is checked separately.
     *
     * @param array{project:string,controller?:string,module?:string,feature?:string,tool?:string,project_ids?:list<string>,modules?:list<string>} $scope
     */
    private function mcpScopeAccess(array $payload, array $scope): string
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return 'read';
        }

        $tool = trim((string) ($scope['tool'] ?? ($payload['params']['name'] ?? '')));
        $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
        $module = $this->mcpToolModule($tool, $arguments);
        if ($module === 'commissioning') {
            foreach (app(\App\Mcp\Catalog\CommissioningToolCatalogProvider::class)->tools() as $commissioningTool) {
                if ($commissioningTool->name() === $tool) {
                    return $commissioningTool->isReadOnly() ? 'read' : 'edit';
                }
            }

            return 'edit';
        }
        if ($tool === 'shd_agents_terminal_safe_command') {
            return 'read';
        }
        $commentOperation = match ($module) {
            'notes' => $this->mcpNotesOperation($tool, $arguments),
            'tasks' => $this->mcpTasksOperation($tool, $arguments),
            'documents' => $this->mcpDocumentsOperation($tool, $arguments),
            'crm' => $this->mcpCrmOperation($tool, $arguments),
            default => null,
        };
        if (is_string($commentOperation) && str_ends_with($commentOperation, '.comment')) {
            return 'read';
        }
        if ($module === 'gitea'
            && $tool === 'shd_gitea_issue_write'
            && in_array(trim((string) ($arguments['method'] ?? '')), ['add_comment', 'edit_comment'], true)) {
            return 'read';
        }
        if ($module === 'pdf-scheme-editor' && in_array($tool, [
            'shd_pdf_scheme_editor_description_comment',
            'shd_pdf_scheme_editor_point_discussion',
            'shd_create_scheme_description_comment',
            'shd_update_scheme_description_comment',
            'shd_resolve_scheme_description_comment',
            'shd_save_scheme_point_discussion',
            'shd_resolve_scheme_point_discussion',
        ], true)) {
            return 'read';
        }
        if ($module === 'discussions') {
            $discussionOperation = $this->mcpDiscussionOperation($tool, $arguments);
            if (in_array($discussionOperation, [
                'discussions.read',
                'discussions.comment',
                'discussions.edit',
            ], true)) {
                return 'read';
            }
        }
        $grafanaPolicy = app(\App\Services\Grafana\GrafanaMcpToolPolicy::class);
        if ($grafanaPolicy->isProjectScoped($tool)) {
            $grafanaOperation = $grafanaPolicy->operationFor($tool);
            if ($grafanaOperation === 'grafana.read') {
                return 'read';
            }
            if ($grafanaOperation === 'grafana.manage') {
                return 'edit';
            }
        }
        if ($module === 'home-app') {
            foreach (app(\App\Mcp\Catalog\HomeAppToolCatalogProvider::class)->tools() as $homeAppTool) {
                if ($homeAppTool->name() === $tool) {
                    return $homeAppTool->isReadOnly() ? 'read' : 'edit';
                }
            }

            return 'edit';
        }
        if ($this->mcpToolModule($tool, (array) ($payload['params']['arguments'] ?? [])) === 'files') {
            $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
            $filesOperation = $this->mcpFilesOperation($tool, $arguments);
            if (in_array($filesOperation, ['files.read', 'files.audit', 'files.export'], true)) {
                return 'read';
            }
        }
        if ($this->mcpToolModule($tool, (array) ($payload['params']['arguments'] ?? [])) === 'airbase') {
            $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
            $airBaseOperations = $this->mcpAirBaseOperations($tool, $arguments);
            if ($airBaseOperations !== null
                && $airBaseOperations !== []
                && array_diff($airBaseOperations, ['airbase.custom.read', 'airbase.read', 'airbase.audit', 'airbase.export']) === []) {
                return 'read';
            }
        }
        if (in_array($tool, [
            'shd_execute_controller_command',
            'shd_update_controller_device_profile',
            'shd_execute_controller_batch_command',
            'shd_update_controller_expert_settings',
            'shd_create_wb_rule',
            'shd_update_wb_rule',
            'shd_rename_wb_rule',
            'shd_set_wb_rule_state',
            'shd_delete_wb_rule',
            'shd_restore_wb_rule_version',
            'shd_create_loxone_scene',
            'shd_update_loxone_scene',
            'shd_rename_loxone_scene',
            'shd_delete_loxone_scene',
            'shd_create_loxone_mood',
            'shd_update_loxone_mood',
            'shd_activate_loxone_mood',
            'shd_reorder_loxone_mood',
            'shd_set_loxone_mood_favorite',
            'shd_delete_loxone_mood',
            'shd_create_loxone_calendar_entry',
            'shd_update_loxone_calendar_entry',
            'shd_delete_loxone_calendar_entry',
            'shd_create_loxone_user',
            'shd_update_loxone_user',
            'shd_delete_loxone_user',
            'shd_start_loxone_runner',
            'shd_stop_loxone_runner',
            'shd_restart_loxone_runner',
            'shd_start_alice_notify',
            'shd_stop_alice_notify',
            'shd_restart_alice_notify',
            'shd_start_alice_wb_runtime',
            'shd_stop_alice_wb_runtime',
            'shd_restart_alice_wb_runtime',
            'shd_start_alice_wb_notify',
            'shd_stop_alice_wb_notify',
            'shd_restart_alice_wb_notify',
            'shd_start_stations_runner',
            'shd_stop_stations_runner',
            'shd_restart_stations_runner',
            'shd_start_voice_agent_runner',
            'shd_stop_voice_agent_runner',
            'shd_restart_voice_agent_runner',
            'shd_restart_grafana_wb_telemetry',
            'shd_save_alice_selected_devices',
            'shd_agents_update_alice_runtime_settings',
            'shd_save_voice_agent_config',
            'shd_sync_voice_agent_config',
            'shd_test_voice_agent_rule',
            'shd_save_homekit_selected_devices',
            'shd_sync_homekit',
            'shd_restart_homekit',
            'shd_update_grafana_settings',
            'shd_grafana_project_dashboards_create',
            'shd_grafana_project_dashboards_delete',
        ], true)) {
            return 'edit';
        }

        if (str_starts_with($tool, 'shd_agents_') && ! in_array($tool, [
            'shd_agents_overview',
            'shd_agents_history',
            'shd_agents_get_controller_diagnostics',
            'shd_agents_run_controller_module_diagnostics',
            'shd_agents_get_controller_module_diagnostics_status',
            'shd_agents_get_controller_log_page',
            'shd_agents_get_user_agent_log_page',
            'shd_agents_get_controller_access_policies',
            'shd_agents_get_user_agent_access_policies',
            'shd_agents_get_diagnostics',
            'shd_agents_get_speed_test_status',
            'shd_agents_get_async_status',
            'shd_agents_access_rules',
            'shd_agents_exit_network',
            'shd_agents_exit_node_logs',
        ], true)) {
            return 'edit';
        }

        return preg_match('/\Ashd_(?:get|list|search|read|preview|render|download|stream|compare|validate|capabilities|history|metadata|schema|catalog|availability|slots|export|calculate)(?:_|\z)/', $tool) === 1
            ? 'read'
            : 'edit';
    }

}
