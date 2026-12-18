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
use App\Models\Transcription\AudioTranscription;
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

trait McpNotesAndFilesExecutionOperations
{

    private function mcpNotesOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $operation = $this->mcpNotesOperation($tool, $arguments);
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'notes') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpNotesSubject($tool, $arguments, is_array($scope) ? $scope : []);
        if (! app(NoteAccessService::class)->canOperationForUser($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP Notes operation access denied.', 403);
        }

        return null;
    }

    private function mcpNotesOperation(string $tool, array $arguments): ?string
    {
        return match ($tool) {
            'shd_list_note_spaces',
            'shd_list_note_collections',
            'shd_get_note_space_tree',
            'shd_list_note_pages',
            'shd_get_note_page',
            'shd_read_note_document',
            'shd_list_note_attachments',
            'shd_download_note_attachment',
            'shd_list_note_review_comments',
            'shd_list_note_quick_notes',
            'shd_list_note_audio_transcriptions',
            'shd_get_note_audio_transcription',
            'shd_list_note_templates',
            'shd_get_note_template',
            'shd_get_note_external_reference',
            'shd_get_note_backlinks',
            'shd_export_note_markdown',
            'shd_export_note_space_outline',
            'shd_list_note_databases',
            'shd_get_note_database',
            'shd_list_crm_notes',
            'shd_render_notes_widget',
            'shd_render_notes_tree_widget' => 'notes.read',
            'shd_search_note_blocks' => 'notes.read',
            'shd_search_notes' => 'notes.read',
            'shd_list_note_revisions',
            'shd_diff_note_revisions',
            'shd_get_note_revision' => 'notes.edit',
            'shd_list_note_operations' => 'notes.edit',
            'shd_update_note_space_presence',
            'shd_leave_note_space_presence' => 'notes.read',
            'shd_restore_note_revision' => 'notes.manage',
            'shd_apply_note_operations',
            'shd_update_note_page',
            'shd_replace_note_document',
            'shd_update_note_collection',
            'shd_move_note_collection',
            'shd_update_note_database',
            'shd_update_note_database_property',
            'shd_update_note_database_view',
            'shd_update_note_database_record' => 'notes.edit',
            'shd_create_note_quick_note',
            'shd_update_note_quick_note',
            'shd_delete_note_quick_note',
            'shd_create_note_page',
            'shd_create_note_template',
            'shd_create_note_page_from_template',
            'shd_import_note_markdown',
            'shd_create_note_database',
            'shd_create_note_database_property',
            'shd_create_note_database_view',
            'shd_create_note_database_record',
            'shd_duplicate_note_page',
            'shd_create_note_space',
            'shd_import_note_space_outline',
            'shd_import_note_pages' => 'notes.edit',
            'shd_delete_note_attachment' => 'notes.edit',
            'shd_upload_note_attachment' => 'notes.edit',
            'shd_upload_note_audio_transcription',
            'shd_retry_note_audio_transcription' => 'notes.create',
            'shd_delete_note_audio_transcription' => 'notes.delete',
            'shd_delete_note_database',
            'shd_delete_note_database_property',
            'shd_delete_note_database_view',
            'shd_delete_note_database_record' => 'notes.delete',
            'shd_archive_note_collection' => 'notes.archive',
            'shd_list_note_public_links' => 'notes.public_link',
            'shd_create_note_review_comment',
            'shd_set_note_review_comment_status' => 'notes.comment',
            'shd_list_note_members',
            'shd_list_note_member_candidates',
            'shd_grant_note_member',
            'shd_revoke_note_member',
            'shd_update_note_space',
            'shd_delete_note_space' => 'notes.manage',
            'shd_create_note_collection' => 'notes.edit',
            'shd_note_page_action' => match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'restore-revision' => 'notes.manage',
                'delete' => 'notes.archive',
                'create-public-link', 'revoke-public-link' => 'notes.public_link',
                default => 'notes.edit',
            },
            default => null,
        };
    }

    private function mcpNotesSubject(string $tool, array $arguments, array $scope = []): mixed
    {
        if (in_array($tool, ['shd_get_note_audio_transcription', 'shd_retry_note_audio_transcription', 'shd_delete_note_audio_transcription'], true)) {
            $uuid = (string) ($arguments['request_uuid'] ?? '');
            if (! Str::isUuid($uuid)) {
                return null;
            }
            $record = AudioTranscription::withTrashed($tool === 'shd_delete_note_audio_transcription')
                ->where('uuid', $uuid)->first();

            return $record === null ? null : NoteSpace::query()
                ->where('organization_id', (int) $record->organization_id)->find((int) $record->note_space_id);
        }

        $definitions = [
            ['keys' => ['space_id', 'note_space_id', 'space'], 'model' => NoteSpace::class, 'relation' => ''],
            ['keys' => ['page_id', 'source_page_id', 'page'], 'model' => NotePage::class, 'relation' => 'space'],
            ['keys' => ['collection_id', 'collection'], 'model' => NoteCollection::class, 'relation' => 'space'],
            ['keys' => ['database_id', 'database'], 'model' => NoteDatabase::class, 'relation' => 'space'],
            ['keys' => ['revision_id', 'revision'], 'model' => NotePageRevision::class, 'relation' => 'page.space'],
            ['keys' => ['template_id', 'template'], 'model' => NoteTemplate::class, 'relation' => 'space'],
            ['keys' => ['attachment_id', 'attachment'], 'model' => NoteAttachment::class, 'relation' => 'page.space'],
            ['keys' => ['link_id', 'link'], 'model' => NotePublicLink::class, 'relation' => 'space'],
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
        if (preg_match('~(?:Ashd|shd)://notes/spaces/(\d+)(?:/|$)~i', $resource, $matches) === 1) {
            return NoteSpace::query()->find((int) $matches[1]);
        }

        $projectCode = trim((string) ($arguments['project_code'] ?? $arguments['project'] ?? $scope['project'] ?? ''));

        return $projectCode !== '' ? $projectCode : null;
    }

    /** @return array{status:int,body:string}|null */
    private function mcpFilesOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        $publicShareAccess = $this->mcpMediaPublicShareTransportAccess($tool);
        if ($publicShareAccess !== null) {
            $user = $this->validatedMcpUser;
            if (! $user instanceof ShdUser) {
                return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
            }
            if (! $this->userCanReadMcp($user, '', $publicShareAccess)) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            if ($organization === null
                || ! app(\App\Services\Organizations\OrganizationModuleAccess::class)->isEnabled($organization, 'files')
                || ! $user->hasOrganizationCapability('files.media.public_share', $organization, null, [
                    'request' => request(),
                    'transport' => 'mcp',
                    'transport_authenticated' => true,
                    'scope_probe' => false,
                ])) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }

            return null;
        }
        // Personal Files are scoped to the authenticated user by their controllers.
        if (in_array($tool, ['shd_list_personal_file_projects', 'shd_list_personal_files',
            'shd_search_personal_files', 'shd_get_personal_file_metadata'], true)) {
            $user = $this->validatedMcpUser;
            if (! $user instanceof ShdUser || ! $this->userCanReadMcp($user, '', 'read')) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }

            return null;
        }
        if (in_array($tool, ['shd_create_personal_folder', 'shd_upload_personal_file', 'shd_rename_personal_file',
            'shd_move_personal_files', 'shd_copy_personal_file', 'shd_delete_personal_files', 'shd_restore_personal_files'], true)) {
            $user = $this->validatedMcpUser;
            if (! $user instanceof ShdUser || ! $this->userCanReadMcp($user, '', 'edit')) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
            if ($tool === 'shd_delete_personal_files' && ($arguments['confirm'] ?? false) !== true) {
                return $this->jsonRpcError($payload, -32602, 'Confirmation is required.', 422);
            }

            return null;
        }
        $operation = $this->mcpFilesOperation($tool, $arguments);
        // Root Media checks current organization and resource access in its controllers.
        $access = $this->mcpRootMediaTransportAccess($tool);
        if ($access !== null && $operation === null) {
            $user = $this->validatedMcpUser;
            if (! $user instanceof ShdUser || ! $this->userCanReadMcp($user, '', $access)) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
            return null;
        }
        if ($operation === null && $this->mcpToolModule($tool, $arguments) !== 'files') {
            return null;
        }
        if ($operation === null) {
            return $this->jsonRpcError($payload, -32003, 'MCP Files operation is not registered.', 403);
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        if ($tool === 'shd_get_file_office_link' && ($arguments['mode'] ?? 'view') === 'edit'
            && ! $this->userCanReadMcp($user, '', 'edit')) {
            return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
        }

        if (in_array($tool, ['shd_set_project_media_favorite', 'shd_set_project_media_album_favorite',
            'shd_mutate_project_media_album', 'shd_change_project_media_album_access',
            'shd_share_project_media_to_project_album',
            'shd_retry_project_media_processing', 'shd_update_project_media_asset_metadata',
            'shd_archive_project_media_asset', 'shd_restore_project_media_asset',
            'shd_attach_entity_media_reference', 'shd_detach_entity_media_reference',
            'shd_attach_entity_root_media_reference', 'shd_detach_entity_root_media_reference'], true)
            && ! $this->userCanReadMcp($user, '', 'edit')) {
            return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
        }

        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpFilesSubject($arguments, is_array($scope) ? $scope : []);
        if (! app(FilesAccessService::class)->canOperationForUser($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
        }
        if ($tool === 'shd_share_project_media_to_project_album') {
            $sourceProject = trim((string) ($arguments['source_project'] ?? ''));
            if ($sourceProject === '' || ! app(FilesAccessService::class)->canOperationForUser($user, 'files.share', $sourceProject)) {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
        }
        if (in_array($tool, ['shd_list_entity_media_references', 'shd_attach_entity_media_reference', 'shd_detach_entity_media_reference',
            'shd_list_entity_root_media_references', 'shd_attach_entity_root_media_reference', 'shd_detach_entity_root_media_reference'], true)) {
            $ownerProject = trim((string) ($scope['project'] ?? ''));
            if ($ownerProject === '') {
                return $this->jsonRpcError($payload, -32003, 'MCP Files operation access denied.', 403);
            }
            request()->attributes->set('mcp_media_reference_owner_project', $ownerProject);
        }

        return null;
    }

    private function mcpMediaPublicShareTransportAccess(string $tool): ?string
    {
        return match ($tool) {
            'shd_list_media_public_shares' => 'read',
            'shd_create_media_public_share', 'shd_revoke_media_public_share' => 'edit',
            default => null,
        };
    }

    private function mcpRootMediaTransportAccess(string $tool): ?string
    {
        return match ($tool) {
            'shd_list_root_media_assets', 'shd_get_root_media_asset', 'shd_list_root_media_albums',
            'shd_list_root_media_trash', 'shd_get_root_media_asset_access', 'shd_get_root_media_album_access',
            'shd_download_root_media_asset',
            'shd_list_project_media_albums', 'shd_list_media_public_shares' => 'read',
            'shd_set_root_media_favorite', 'shd_set_root_media_album_favorite', 'shd_mutate_root_media_album',
            'shd_update_root_media_asset_metadata', 'shd_retry_root_media_processing', 'shd_archive_root_media_album',
            'shd_change_root_media_lifecycle', 'shd_share_root_media_to_project_album',
            'shd_change_root_media_album_access', 'shd_change_root_media_asset_access',
            'shd_set_project_media_album_favorite', 'shd_share_project_media_to_project_album',
            'shd_create_media_public_share', 'shd_revoke_media_public_share' => 'edit',
            default => null,
        };
    }

    private function mcpFilesOperation(string $tool, array $arguments): ?string
    {
        if ($tool === 'shd_get_file_office_link') {
            return ($arguments['mode'] ?? 'view') === 'edit' ? 'files.edit' : 'files.read';
        }

        if ($tool === 'shd_create_file_action') {
            return match (strtolower(trim((string) ($arguments['action'] ?? '')))) {
                'share-link' => 'files.share',
                'zip-link' => 'files.export',
                'rename', 'move' => 'files.edit',
                'delete' => 'files.delete',
                default => null,
            };
        }

        return match ($tool) {
            'shd_list_files',
            'shd_search_files',
            'shd_list_file_collections',
            'shd_get_file_link',
            'shd_get_file_metadata',
            'shd_list_project_media', 'shd_list_project_media_albums', 'shd_list_project_album_shared_media',
            'shd_download_project_album_shared_media',
            'shd_list_entity_media_references',
            'shd_attach_entity_media_reference',
            'shd_detach_entity_media_reference',
            'shd_list_entity_root_media_references',
            'shd_attach_entity_root_media_reference',
            'shd_detach_entity_root_media_reference',
            'shd_get_project_media_metadata',
            'shd_get_project_media_asset',
            'shd_get_project_media_trash_entry',
            'shd_set_project_media_favorite',
            'shd_set_project_media_album_favorite',
            'shd_render_files_widget' => 'files.read',
            'shd_stream_file',
            'shd_create_file_zip_link' => 'files.export',
            'shd_get_file_versions' => 'files.audit',
            'shd_upload_file',
            'shd_mutate_project_media_album',
            'shd_restore_project_media_asset',
            'shd_update_project_media_asset_metadata',
            'shd_retry_project_media_processing',
            'shd_create_folder' => 'files.edit',
            'shd_copy_file',
            'shd_replace_file' => 'files.edit',
            'shd_create_file_share_link', 'shd_change_project_media_album_access', 'shd_get_project_media_album_access', 'shd_share_project_media_to_project_album' => 'files.share',
            'shd_archive_project_media_asset' => 'files.delete',
            'shd_restore_file_version' => 'files.manage',
            default => null,
        };
    }

    private function mcpFilesSubject(array $arguments, array $scope = []): mixed
    {
        $payload = is_array($arguments['payload'] ?? null) ? $arguments['payload'] : [];
        $meta = is_array($arguments['meta'] ?? null) ? $arguments['meta'] : [];
        $sourceArgs = is_array($meta['sourceArgs'] ?? null) ? $meta['sourceArgs'] : [];
        $projectCode = trim((string) (
            $arguments['project_code']
            ?? $arguments['project']
            ?? $payload['project_code']
            ?? $payload['project']
            ?? $sourceArgs['project_code']
            ?? $sourceArgs['project']
            ?? $scope['project']
            ?? ''
        ));
        if ($projectCode !== '') {
            return $projectCode;
        }

        foreach ((array) ($arguments['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $projectCode = trim((string) ($item['project_code'] ?? ''));
            if ($projectCode !== '') {
                return $projectCode;
            }
        }

        return null;
    }

}
