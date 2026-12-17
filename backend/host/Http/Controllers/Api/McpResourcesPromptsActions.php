<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Api\McpAccessToken;
use App\Models\Api\McpOauthToken;
use App\Models\Crm\CrmActivity;
use App\Models\Crm\CrmCompany;
use App\Models\Crm\CrmContact;
use App\Models\Crm\CrmDeal;
use App\Models\Crm\CrmEntityLink;
use App\Models\Crm\CrmLead;
use App\Models\Crm\CrmNote;
use App\Models\Crm\CrmReminder;
use App\Models\Discussions\DiscussionAttachment;
use App\Models\Discussions\DiscussionChannel;
use App\Models\Discussions\DiscussionMessage;
use App\Models\Discussions\DiscussionTopic;
use App\Models\Documents\DocumentContract;
use App\Models\Finance\FinanceAttachment;
use App\Models\Finance\FinanceDocument;
use App\Models\Finance\FinancePayment;
use App\Models\Finance\FinanceProject;
use App\Models\Inventory\InventoryAssetMaintenance;
use App\Models\Inventory\InventoryItem;
use App\Models\Inventory\InventoryProcurementRequest;
use App\Models\Inventory\InventoryReservation;
use App\Models\Inventory\InventoryStocktake;
use App\Models\Notes\NoteCollection;
use App\Models\Notes\NoteDatabase;
use App\Models\Notes\NotePage;
use App\Models\Notes\NotePageRevision;
use App\Models\Notes\NoteSpace;
use App\Models\Notes\NoteTemplate;
use App\Models\Projects\ProjectRepo;
use App\Models\Proposals\ProposalRequest;
use App\Models\Tasks\Task;
use App\Models\Tasks\TaskProject;
use App\Models\Users\ShdUser;
use App\Services\Audit\SystemActivityLogService;
use App\Services\Discussions\EmbeddedDiscussionAccessResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

trait McpResourcesPromptsActions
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
        $grafanaProjectTool = app(\App\Services\Grafana\GrafanaMcpToolPolicy::class)->isProjectScoped($tool);
        $scopeModules = [];
        $projectReferenceModule = '';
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
            || str_contains($tool, 'grafana')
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
            str_contains($tool, 'grafana') => 'grafana',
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
        if (! $sourceTool && ! $hasProjectArgument && $projectIds === [] && $scopeModules === [] && ($project === '' || $controller === '') && ! $globalScopeTool && ! $entityScopePresent && ! $grafanaProjectTool) {
            return null;
        }
        if ($project === '' && ! $sourceTool && ! $hasProjectArgument && $projectIds === [] && $scopeModules === [] && ! $globalScopeTool && ! $entityScopePresent && ! $grafanaProjectTool) {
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
        $projectRequired = $sourceTool || $hasProjectArgument || $projectIds !== [] || $controller !== '' || $grafanaProjectTool;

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

    /** @return array{known:bool,project:string} */
    private function mcpNoteSpaceProjectScope(int $spaceId): array
    {
        if ($spaceId < 1) {
            return ['known' => false, 'project' => ''];
        }

        $space = NoteSpace::query()->find($spaceId);
        if (! $space instanceof NoteSpace) {
            return ['known' => false, 'project' => ''];
        }

        return [
            'known' => true,
            'project' => trim((string) ($space->project_code ?? '')),
        ];
    }

    /** @param array<string,mixed> $arguments @return array{project:string,module:string}|null */
    private function mcpEntityProjectScope(string $tool, array $arguments): ?array
    {
        if (in_array(strtolower(trim($tool)), ['shd_list_entity_media_references', 'shd_attach_entity_media_reference', 'shd_detach_entity_media_reference',
            'shd_list_entity_root_media_references', 'shd_attach_entity_root_media_reference', 'shd_detach_entity_root_media_reference'], true)) {
            $module = strtolower(trim((string) ($arguments['module'] ?? '')));
            $entityId = trim((string) ($arguments['entity_id'] ?? ''));
            if (! in_array($module, ['tasks', 'documents'], true) || ! ctype_digit($entityId) || (int) $entityId < 1) {
                return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE, 'project_required' => true];
            }
            $record = ($module === 'tasks' ? Task::class : DocumentContract::class)::query()->useWritePdo()
                ->when($module === 'tasks', static fn ($query) => $query->with('project'))->find((int) $entityId);
            if (! $record || ($module === 'tasks' && (! $record->project instanceof TaskProject || ! $record->project->isSiteProject()))) {
                return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE, 'project_required' => true];
            }
            $project = trim((string) ($module === 'tasks' ? $record->project->project_code : $record->project_code));
            return ['project' => $project, 'module' => $module, 'project_required' => true];
        }
        if (strtolower(trim($tool)) !== 'shd_attach_file_to_entity') {
            $module = $this->mcpToolModule($tool, $arguments);
            $definitions = match ($module) {
                'tasks' => [
                    ['keys' => ['task_id', 'task'], 'model' => Task::class, 'relation' => 'project', 'project_required' => true],
                ],
                'documents' => [
                    ['keys' => ['contract_id', 'contract'], 'model' => DocumentContract::class, 'relation' => '', 'project_required' => false],
                ],
                'finance' => [
                    ['keys' => ['document_id', 'document'], 'model' => FinanceDocument::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['payment_id', 'payment'], 'model' => FinancePayment::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['attachment_id', 'attachment'], 'model' => FinanceAttachment::class, 'relation' => 'attachable', 'project_required' => false],
                ],
                'notes' => [
                    ['keys' => ['space_id', 'note_space_id', 'space'], 'model' => NoteSpace::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['page_id', 'source_page_id', 'page'], 'model' => NotePage::class, 'relation' => 'space', 'project_required' => false],
                    ['keys' => ['collection_id', 'collection'], 'model' => NoteCollection::class, 'relation' => 'space', 'project_required' => false],
                    ['keys' => ['database_id', 'database'], 'model' => NoteDatabase::class, 'relation' => 'space', 'project_required' => false],
                    ['keys' => ['revision_id', 'revision'], 'model' => NotePageRevision::class, 'relation' => 'page.space', 'project_required' => false],
                    ['keys' => ['template_id', 'template'], 'model' => NoteTemplate::class, 'relation' => 'space', 'project_required' => false],
                ],
                'discussions' => [
                    ['keys' => ['channel_id', 'channel'], 'model' => DiscussionChannel::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['topic_id', 'topic'], 'model' => DiscussionTopic::class, 'relation' => 'channel', 'project_required' => false],
                    ['keys' => ['message_id', 'message'], 'model' => DiscussionMessage::class, 'relation' => 'topic.channel', 'project_required' => false],
                    ['keys' => ['attachment_id', 'attachment'], 'model' => DiscussionAttachment::class, 'relation' => 'topic.channel', 'project_required' => false],
                ],
                'proposal' => [
                    ['keys' => ['proposal_id', 'proposal'], 'model' => ProposalRequest::class, 'relation' => '', 'project_required' => false, 'kind' => 'proposal'],
                ],
                'inventory' => [
                    ['keys' => ['item_id'], 'model' => InventoryItem::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['reservation_id'], 'model' => InventoryReservation::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['request_id'], 'model' => InventoryProcurementRequest::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['stocktake_id'], 'model' => InventoryStocktake::class, 'relation' => '', 'project_required' => false],
                    ['keys' => ['maintenance_id'], 'model' => InventoryAssetMaintenance::class, 'relation' => '', 'project_required' => false],
                ],
                default => [],
            };
            foreach ($definitions as $definition) {
                $identifier = $this->mcpScopeArgument($arguments, $definition['keys']);
                if (! $identifier['present']) {
                    continue;
                }
                $value = trim((string) $identifier['value']);
                $uuidIdentifier = $definition['model'] === InventoryItem::class;
                if ($value === '' || ($uuidIdentifier
                    ? ! Str::isUuid($value)
                    : (! ctype_digit($value) || (int) $value < 1))) {
                    return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE, 'project_required' => (bool) $definition['project_required']];
                }
                $record = $definition['model']::query()
                    ->when(
                        $module === 'inventory' && $tool === 'shd_delete_inventory_item' && $uuidIdentifier,
                        static fn ($query) => $query->withTrashed(),
                    )
                    ->when($definition['relation'] === 'project', static fn ($query) => $query->with('project'))
                    ->when($definition['relation'] === 'space', static fn ($query) => $query->with('space'))
                    ->when($definition['relation'] === 'page.space', static fn ($query) => $query->with('page.space'))
                    ->when($definition['relation'] === 'attachable', static fn ($query) => $query->with('attachable'))
                    ->when($definition['relation'] === 'channel', static fn ($query) => $query->with('channel'))
                    ->when($definition['relation'] === 'topic.channel', static fn ($query) => $query->with('topic.channel'))
                    ->find($uuidIdentifier ? $value : (int) $value);
                if ($record === null) {
                    if ($module === 'discussions') {
                        // A missing topic/message is answered by the canonical endpoint with
                        // not_found, exactly like a topic the user cannot read.
                        return ['project' => '', 'module' => 'discussions', 'project_required' => false];
                    }
                    if ($module === 'notes') {
                        $deleteReplayScope = $this->mcpNoteDatabaseDeleteReplayScope($tool, $arguments);
                        if ($deleteReplayScope !== null) {
                            return $deleteReplayScope;
                        }
                    }
                    return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE, 'project_required' => (bool) $definition['project_required']];
                }

                if (($definition['kind'] ?? '') === 'proposal') {
                    $meta = is_array($record->meta) ? $record->meta : [];
                    $project = trim((string) ($meta['project_code'] ?? ''));
                } elseif ($definition['relation'] === 'project') {
                    if ($module === 'tasks' && $record->project instanceof TaskProject && ! $record->project->isSiteProject()) {
                        // Standalone, company and personal task projects have no SHD project:
                        // the Tasks gate authorizes them by task project and organization.
                        return ['project' => '', 'module' => 'tasks', 'project_required' => false];
                    }
                    $project = trim((string) ($record->project?->project_code ?? ''));
                } elseif ($definition['relation'] === 'space') {
                    $project = trim((string) ($record->space?->project_code ?? ''));
                } elseif ($definition['relation'] === 'page.space') {
                    $project = trim((string) ($record->page?->space?->project_code ?? ''));
                } elseif ($definition['relation'] === 'attachable') {
                    $project = trim((string) ($record->attachable?->project_code ?? ''));
                } elseif ($definition['relation'] === 'channel') {
                    $project = trim((string) ($record->channel?->project_code ?? ''));
                } elseif ($definition['relation'] === 'topic.channel') {
                    $project = trim((string) ($record->topic?->channel?->project_code ?? ''));
                } else {
                    $project = trim((string) ($record->project_code ?? ''));
                }

                $scopeModule = $module;
                if ($module === 'discussions') {
                    $discussionChannel = $this->mcpDiscussionChannel($record);
                    $discussionModule = $discussionChannel instanceof DiscussionChannel
                        ? app(EmbeddedDiscussionAccessResolver::class)->moduleForChannel($discussionChannel)
                        : null;
                    if ($discussionModule !== null) {
                        $scopeModule = $discussionModule;
                    }
                }

                return [
                    'project' => $project,
                    'module' => $scopeModule,
                    'project_required' => (bool) $definition['project_required'],
                ];
            }

            if ($module === 'crm') {
                $section = strtolower(trim((string) ($arguments['section'] ?? '')));
                $crmDefinitions = [
                    'leads' => ['keys' => ['lead_id', 'entity_id'], 'model' => CrmLead::class],
                    'deals' => ['keys' => ['deal_id', 'entity_id'], 'model' => CrmDeal::class],
                    'companies' => ['keys' => ['company_id', 'entity_id'], 'model' => CrmCompany::class],
                    'contacts' => ['keys' => ['contact_id', 'entity_id'], 'model' => CrmContact::class],
                ];
                if (isset($crmDefinitions[$section])) {
                    $identifier = $this->mcpScopeArgument($arguments, $crmDefinitions[$section]['keys']);
                    if ($identifier['present']) {
                        $value = trim((string) $identifier['value']);
                        if ($value === '' || ! ctype_digit($value) || (int) $value < 1) {
                            return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                        }
                        $record = $crmDefinitions[$section]['model']::query()->withoutGlobalScopes()->find((int) $value);
                        if ($record === null) {
                            return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                        }

                        return [
                            'project' => trim((string) ($record->project_code ?? '')),
                            'module' => 'crm',
                            'project_required' => false,
                        ];
                    }
                }

                $entityType = strtolower(trim((string) ($arguments['entity_type'] ?? '')));
                $entityModels = [
                    'lead' => CrmLead::class,
                    'deal' => CrmDeal::class,
                    'company' => CrmCompany::class,
                    'contact' => CrmContact::class,
                ];
                $entityIdentifier = $this->mcpScopeArgument($arguments, ['entity_id']);
                if (isset($entityModels[$entityType]) && $entityIdentifier['present']) {
                    $value = trim((string) $entityIdentifier['value']);
                    if ($value === '' || ! ctype_digit($value) || (int) $value < 1) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }
                    $record = $entityModels[$entityType]::query()->withoutGlobalScopes()->find((int) $value);
                    if ($record === null) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }

                    return [
                        'project' => trim((string) ($record->project_code ?? '')),
                        'module' => 'crm',
                        'project_required' => false,
                    ];
                }

                $crmRelatedDefinitions = [
                    ['keys' => ['activity_id', 'activity'], 'model' => CrmActivity::class],
                    ['keys' => ['note_id', 'note'], 'model' => CrmNote::class],
                    ['keys' => ['reminder_id', 'reminder'], 'model' => CrmReminder::class],
                ];
                foreach ($crmRelatedDefinitions as $definition) {
                    $identifier = $this->mcpScopeArgument($arguments, $definition['keys']);
                    if (! $identifier['present']) {
                        continue;
                    }
                    $value = trim((string) $identifier['value']);
                    if ($value === '' || ! ctype_digit($value) || (int) $value < 1) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }
                    $record = $definition['model']::query()->withoutGlobalScopes()->find((int) $value);
                    if ($record === null) {
                        if ($definition['model'] === CrmReminder::class) {
                            $deleteReplayScope = $this->mcpCrmReminderDeleteReplayScope($tool, $arguments, (int) $value);
                            if ($deleteReplayScope !== null) {
                                return $deleteReplayScope;
                            }
                        }

                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }

                    return [
                        'project' => trim((string) ($record->project_code ?? '')),
                        'module' => 'crm',
                        'project_required' => false,
                    ];
                }

                $linkIdentifier = $this->mcpScopeArgument($arguments, ['link_id', 'entity_link_id', 'link']);
                if ($linkIdentifier['present']) {
                    $value = trim((string) $linkIdentifier['value']);
                    if ($value === '' || ! ctype_digit($value) || (int) $value < 1) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }
                    $link = CrmEntityLink::query()->withoutGlobalScopes()->find((int) $value);
                    if ($link === null) {
                        $deleteReplayScope = $this->mcpCrmLinkDeleteReplayScope($tool, $arguments);
                        if ($deleteReplayScope !== null) {
                            return $deleteReplayScope;
                        }

                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }
                    $entityModel = match (strtolower(trim((string) ($link->left_type ?? '')))) {
                        'lead' => CrmLead::class,
                        'deal' => CrmDeal::class,
                        'company' => CrmCompany::class,
                        'contact' => CrmContact::class,
                        default => null,
                    };
                    if ($entityModel === null) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }
                    $entity = $entityModel::query()->withoutGlobalScopes()->find((int) ($link->left_id ?? 0));
                    if ($entity === null) {
                        return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
                    }

                    return [
                        'project' => trim((string) ($entity->project_code ?? '')),
                        'module' => 'crm',
                        'project_required' => false,
                    ];
                }
            }

            return null;
        }

        $module = strtolower(trim((string) ($arguments['module'] ?? '')));
        $entityId = trim((string) ($arguments['entity_id'] ?? ''));
        $models = [
            'tasks' => Task::class,
            'documents' => DocumentContract::class,
            'crm' => CrmLead::class,
            'inventory' => InventoryItem::class,
        ];
        if ($module === 'finance') {
            $models['finance'] = match (strtolower(trim((string) ($arguments['entity_type'] ?? '')))) {
                'finance_payment' => FinancePayment::class,
                'finance_document' => FinanceDocument::class,
                default => null,
            };
        } elseif ($module === 'inventory') {
            $models['inventory'] = match (strtolower(trim((string) ($arguments['entity_type'] ?? '')))) {
                'inventory_item' => InventoryItem::class,
                'inventory_location' => \App\Models\Inventory\InventoryLocation::class,
                default => null,
            };
        }
        $validEntityId = $module === 'inventory'
            ? \Illuminate\Support\Str::isUuid($entityId)
            : ctype_digit($entityId) && (int) $entityId > 0;
        if (! isset($models[$module]) || ! is_string($models[$module]) || ! $validEntityId) {
            return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE];
        }

        $modelClass = $models[$module];
        $record = $modelClass::query()
            ->when($module === 'tasks', static fn ($query) => $query->with('project'))
            ->find($module === 'inventory' ? $entityId : (int) $entityId);
        if ($record === null) {
            return ['project' => '', 'module' => self::UNKNOWN_PROJECT_MODULE, 'project_required' => true];
        }

        $project = $module === 'tasks'
            ? trim((string) ($record->project?->project_code ?? ''))
            : trim((string) ($record->project_code ?? ''));

        return ['project' => $project, 'module' => $module, 'project_required' => $project !== ''];
    }

    private function mcpDiscussionChannel(mixed $subject): ?DiscussionChannel
    {
        if ($subject instanceof DiscussionChannel) {
            return $subject;
        }
        if ($subject instanceof DiscussionTopic) {
            $subject->loadMissing('channel');

            return $subject->channel instanceof DiscussionChannel ? $subject->channel : null;
        }
        if ($subject instanceof DiscussionMessage || $subject instanceof DiscussionAttachment) {
            $subject->loadMissing('topic.channel');
            $channel = $subject->topic?->channel;

            return $channel instanceof DiscussionChannel ? $channel : null;
        }

        return null;
    }

    /** @return array{project:string,module:string,project_required:bool}|null */
    private function mcpCrmLinkDeleteReplayScope(string $tool, array $arguments): ?array
    {
        $user = $this->validatedMcpUser;
        $linkId = filter_var($arguments['link'] ?? null, FILTER_VALIDATE_INT);
        $idempotencyKey = trim((string) ($arguments['idempotency_key'] ?? ''));
        if ($tool !== 'shd_unlink_crm_entities'
            || ! $user instanceof ShdUser
            || $linkId === false
            || $linkId < 1
            || $idempotencyKey === '') {
            return null;
        }

        try {
            $receipt = \Illuminate\Support\Facades\DB::connection((string) config('crm.connection', 'crm'))
                ->table('admin_mutation_receipts')
                ->where('operation', 'crm.link.delete')
                ->where('target_type', 'crm_entity_link')
                ->where('target_id', (string) $linkId)
                ->where('actor_user_id', (int) $user->getKey())
                ->where('idempotency_key_hash', hash('sha256', $idempotencyKey))
                ->first(['organization_id']);
            if ($receipt === null) {
                return null;
            }

            return ['project' => '', 'module' => 'crm', 'project_required' => false];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{project:string,module:string,project_required:bool}|null */
    private function mcpCrmReminderDeleteReplayScope(string $tool, array $arguments, int $reminderId): ?array
    {
        $user = $this->validatedMcpUser;
        $idempotencyKey = trim((string) ($arguments['idempotency_key'] ?? ''));
        if ($tool !== 'shd_delete_crm_reminder'
            || ! $user instanceof ShdUser
            || $reminderId < 1
            || $idempotencyKey === '') {
            return null;
        }

        try {
            $organizationId = (int) (app(\App\Services\Organizations\CurrentOrganizationResolver::class)
                ->currentOrganizationId($user, request()) ?? 0);
            if ($organizationId < 1) {
                return null;
            }

            $receipt = \Illuminate\Support\Facades\DB::connection((string) config('crm.connection', 'crm'))
                ->table('admin_mutation_receipts')
                ->where('operation', 'crm.reminder.delete')
                ->where('target_type', 'crm_reminder')
                ->where('target_id', $organizationId.':'.$reminderId)
                ->where('actor_user_id', (int) $user->getKey())
                ->where('idempotency_key_hash', hash('sha256', $idempotencyKey))
                ->exists();
            if (! $receipt) {
                return null;
            }

            return ['project' => '', 'module' => 'crm', 'project_required' => false];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{project:string,module:string,project_required:bool}|null */
    private function mcpNoteDatabaseDeleteReplayScope(string $tool, array $arguments): ?array
    {
        $user = $this->validatedMcpUser;
        $databaseId = filter_var($arguments['database_id'] ?? null, FILTER_VALIDATE_INT);
        $idempotencyKey = trim((string) ($arguments['idempotency_key'] ?? ''));
        if ($tool !== 'shd_delete_note_database'
            || ! $user instanceof ShdUser
            || $databaseId === false
            || $databaseId < 1
            || $idempotencyKey === '') {
            return null;
        }

        try {
            $receipt = \Illuminate\Support\Facades\DB::connection((string) config('notes.connection', 'notes'))
                ->table('admin_mutation_receipts')
                ->where('operation', 'notes.database.delete')
                ->where('target_type', 'note_database')
                ->where('target_id', (string) $databaseId)
                ->where('actor_user_id', (int) $user->getKey())
                ->where('idempotency_key_hash', hash('sha256', $idempotencyKey))
                ->first(['organization_id', 'response_json']);
            if ($receipt === null) {
                return null;
            }

            $payload = json_decode((string) $receipt->response_json, true);
            $spaceId = (int) (is_array($payload) ? ($payload['space_id'] ?? 0) : 0);
            if ($spaceId < 1) {
                return null;
            }

            $space = NoteSpace::query()
                ->where('organization_id', (int) $receipt->organization_id)
                ->find($spaceId);
            if (! $space instanceof NoteSpace) {
                return null;
            }

            $project = trim((string) ($space->project_code ?? ''));

            return [
                'project' => $project,
                'module' => 'notes',
                'project_required' => $project !== '',
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<string> $keys @return array{present:bool,value:string} */
    private function mcpScopeArgument(array $arguments, array $keys, bool $recursive = true): array
    {
        $wanted = array_fill_keys($keys, true);
        $walk = static function (mixed $value, int $depth) use (&$walk, $wanted, $recursive): array {
            if ($depth > 5 || ! is_array($value)) {
                return ['present' => false, 'value' => ''];
            }
            foreach ($value as $key => $child) {
                $key = (string) $key;
                if (isset($wanted[$key])) {
                    if (is_string($child) || is_int($child)) {
                        return ['present' => true, 'value' => trim((string) $child)];
                    }

                    return ['present' => true, 'value' => ''];
                }
            }

            if (! $recursive) {
                return ['present' => false, 'value' => ''];
            }
            foreach ($value as $child) {
                $found = $walk($child, $depth + 1);
                if ($found['present']) {
                    return $found;
                }
            }

            return ['present' => false, 'value' => ''];
        };

        return $walk($arguments, 0);
    }

    /** @param list<string> $keys @return list<string> */
    private function mcpScopeValues(array $arguments, array $keys, bool $recursive = true): array
    {
        $wanted = array_fill_keys($keys, true);
        $values = [];
        $walk = function (mixed $value, int $depth) use (&$walk, &$values, $wanted, $recursive): void {
            if ($depth > 5 || ! is_array($value)) {
                return;
            }
            foreach ($value as $key => $child) {
                $key = (string) $key;
                if (isset($wanted[$key])) {
                    if (is_string($child) || is_int($child)) {
                        $candidate = trim((string) $child);
                        if ($candidate !== '') {
                            $values[] = $candidate;
                        }
                    } elseif (is_array($child)) {
                        foreach ($child as $item) {
                            if (is_string($item) || is_int($item)) {
                                $candidate = trim((string) $item);
                                if ($candidate !== '') {
                                    $values[] = $candidate;
                                }
                            }
                        }
                    }
                }
            }
            if (! $recursive) {
                return;
            }
            foreach ($value as $child) {
                $walk($child, $depth + 1);
            }
        };
        $walk($arguments, 0);

        return array_values(array_unique($values));
    }

    /** @param array<string,mixed> $arguments @return list<string> */
    private function mcpSearchModules(array $arguments): array
    {
        $requested = $arguments['modules'] ?? self::SEARCH_MODULES;
        if (! is_array($requested) || $requested === []) {
            return self::SEARCH_MODULES;
        }

        $modules = [];
        foreach ($requested as $module) {
            $module = strtolower(trim((string) $module));
            if (! in_array($module, self::SEARCH_MODULES, true)) {
                return [self::UNKNOWN_PROJECT_MODULE];
            }
            $modules[] = $module;
        }

        return array_values(array_unique($modules));
    }

    private function mcpToolModule(string $tool, array $arguments): string
    {
        $tool = strtolower(trim($tool));
        if ($tool === 'shd_list_short_links') {
            return 'short-links';
        }
        if ($this->mcpTimeTrackingOperations($tool) !== null) {
            return 'time-tracking';
        }
        if ($tool === 'shd_list_document_notifications') {
            return 'notifications';
        }
        if ($tool === 'shd_create_linked_discussion_topic') {
            return 'discussions';
        }
        if ($tool === 'shd_create_knowledge_draft_from_discussion') {
            return 'knowledge';
        }
        if ($tool === 'shd_get_audit_history') {
            $argumentModule = strtolower(trim((string) ($arguments['module'] ?? '')));
            $normalizedArgumentModule = $this->normalizeMcpModule($argumentModule);
            $knownModules = array_flip($this->modules());

            return $argumentModule !== ''
                ? ($normalizedArgumentModule !== '' && (isset($knownModules[$normalizedArgumentModule]) || $normalizedArgumentModule === 'shared')
                    ? $normalizedArgumentModule
                    : self::UNKNOWN_PROJECT_MODULE)
                : '';
        }
        if (in_array($tool, ['shd_search', 'shd_search_universal'], true)) {
            return '';
        }
        if ($tool === 'shd_attach_file_to_entity') {
            return 'shared';
        }
        if ($this->mcpRootMediaTransportAccess($tool) !== null || in_array($tool, ['shd_list_project_media', 'shd_list_project_album_shared_media',
            'shd_download_project_album_shared_media',
            'shd_get_project_media_metadata', 'shd_get_project_media_asset', 'shd_set_project_media_favorite', 'shd_mutate_project_media_album',
            'shd_change_project_media_album_access', 'shd_retry_project_media_processing',
            'shd_update_project_media_asset_metadata', 'shd_archive_project_media_asset', 'shd_restore_project_media_asset',
            'shd_get_project_media_trash_entry',
            'shd_get_project_media_album_access',
            'shd_list_entity_media_references', 'shd_attach_entity_media_reference', 'shd_detach_entity_media_reference',
            'shd_list_entity_root_media_references', 'shd_attach_entity_root_media_reference', 'shd_detach_entity_root_media_reference'], true)) {
            return 'files';
        }
        if ($tool === 'shd_create_folder') {
            return 'files';
        }
        if (in_array($tool, ['shd_capabilities'], true)) {
            return 'transport-and-admin';
        }
        if (in_array($tool, ['shd_get_current_user', 'shd_update_current_user', 'shd_unlink_current_user_oidc'], true)) {
            return 'auth-profile';
        }
        if (in_array($tool, [
            'shd_list_contracts',
            'shd_get_contract',
            'shd_generate_contract_from_template',
        ], true)) {
            return 'documents';
        }
        if (str_starts_with($tool, 'shd_admin_')) {
            return 'transport-and-admin';
        }
        if ($tool === 'shd_agents_update_alice_runtime_settings'
            || str_contains($tool, 'alice')
            || str_contains($tool, 'homekit')
            || str_contains($tool, 'voice_agent')
            || str_contains($tool, 'grafana')
            || str_contains($tool, 'wb_rule')
            || str_contains($tool, 'loxone')
            || str_contains($tool, 'stations')
            || str_starts_with($tool, 'shd_get_controller_source_')
            || $tool === 'shd_get_controller_state_statistics'
            || str_starts_with($tool, 'shd_get_controller_live_')
            || str_starts_with($tool, 'shd_execute_controller_')
            || str_starts_with($tool, 'shd_preview_controller_')
            || str_starts_with($tool, 'shd_update_controller_')
        ) {
            return 'controller-integrations';
        }
        if (str_starts_with($tool, 'shd_agents_')
            || in_array($tool, ['shd_get_agent_settings', 'shd_get_agent_notifications', 'shd_get_controller_status', 'shd_update_agent', 'shd_update_agent_notifications', 'shd_archive_agent', 'shd_reboot_agent', 'shd_disconnect_agent', 'shd_delete_agent'], true)) {
            return 'agents';
        }
        if (in_array($tool, [
            'shd_create_procurement_shipment',
            'shd_receive_procurement_shipment',
            'shd_create_stocktake',
            'shd_add_stocktake_results',
            'shd_complete_stocktake',
            'shd_apply_stocktake_adjustments',
            'shd_assign_inventory_asset',
            'shd_return_inventory_asset',
            'shd_add_asset_maintenance',
            'shd_create_procurement_request',
            'shd_add_procurement_items',
            'shd_approve_procurement_request',
            'shd_close_asset_maintenance',
            'shd_bulk_upsert_inventory_items',
        ], true)) {
            return 'inventory';
        }
        // Finance tools whose names would otherwise match the generic "project"/"realtime" tokens first.
        if (in_array($tool, [
            'shd_save_exchange_rate',
            'shd_delete_exchange_rate',
            'shd_save_finance_project',
            'shd_delete_finance_project',
            'shd_list_finance_realtime_events',
            'shd_export_finance_document_pdf',
            'shd_export_finance_csv',
        ], true)) {
            return 'finance';
        }

        $prefixes = [
            'shd_calls_' => 'calls',
            'shd_airbase_' => 'airbase',
            'shd_finance_' => 'finance',
            'shd_crm_' => 'crm',
            'shd_inventory_' => 'inventory',
            'shd_discussion_' => 'discussions',
            'shd_document_' => 'documents',
            'shd_documents_' => 'documents',
            'shd_file_' => 'files',
            'shd_files_' => 'files',
            'shd_note_' => 'notes',
            'shd_notes_' => 'notes',
            'shd_task_' => 'tasks',
            'shd_tasks_' => 'tasks',
            'shd_scheduling_' => 'scheduling',
            'shd_calendar_' => 'calendar',
            'shd_list_calendars' => 'calendar',
            'shd_list_calendar_events' => 'calendar',
            'shd_get_calendar_event' => 'calendar',
            'shd_find_free_slots' => 'calendar',
            'shd_get_calendar_sync_status' => 'calendar',
            'shd_prepare_meeting_brief' => 'calendar',
            'shd_create_calendar_event' => 'calendar',
            'shd_update_calendar_event' => 'calendar',
            'shd_delete_calendar_event' => 'calendar',
            'shd_respond_calendar_invite' => 'calendar',
            'shd_create_event_meeting_note' => 'calendar',
            'shd_log_calendar_events_to_time_tracking' => 'calendar',
            'shd_open_calendar_event_discussion' => 'calendar',
            'shd_attach_calendar_event_knowledge' => 'calendar',
            'shd_render_calendar_agenda_widget' => 'calendar',
            'shd_service_desk_' => 'service-desk',
            'shd_secrets_' => 'secrets',
            'shd_monitoring_' => 'agents',
            'shd_installed_assets_' => 'installed-assets',
            'shd_quizzes_' => 'quizzes',
            'shd_export_' => 'export',
            'shd_transcription_' => 'transcription',
            'shd_commissioning_' => 'commissioning',
            'shd_procurement_' => 'procurement',
            'shd_training_' => 'training',
            'shd_client_cabinet_' => 'project-client-cabinet',
            'shd_stickers_' => 'stickers',
            'shd_search_index_diagnostics' => 'search',
            'shd_get_telegram_assistant_settings' => 'telegram',
            'shd_service_' => 'services',
            'shd_services_' => 'services',
            'shd_proposal_' => 'proposal',
            'shd_pdf_scheme_editor_' => 'pdf-scheme-editor',
            'shd_mail_' => 'auth-profile',
            'shd_blog_' => 'blog',
            'shd_backups_' => 'backups',
            'backups_' => 'backups',
            'shd_project_edit_' => 'project-edit',
            'shd_home_app_' => 'home-app',
            'shd_repository_code_' => 'repository-code',
            'shd_panel_visualization_' => 'panel-visualization',
            'shd_logical_scheme_' => 'logical-schemes',
            'shd_list_logical_schemes' => 'logical-schemes',
            'shd_get_logical_scheme' => 'logical-schemes',
            'shd_create_logical_scheme' => 'logical-schemes',
            'shd_manage_logical_scheme' => 'logical-schemes',
            'shd_scheme_v2_' => 'scheme-editor-v2',
            'shd_scheme_' => 'pdf-scheme-editor',
            'shd_notification_' => 'notifications',
            'shd_notifications_' => 'notifications',
            'shd_organization_' => 'organizations',
            'shd_organizations_' => 'organizations',
            'shd_gitea_' => 'gitea',
            'shd_short_link' => 'short-links',
            'shd_status_page_' => 'status-page',
            'shd_start_realtime' => 'realtime',
            'shd_get_realtime' => 'realtime',
            'shd_terminate_realtime' => 'realtime',
            'shd_get_project' => 'projects-core',
            'shd_list_project' => 'projects-core',
            'shd_render_project' => 'projects-core',
        ];
        foreach ($prefixes as $prefix => $module) {
            if (str_starts_with($tool, $prefix)) {
                return $module;
            }
        }
        if (str_contains($tool, '_task_work_report')
            || str_contains($tool, '_task_qc_')
            || str_contains($tool, '_commissioning_')
            || in_array($tool, ['shd_list_field_review_queue', 'shd_get_field_plan_fact_summary'], true)
        ) {
            return 'commissioning';
        }
        if (str_contains($tool, '_procurement_')) {
            return 'procurement';
        }

        // Tasks tools often also name a project (shd_get_task_project_meta,
        // shd_create_task_project, ...); the task token owns them, not projects-core.
        if (preg_match('/^shd_(?:[a-z0-9]+_)*tasks?(?:_|$)/', $tool) === 1) {
            return 'tasks';
        }

        // Notes document tools (shd_read_note_document, shd_replace_note_document) name both
        // tokens; they belong to Notes, not to the documents module.
        if (str_contains($tool, '_note_') && str_contains($tool, '_document')) {
            return 'notes';
        }

        $tokens = [
            'agents' => 'agents',
            'project' => 'projects-core',
            'logical_scheme' => 'logical-schemes',
            'scheme_v2' => 'scheme-editor-v2',
            'scheme' => 'pdf-scheme-editor',
            'realtime' => 'realtime',
            'pdf_scheme_editor' => 'pdf-scheme-editor',
            'short_link' => 'short-links',
            'status_page' => 'status-page',
            'airbase' => 'airbase',
            'finance' => 'finance',
            'crm' => 'crm',
            'inventory' => 'inventory',
            'discussion' => 'discussions',
            'document' => 'documents',
            'file' => 'files',
            'knowledge' => 'knowledge',
            'note' => 'notes',
            'task' => 'tasks',
            'scheduling' => 'scheduling',
            'calendar' => 'calendar',
            'service' => 'services',
            'proposal' => 'proposal',
            'notification' => 'notifications',
            'organization' => 'organizations',
            'gitea' => 'gitea',
        ];
        foreach ($tokens as $token => $module) {
            if (str_contains($tool, '_'.$token)) {
                return $module;
            }
        }

        return '';
    }

    private function normalizeMcpModule(string $module): string
    {
        return match (strtolower(trim($module))) {
            'controller_integrations' => 'controller-integrations',
            'pdf_scheme_editor', 'schemes' => 'pdf-scheme-editor',
            'scheme_editor_v2' => 'scheme-editor-v2',
            'logical_schemes' => 'logical-schemes',
            'short_links' => 'short-links',
            'time_tracking' => 'time-tracking',
            'projects', 'project' => 'projects-core',
            'proposals' => 'proposal',
            'cal', 'calendar_agenda', 'calendar-agenda' => 'calendar',
            default => strtolower(trim($module)),
        };
    }

    /** @return array<string,mixed>|null */
    private function mcpResourceProjectScope(string $resource): ?array
    {
        if (preg_match('~\Aproject://([^/]+)/home/(?:topology|live-state)\z~', $resource, $matches) === 1) {
            return ['project' => rawurldecode($matches[1]), 'module' => 'controller-integrations', 'resource' => $resource];
        }
        if (preg_match('~\Acontroller://([^/]+)/([^/]+)/(?:topology|inventory|device/[^/]+/(?:profile|settings-schema))\z~', $resource, $matches) === 1) {
            return [
                'project' => rawurldecode($matches[1]),
                'controller' => rawurldecode($matches[2]),
                'module' => 'controller-integrations',
                'resource' => $resource,
            ];
        }

        $entityScope = $this->mcpResourceEntityProjectScope($resource);
        if (is_array($entityScope)) {
            return $entityScope;
        }

        $parsed = parse_url($resource);
        if (($parsed['scheme'] ?? '') === 'shd' && ($parsed['host'] ?? '') === 'projects') {
            $segments = explode('/', trim((string) ($parsed['path'] ?? ''), '/'));
            $project = rawurldecode((string) array_shift($segments));
            if ($project === '') {
                return null;
            }
            $module = match (true) {
                $segments === [] => 'projects-core',
                count($segments) === 1 && $segments[0] === 'summary' => 'projects-core',
                count($segments) === 2 && $segments[0] === 'airbase' && $segments[1] === 'tables' => 'airbase',
                count($segments) === 4 && $segments[0] === 'airbase' && $segments[1] === 'tables' && $segments[3] === 'schema' && $segments[2] !== '' => 'airbase',
                count($segments) === 1 && in_array($segments[0], ['tasks', 'discussions', 'files', 'documents', 'pdf-scheme-editor', 'scheme-editor-v2', 'finance', 'crm', 'inventory', 'agents', 'proposals'], true) => match ($segments[0]) {
                    'tasks' => 'tasks',
                    'discussions' => 'discussions',
                    'files' => 'files',
                    'documents' => 'documents',
                    'pdf-scheme-editor' => 'pdf-scheme-editor',
                    'scheme-editor-v2' => 'scheme-editor-v2',
                    'finance' => 'finance',
                    'crm' => 'crm',
                    'inventory' => 'inventory',
                    'agents' => 'agents',
                    'proposals' => 'proposal',
                },
                default => self::UNKNOWN_PROJECT_MODULE,
            };

            return [
                'project' => $project,
                'module' => $module,
                'resource' => $resource,
            ];
        }

        $realtime = $this->realtimeSubscriptionForUri($resource);
        if (is_array($realtime)) {
            $scope = [
                'module' => trim((string) ($realtime['module'] ?? 'realtime')),
                'resource' => $resource,
            ];
            $projectCode = trim((string) ($realtime['project_code'] ?? ''));
            if ($projectCode !== '') {
                $scope['project'] = $projectCode;
            }
            $baseCode = trim((string) ($realtime['base_code'] ?? ''));
            if ($baseCode !== '') {
                $scope['base_code'] = $baseCode;
            }

            $taskProjectId = trim((string) ($realtime['task_project_id'] ?? ''));
            if ($taskProjectId !== '') {
                $scope['project_id'] = $taskProjectId;
                $scope['project_ids'] = [$taskProjectId];
                $scope['project_reference_module'] = 'tasks';
                $scope['modules'] = ['tasks'];
            }

            $noteSpaceId = trim((string) ($realtime['note_space_id'] ?? ''));
            if ($noteSpaceId !== '') {
                $noteScope = $this->mcpNoteSpaceProjectScope((int) $noteSpaceId);
                $scope['modules'] = ['notes'];
                if (! (bool) ($noteScope['known'] ?? false)) {
                    $scope['module'] = self::UNKNOWN_PROJECT_MODULE;
                } elseif (trim((string) ($noteScope['project'] ?? '')) !== '') {
                    $scope['project'] = trim((string) $noteScope['project']);
                    $scope['project_required'] = true;
                }
            }

            $notePageId = trim((string) ($realtime['note_page_id'] ?? ''));
            if ($notePageId !== '') {
                $scope['note_page_id'] = $notePageId;
            }
            foreach (['table_id', 'view_id'] as $surfaceKey) {
                $surfaceId = trim((string) ($realtime[$surfaceKey] ?? ''));
                if ($surfaceId !== '') {
                    $scope[$surfaceKey] = $surfaceId;
                }
            }

            return $scope;
        }

        return null;
    }

    /** @return array<string,mixed>|null */
    private function mcpResourceEntityProjectScope(string $resource): ?array
    {
        $definitions = [
            '~\Ashd://documents/contracts/([^/]+)\z~' => ['module' => 'documents', 'model' => DocumentContract::class, 'kind' => 'project_code'],
            '~\Ashd://finance/documents/([^/]+)\z~' => ['module' => 'finance', 'model' => FinanceDocument::class, 'kind' => 'project_code'],
            '~\Ashd://notes/spaces/([^/]+)/tree\z~' => ['module' => 'notes', 'model' => NoteSpace::class, 'kind' => 'note_space'],
            '~\Ashd://proposals/([^/]+)\z~' => ['module' => 'proposal', 'model' => ProposalRequest::class, 'kind' => 'proposal'],
        ];
        foreach ($definitions as $pattern => $definition) {
            if (preg_match($pattern, $resource, $matches) !== 1) {
                continue;
            }

            $identifier = trim((string) ($matches[1] ?? ''));
            if ($identifier === '' || ! ctype_digit($identifier) || (int) $identifier < 1) {
                return ['module' => self::UNKNOWN_PROJECT_MODULE, 'resource' => $resource];
            }

            if ($definition['kind'] === 'note_space') {
                $scope = $this->mcpNoteSpaceProjectScope((int) $identifier);
                if (! (bool) ($scope['known'] ?? false)) {
                    return ['module' => self::UNKNOWN_PROJECT_MODULE, 'resource' => $resource];
                }

                return [
                    'project' => trim((string) ($scope['project'] ?? '')),
                    'module' => 'notes',
                    'resource' => $resource,
                ];
            }

            $record = $definition['model']::query()->find((int) $identifier);
            if ($record === null) {
                return ['module' => self::UNKNOWN_PROJECT_MODULE, 'resource' => $resource];
            }

            if ($definition['kind'] === 'proposal') {
                $meta = is_array($record->meta) ? $record->meta : [];
                $project = trim((string) ($meta['project_code'] ?? ''));
            } else {
                $project = trim((string) ($record->project_code ?? ''));
            }

            return [
                'project' => $project,
                'module' => $definition['module'],
                'resource' => $resource,
            ];
        }

        return null;
    }

    private function mcpProjectReference(string $kind, string $value, string $module): ?ProjectRepo
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if ($kind === 'code') {
            return ProjectRepo::query()
                ->whereRaw('LOWER(project_code) = ?', [mb_strtolower($value)])
                ->first();
        }
        if ($kind !== 'id' || ! ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        $projectCode = match ($module) {
            'tasks', 'time-tracking' => TaskProject::query()->whereKey((int) $value)->value('project_code'),
            'finance' => FinanceProject::query()->whereKey((int) $value)->value('project_code'),
            default => ProjectRepo::query()->whereKey((int) $value)->value('project_code'),
        };
        $projectCode = trim((string) $projectCode);
        if ($projectCode === '') {
            return null;
        }

        return ProjectRepo::query()
            ->whereRaw('LOWER(project_code) = ?', [mb_strtolower($projectCode)])
            ->first();
    }

    /**
     * @return array<int, string>
     */
    public function allowedModulesForUser(ShdUser $user): array
    {
        if (! $this->userCanReadMcp($user)) {
            return [];
        }

        return array_values(array_filter(
            $this->modules(),
            fn (string $module): bool => $module === 'finance'
                ? $this->userCanReadMcp($user, $module, 'read')
                : $this->userCanReadMcp($user, $module, 'read', null, true),
        ));
    }

    private function auditToolCall(string $token, array $payload, string $module, int $durationMs, array $result): void
    {
        $tool = trim((string) ($payload['params']['name'] ?? ''));
        if ($tool === '') {
            return;
        }

        $body = json_decode((string) ($result['body'] ?? ''), true);
        $failed = (int) ($result['status'] ?? 500) >= 400
            || is_array($body) && (isset($body['error']) || (bool) ($body['result']['isError'] ?? false));
        if ($failed) {
            $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
            $errorCode = data_get($body['result']['_meta']['com.shd.error'] ?? null, 'code')
                ?? data_get($body, 'result.structuredContent.error_code')
                ?? data_get($body, 'result.structuredContent.code')
                ?? data_get($body, 'error.data.error_code');
            $errorCode = is_string($errorCode) ? $errorCode : null;
            $errorMapper = app(\App\Mcp\Catalog\NativeToolErrorMapper::class);
            $responseStatus = (int) ($result['status'] ?? 500);

            Log::warning('mcp_tool_failed', [
                'tool' => $tool,
                'module' => $module !== '' ? $module : 'all',
                'stage' => $responseStatus >= 400 ? 'http_response' : 'tool_result',
                'response_status' => $responseStatus,
                'error_code' => $errorMapper->safeCodeForLogging($errorCode, $tool),
                'project_code' => $this->normalizedMcpAuditIdentifier($arguments['project_code'] ?? $arguments['project'] ?? null),
                'controller_id' => $this->normalizedMcpAuditIdentifier($arguments['controller_id'] ?? $arguments['controller'] ?? null),
                'request_id' => (string) request()->attributes->get('request_id', ''),
                'correlation_id' => (string) request()->attributes->get('correlation_id', ''),
            ]);
        }
        $user = $this->auditUserForToken($token, $module);
        $auditContext = [];
        if (! $failed && $tool === 'shd_export_finance_document_pdf') {
            $scope = $this->mcpEntityProjectScope($tool, is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : []);
            $arguments = is_array($payload['params']['arguments'] ?? null) ? $payload['params']['arguments'] : [];
            $documentReference = $this->mcpScopeArgument($arguments, ['document_id', 'document']);
            $documentId = $documentReference['present']
                && ctype_digit($documentReference['value'])
                && (int) $documentReference['value'] > 0
                ? (int) $documentReference['value']
                : 0;
            $projectCode = is_array($scope) && ($scope['module'] ?? null) === 'finance'
                ? $this->normalizedMcpAuditIdentifier($scope['project'] ?? null)
                : null;
            if ($documentId > 0 && $projectCode !== null) {
                // SystemActivityLogService resolves organization_id from this project mapping.
                // Keep the audited document reference narrow; never copy the PDF or request arguments.
                $auditContext = [
                    'project_code' => $projectCode,
                    'document_type' => 'finance_document',
                    'document_id' => $documentId,
                ];
            }
        }

        $auditMeta = [
            'source' => 'mcp',
            'module' => $module !== '' ? $module : 'all',
            'duration_ms' => $durationMs,
            'response_status' => (int) ($result['status'] ?? 500),
            'request_id' => (string) request()->attributes->get('request_id', ''),
            'correlation_id' => (string) request()->attributes->get('correlation_id', ''),
        ];
        if ($auditContext !== []) {
            $auditMeta['document_type'] = $auditContext['document_type'];
            $auditMeta['document_id'] = $auditContext['document_id'];
        }
        $auditPayload = [
            'status' => $failed ? 'failed' : 'success',
            'actor_user_id' => $user?->id,
            'actor_username' => $user?->username,
            'actor_name' => $user?->name,
            'target_type' => 'mcp_tool',
            'target_id' => $tool,
            'target_label' => $tool,
            'meta' => $auditMeta,
        ];
        if ($auditContext !== []) {
            $auditPayload['project_code'] = $auditContext['project_code'];
        }

        app(SystemActivityLogService::class)->log('mcp.tool.call', $auditPayload);
    }

    private function normalizedMcpAuditIdentifier(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $identifier = trim((string) $value);

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $identifier) === 1 ? $identifier : null;
    }

    private function auditUserForToken(string $given, string $module): ?ShdUser
    {
        $staticToken = trim((string) config('shd.mcp_access_token', ''));
        if ($staticToken !== '' && hash_equals($staticToken, $given)) {
            return ShdUser::query()->where('username', trim((string) config('shd.mcp_access_user', 'codex')))->first();
        }

        if (McpAccessToken::tableAvailable()) {
            $user = McpAccessToken::query()
                ->with('user')
                ->mcp()
                ->where('token_hash', hash('sha256', $given))
                ->whereNull('revoked_at')
                ->first()?->user;
            if ($user instanceof ShdUser) {
                return $user;
            }
        }

        if (! McpOauthToken::tableAvailable()) {
            return null;
        }

        $user = McpOauthToken::query()
            ->with('user')
            ->where('access_token_hash', hash('sha256', $given))
            ->whereIn('resource', $this->resourceUrls($module))
            ->whereNull('revoked_at')
            ->where('access_token_expires_at', '>', now())
            ->first()?->user;

        return $user instanceof ShdUser ? $user : null;
    }

    private function jsonRpcError(array $payload, int $code, string $message, int $status, array $data = []): array
    {
        $id = $this->isJsonRpcBatch($payload) ? null : ($payload['id'] ?? null);
        $rpcError = [
            'code' => $code,
            'message' => $message,
        ];
        if ($data !== []) {
            $rpcError['data'] = $data;
        }
        $body = json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $rpcError,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
        ];
    }

    private function payloadMethod(array $payload): string
    {
        if ($this->isJsonRpcBatch($payload)) {
            return 'batch';
        }

        return trim((string) ($payload['method'] ?? ''));
    }

    private function isJsonRpcBatch(array $payload): bool
    {
        return array_is_list($payload) && isset($payload[0]) && is_array($payload[0]);
    }

    private function headers(): array
    {
        $request = request();
        $requestId = trim((string) $request->attributes->get('request_id'));
        if ($requestId === '' || preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $requestId) !== 1) {
            $requestId = (string) Str::uuid();
            $request->attributes->set('request_id', $requestId);
        }
        $correlationId = trim((string) $request->attributes->get('correlation_id'));
        if ($correlationId === '' || preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $correlationId) !== 1) {
            $candidate = trim((string) $request->header('X-Correlation-Id'));
            $correlationId = preg_match('/^[A-Za-z0-9._:-]{1,160}$/', $candidate) === 1
                ? $candidate
                : $requestId;
            $request->attributes->set('correlation_id', $correlationId);
        }

        return [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Vary' => 'Accept, MCP-Protocol-Version',
            'X-Request-Id' => $requestId,
            'X-Correlation-Id' => $correlationId,
        ];
    }

    private function originAllowed(Request $request): bool
    {
        $origin = trim((string) $request->header('Origin', ''));
        if ($origin === '') {
            return true;
        }

        $allowed = [$request->getSchemeAndHttpHost()];
        foreach (explode(',', (string) config('shd.mcp_allowed_origins', '')) as $item) {
            $item = rtrim(trim($item), '/');
            if ($item !== '') {
                $allowed[] = $item;
            }
        }

        return in_array(rtrim($origin, '/'), array_values(array_unique($allowed)), true);
    }

    private function modules(): array
    {
        $config = json_decode((string) file_get_contents(base_path('config/mcp-modules.json')), true, 512, JSON_THROW_ON_ERROR);

        return array_values(array_unique(array_filter(
            (array) ($config['modules'] ?? []),
            static fn ($module): bool => is_string($module) && trim($module) !== ''
        )));
    }

    private function resourceUrl(string $module): string
    {
        return $module === ''
            ? route('mcp.endpoint')
            : route('mcp.module', ['module' => $module]);
    }

    /**
     * @return list<string>
     */
    private function resourceUrls(string $module): array
    {
        if ($module === '') {
            return [route('mcp.endpoint')];
        }

        return [
            route('mcp.module', ['module' => $module]),
            route('mcp.module.root', ['module' => $module]),
        ];
    }

}
