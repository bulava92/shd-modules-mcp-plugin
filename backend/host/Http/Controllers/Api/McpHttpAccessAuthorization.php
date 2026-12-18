<?php

namespace App\Http\Controllers\Api;

use App\Mcp\Catalog\OrganizationMcpAccess;
use App\Models\Agents\ProjectControllerModel;
use App\Models\Organizations\Organization;
use App\Models\Projects\ProjectRepo;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Access\CapabilityRegistry;
use App\Services\Access\ProjectEditMcpAccessService;
use App\Services\AirBase\AirBaseAccessService;
use App\Services\Crm\CrmAccessService;
use App\Services\Discussions\DiscussionAccessService;
use App\Services\Files\FilesAccessService;
use App\Services\Finance\FinanceAccessService;
use App\Services\Inventory\InventoryAccessService;
use App\Services\Notes\NoteAccessService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use App\Services\Proposals\ProposalAccessService;
use App\Services\Scheduling\SchedulingAccessService;
use App\Services\Services\ServicesAccessService;

trait McpHttpAccessAuthorization
{
    private function userCanReadMcp(
        ?ShdUser $user,
        string $module = '',
        string $access = 'read',
        mixed $subject = null,
        bool $scopeProbe = false,
        bool $projectOwnerPolicyBypass = false,
        bool $projectMutationAuthorizationDelegated = false,
    ): bool {
        $access = $access === 'edit' ? 'edit' : 'read';
        $transportOperation = $access === 'edit' ? 'mcp.manage' : 'mcp.read';
        $module = trim($module);
        $panelModule = trim((string) request()->attributes->get('ai_panel_mcp_module', ''));
        $panelModuleRequest = $panelModule !== '' && $panelModule === $module;
        if (! $user instanceof ShdUser || ! $user->accountAccessAllowed()) {
            return false;
        }

        $organizationId = (int) request()->attributes->get('mcp_token_organization_id', 0);
        if ($organizationId > 0) {
            $organizationModule = match ($module) {
                'ai', 'blog' => $module,
                'proposal' => 'proposals',
                'gitea-board' => 'gitea',
                'projects-core' => 'projects',
                'project-edit' => 'repository_code',
                'short-links' => 'short_links',
                default => OrganizationMcpAccess::catalogModule($module),
            };

            if ($organizationModule !== null) {
                $organization = app(CurrentOrganizationResolver::class)->organizationById($organizationId);
                if (! $organization || ! app(OrganizationModuleAccess::class)->isEnabled($organization, $organizationModule)) {
                    return false;
                }
                if ($organizationModule === 'repository_code'
                    && (! $organization->isProtectedSystemOrganization()
                        || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'gitea'))) {
                    return false;
                }
            }
        } elseif (in_array($module, ['gitea', 'gitea-board', 'repository-code', 'project-edit'], true)) {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            if (! $organization || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'gitea')) {
                return false;
            }
            if (in_array($module, ['repository-code', 'project-edit'], true)
                && (! $organization->isProtectedSystemOrganization()
                    || ! app(OrganizationModuleAccess::class)->isEnabled($organization, 'repository_code'))) {
                return false;
            }
        }

        $oauthScope = $this->validatedOauthScope ?? request()->attributes->get('mcp_oauth_scope');
        if ($access === 'edit' && is_string($oauthScope) && ! str_contains($oauthScope, ' shd_mcp_write ')) {
            return false;
        }

        if ($module === 'realtime') {
            return true;
        }

        if (! $panelModuleRequest && ! app(AccessDecisionService::class)->allows(
            $user,
            $transportOperation,
            null,
            [
                'transport' => 'mcp',
                'request' => request(),
                'transport_authenticated' => true,
            ],
        )) {
            return false;
        }

        if ($projectOwnerPolicyBypass) {
            return true;
        }

        if ($projectMutationAuthorizationDelegated) {
            // shd_update_project delegates project-role authorization to the
            // canonical endpoint, whose ProjectManagementService owns the
            // organization-manager/project-editor contract.
            return true;
        }

        if ($module === '') {
            return true;
        }
        if ($module === 'blog') {
            $operation = $access === 'edit' ? 'admin-settings.landings.blog' : 'admin-settings.landings.read';

            return $this->mcpCanonicalOperationAllowed($user, $operation, $subject, $scopeProbe);
        }
        if ($module === 'zulip') {
            if (! app(\App\Services\Mcp\ZulipMcpService::class)->isConnected($user)) {
                return false;
            }

            return $this->mcpCanonicalOperationAllowed(
                $user,
                $access === 'edit' ? 'mcp.manage' : 'mcp.read',
                $subject,
                $scopeProbe,
            );
        }
        if (in_array($module, ['gitea', 'gitea-board'], true)) {
            if (! request()->headers->has('X-Gitea-Token')
                && ! app(\App\Services\Mcp\GiteaMcpUserConnectionService::class)->isConnected($user)) {
                return false;
            }
        }
        if ($module === 'project-edit') {
            return app(ProjectEditMcpAccessService::class)->allows($user, request());
        }
        if ($module === 'finance') {
            return app(FinanceAccessService::class)->canAccessFinanceTransportForUser($user, $access, request());
        }
        if ($module === 'crm') {
            return app(CrmAccessService::class)->canAccessCrmTransportForUser($user, $access);
        }
        if ($module === 'services') {
            return app(ServicesAccessService::class)->canAccessServicesTransportForUser($user, $access);
        }
        if ($module === 'inventory') {
            return app(InventoryAccessService::class)->canAccessInventoryTransportForUser($user, $access);
        }
        if ($module === 'scheduling') {
            return app(SchedulingAccessService::class)->canAccessSchedulingTransportForUser($user, $access);
        }
        if (in_array($module, ['proposal', 'proposals'], true)) {
            return app(ProposalAccessService::class)->canAccessProposalTransportForUser($user, $access);
        }
        if ($module === 'notes') {
            return app(NoteAccessService::class)->canAccessNotesTransportForUser($user, $access, $subject);
        }
        if ($module === 'knowledge') {
            return app(\App\Services\Knowledge\KnowledgeAccessService::class)
                ->allowsTransportModule($user, $access, request());
        }
        if ($module === 'discussions') {
            return app(DiscussionAccessService::class)->canAccessDiscussionTransportForUser($user, $access, $subject);
        }
        if ($module === 'files') {
            if ($scopeProbe && $access === 'read') {
                $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
                return $this->mcpCanonicalOperationAllowed($user, 'files.read', null, true)
                    || ($organization instanceof Organization && $user->hasOrganizationCapability('files.media.root.read', $organization, null, [
                        'request' => request(), 'transport' => 'mcp', 'transport_authenticated' => true, 'scope_probe' => false,
                    ]));
            }

            return app(FilesAccessService::class)->canAccessFilesTransportForUser($user, $access, $subject);
        }
        if ($module === 'airbase') {
            return app(AirBaseAccessService::class)->canAccessTransportForUser($user, $access, $subject);
        }
        if ($module === 'mail') {
            return class_exists(\App\Services\Mail\MailAccessService::class)
                && app(\App\Services\Mail\MailAccessService::class)->allowsNavigation($user, request());
        }
        if (in_array($module, [
            'tasks',
            'documents',
            'hr',
            'estimates',
            'automation',
            'time-tracking',
            'calendar',
            'quizzes',
            'export',
            'transcription',
            'commissioning',
            'procurement',
            'training',
            'installed-assets',
            'service-desk',
            'secrets',
        ], true)) {
            return $this->canAccessCanonicalMcpModule($user, $module, $access, $subject);
        }
        if ($module === 'ai') {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            $operations = ['ai.use', 'ai.limits.edit', 'ai.prices.manage'];
            $organizations = collect([$organization])
                ->merge($user->organizationMemberships()->with('organization')->get()->pluck('organization'))
                ->filter(static fn (mixed $candidate): bool => $candidate instanceof Organization)
                ->unique(static fn (Organization $candidate): int => (int) $candidate->getKey());
            foreach ($operations as $operation) {
                $platformPriceOperation = $operation === 'ai.prices.manage';
                if ($platformPriceOperation && app(AccessDecisionService::class)->allows(
                    $user,
                    $operation,
                    null,
                    [
                        'organization' => $organization,
                        'transport' => 'mcp',
                        'request' => request(),
                        'transport_authenticated' => true,
                        'scope_probe' => $scopeProbe,
                    ],
                )) {
                    return true;
                }
                if ($platformPriceOperation) {
                    continue;
                }
                foreach ($organizations as $candidate) {
                    if (app(AccessDecisionService::class)->allows(
                        $user,
                        $operation,
                        $candidate,
                        [
                            'organization' => $candidate,
                            'transport' => 'mcp',
                            'request' => request(),
                            'transport_authenticated' => true,
                            'scope_probe' => $scopeProbe,
                        ],
                    )) {
                        return true;
                    }
                }
            }

            return false;
        }
        $canonicalModule = match ($module) {
            'auth-profile', 'organizations', 'notifications', 'short-links', 'machine-protocols', 'agents', 'analytics-hub' => $module === 'agents' ? 'machine-protocols' : $module,
            default => null,
        };
        if ($canonicalModule !== null) {
            $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
            $operation = match ($canonicalModule) {
                'auth-profile' => $access === 'edit' ? 'auth-profile.me.edit' : 'auth-profile.me.read',
                'organizations' => $access === 'edit' ? 'organizations.manage' : 'organizations.read',
                'notifications' => $access === 'edit' ? 'notifications.mark_all_read' : 'notifications.read',
                'short-links' => $access === 'edit' ? 'short-links.manage' : 'short-links.read',
                'machine-protocols' => $access === 'edit' ? 'machine-protocols.manage' : 'machine-protocols.read',
                'analytics-hub' => $access === 'edit' ? null : 'organization-analytics.read',
                default => null,
            };
            if ($operation === null) {
                return false;
            }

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

        $operation = $this->mcpGenericCanonicalOperation($module, $access);
        if ($operation === null) {
            return false;
        }

        return $this->mcpCanonicalOperationAllowed($user, $operation, $subject, $scopeProbe);
    }

    private function mcpGenericCanonicalOperation(string $module, string $access): ?string
    {
        $registry = app(CapabilityRegistry::class);
        try {
            $canonicalModule = $registry->canonicalModule($module);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $operation = match ([$canonicalModule, $access]) {
            ['controller-integrations', 'read'] => 'controller-integrations.read',
            ['controller-integrations', 'edit'] => 'controller-integrations.manage',
            ['alice', 'read'] => 'alice.read',
            ['alice', 'edit'] => 'alice.manage',
            ['stations', 'read'] => 'stations.read',
            ['stations', 'edit'] => 'stations.manage',
            ['homekit', 'read'] => 'homekit.read',
            ['homekit', 'edit'] => 'homekit.manage',
            ['home-app', 'read'] => 'home-app.read',
            ['home-app', 'edit'] => 'home-app.manage',
            ['grafana', 'read'] => 'grafana.read',
            ['grafana', 'edit'] => 'grafana.manage',
            ['voice-agent', 'read'] => 'voice-agent.read',
            ['voice-agent', 'edit'] => 'voice-agent.manage',
            ['gitea', 'read'] => 'gitea.read',
            ['gitea', 'edit'] => 'gitea.manage',
            ['calls', 'read'], ['calls', 'edit'] => 'calls.join',
            ['calendar', 'read'] => 'calendar.read',
            ['calendar', 'edit'] => 'calendar.edit',
            ['repository-code', 'read'] => 'repository-code.read',
            ['repository-code', 'edit'] => 'repository-code.edit',
            ['projects-core', 'read'] => 'projects-core.read',
            ['projects-core', 'edit'] => 'projects-core.edit',
            ['system-base', 'read'] => 'system-base.read',
            ['system-base', 'edit'] => 'system-base.manage',
            ['backups', 'read'] => 'machine-protocols.read',
            ['backups', 'edit'] => 'agent-backups.manage',
            ['status-page', 'read'] => 'status-page.manage',
            ['status-page', 'edit'] => 'status-page.manage',
            ['transport-and-admin', 'read'] => 'organizations.member.list',
            ['transport-and-admin', 'edit'] => 'transport-and-admin.manage',
            ['pdf-scheme-editor', 'read'] => 'pdf-scheme-editor.read',
            ['pdf-scheme-editor', 'edit'] => 'pdf-scheme-editor.edit',
            ['scheme-editor-v2', 'read'] => 'scheme-editor-v2.view',
            ['scheme-editor-v2', 'edit'] => 'scheme-editor-v2.edit',
            ['schemes', 'read'], ['logical-schemes', 'read'], ['panel-visualization', 'read'] => 'schemes.read',
            ['schemes', 'edit'], ['logical-schemes', 'edit'], ['panel-visualization', 'edit'] => 'schemes.edit',
            ['search', 'read'] => 'search.read',
            ['stickers', 'read'], ['stickers', 'edit'] => 'stickers.read',
            ['telegram', 'read'], ['telegram', 'edit'] => 'telegram.settings',
            ['project-client-cabinet', 'read'] => 'projects-core.read',
            ['project-client-cabinet', 'edit'] => 'projects-core.edit',
            default => null,
        };

        return $operation !== null && $registry->isKnownOperation($operation)
            ? $operation
            : null;
    }

    private function mcpGenericProjectSubject(string $module, array $scope): mixed
    {
        if (! in_array($module, ['agents', 'controller-integrations', 'alice', 'stations', 'homekit', 'home-app', 'grafana', 'voice-agent', 'pdf-scheme-editor', 'scheme-editor-v2', 'logical-schemes', 'panel-visualization', 'projects-core', 'project-client-cabinet'], true)) {
            return null;
        }

        $referenceModule = trim((string) ($scope['project_reference_module'] ?? $module));
        $projectCode = trim((string) ($scope['project'] ?? ''));
        if ($projectCode !== '') {
            return $this->mcpProjectReference('code', $projectCode, $referenceModule) ?: false;
        }

        $projectId = trim((string) ($scope['project_id'] ?? ''));
        if ($projectId !== '') {
            return $this->mcpProjectReference('id', $projectId, $referenceModule) ?: false;
        }

        foreach ((array) ($scope['project_ids'] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $this->mcpProjectReference('id', $value, $referenceModule) ?: false;
            }
        }

        return null;
    }

    private function canAccessCanonicalMcpModule(
        ShdUser $user,
        string $module,
        string $access,
        mixed $subject = null,
    ): bool {
        if ($subject === false) {
            return false;
        }

        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($user, request());
        if ($organization === null) {
            return false;
        }

        $operations = match ([$module, $access]) {
            ['tasks', 'read'] => ['tasks.read'],
            ['tasks', 'edit'] => [
                'tasks.edit',
                'tasks.manage',
                'tasks.delete',
                'tasks.execute',
            ],
            ['documents', 'read'] => ['documents.read'],
            ['documents', 'edit'] => [
                'documents.edit',
                'documents.manage',
            ],
            ['hr', 'read'] => [
                'hr.self',
                'hr.team.read',
                'hr.manage',
                'hr.payroll.read',
                'hr.audit',
            ],
            ['hr', 'edit'] => [
                'hr.self',
                'hr.team.approve',
                'hr.manage',
                'hr.payroll.manage',
                'hr.payroll.approve',
            ],
            ['estimates', 'read'] => ['estimates.read'],
            ['estimates', 'edit'] => [
                'estimates.edit',
                'estimates.approve',
                'estimates.publish',
                'estimates.manage_catalog',
                'estimates.import',
            ],
            ['automation', 'read'] => ['automation.rules.view', 'automation.runs.view'],
            ['automation', 'edit'] => [
                'automation.rules.manage',
                'automation.rules.publish',
                'automation.rules.approve',
                'automation.runs.retry',
            ],
            ['time-tracking', 'read'] => [
                'time-tracking.read',
                'time-tracking.edit',
                'time-tracking.approve',
                'time-tracking.rates',
                'time-tracking.billing',
                'time-tracking.reports',
                'hr.self',
                'tasks.read',
            ],
            ['time-tracking', 'edit'] => [
                'time-tracking.edit',
                'time-tracking.approve',
                'time-tracking.rates',
                'time-tracking.billing',
                'hr.self',
                'tasks.edit',
            ],
            ['calendar', 'read'] => [
                'calendar.read',
                'calendar.edit',
                'calendar.share',
                'calendar.integrations',
                'calendar.audit',
                'calendar.manage',
            ],
            ['calendar', 'edit'] => [
                'calendar.edit',
                'calendar.share',
                'calendar.integrations',
                'calendar.manage',
            ],
            ['quizzes', 'read'] => [
                'quizzes.read',
                'quizzes.edit',
                'quizzes.publish',
                'quizzes.manage',
            ],
            ['quizzes', 'edit'] => [
                'quizzes.edit',
                'quizzes.publish',
                'quizzes.manage',
            ],
            ['export', 'read'] => [
                'export.read',
                'export.export',
                'export.write',
                'export.admin',
            ],
            ['export', 'edit'] => [
                'export.export',
                'export.write',
                'export.admin',
            ],
            ['transcription', 'read'] => [
                'transcription.read',
                'transcription.write',
                'transcription.export',
                'transcription.admin',
            ],
            ['transcription', 'edit'] => [
                'transcription.write',
                'transcription.export',
                'transcription.admin',
            ],
            ['commissioning', 'read'] => [
                'commissioning.read',
                'commissioning.write',
                'commissioning.export',
                'commissioning.admin',
                'commissioning.plan',
                'commissioning.commission',
                'commissioning.review',
                'commissioning.present',
                'commissioning.waive',
            ],
            ['commissioning', 'edit'] => [
                'commissioning.write',
                'commissioning.export',
                'commissioning.admin',
                'commissioning.plan',
                'commissioning.commission',
                'commissioning.review',
                'commissioning.present',
                'commissioning.waive',
            ],
            ['procurement', 'read'] => [
                'procurement.read',
                'procurement.write',
                'procurement.edit',
                'procurement.manage',
                'procurement.approve',
                'procurement.receive',
                'procurement.admin',
                'procurement.export',
                'procurement.claims.read',
                'procurement.claims.register',
                'procurement.claims.manage',
                'procurement.claims.approve',
                'procurement.claims.warehouse',
                'procurement.claims.finance_confirm',
                'procurement.ratings.read',
                'procurement.ratings.recalculate',
                'procurement.ratings.dispute',
                'procurement.ratings.resolve_dispute',
                'procurement.ratings.manage',
            ],
            ['procurement', 'edit'] => [
                'procurement.write',
                'procurement.edit',
                'procurement.manage',
                'procurement.approve',
                'procurement.receive',
                'procurement.admin',
                'procurement.export',
                'procurement.claims.register',
                'procurement.claims.manage',
                'procurement.claims.approve',
                'procurement.claims.warehouse',
                'procurement.claims.finance_confirm',
                'procurement.ratings.recalculate',
                'procurement.ratings.dispute',
                'procurement.ratings.resolve_dispute',
                'procurement.ratings.manage',
            ],
            ['training', 'read'] => [
                'training.self',
                'training.read',
                'training.team.read',
                'training.write',
                'training.review',
                'training.override',
                'training.qualification.read',
                'training.qualification.grant',
                'training.qualification.revoke',
                'training.export',
                'training.admin',
            ],
            ['training', 'edit'] => [
                'training.self',
                'training.write',
                'training.review',
                'training.override',
                'training.qualification.grant',
                'training.qualification.revoke',
                'training.export',
                'training.admin',
            ],
            ['installed-assets', 'read'] => [
                'installed-assets.view',
                'installed-assets.manage',
                'installed-assets.operate',
                'installed-assets.commission',
                'installed-assets.warranty',
                'installed-assets.rma',
                'installed-assets.retire',
                'installed-assets.correct',
                'installed-assets.audit',
            ],
            ['installed-assets', 'edit'] => [
                'installed-assets.manage',
                'installed-assets.operate',
                'installed-assets.commission',
                'installed-assets.warranty',
                'installed-assets.rma',
                'installed-assets.retire',
                'installed-assets.correct',
            ],
            ['service-desk', 'read'] => [
                'service-desk.read',
                'service-desk.write',
                'service-desk.triage',
                'service-desk.reply',
                'service-desk.internal_notes',
                'service-desk.manage',
                'service-desk.sync',
                'service-desk.handoff.retry',
            ],
            ['service-desk', 'edit'] => [
                'service-desk.write',
                'service-desk.triage',
                'service-desk.reply',
                'service-desk.internal_notes',
                'service-desk.manage',
                'service-desk.sync',
                'service-desk.handoff.retry',
            ],
            ['secrets', 'read'] => [
                'secrets.read',
                'secrets.reveal',
                'secrets.write',
                'secrets.export',
                'secrets.admin',
            ],
            ['secrets', 'edit'] => [
                'secrets.write',
                'secrets.admin',
            ],
            default => [],
        };
        if ($operations === []) {
            return false;
        }
        $subject ??= $organization;

        foreach ($operations as $operation) {
            if (app(AccessDecisionService::class)->allows(
                $user,
                $operation,
                $subject,
                [
                    'organization' => $organization,
                    'transport' => 'mcp',
                    'request' => request(),
                    'transport_authenticated' => true,
                ],
            )) {
                return true;
            }
        }

        return false;
    }

    /** Resolve facade calls to their actual target for edge authorization. */
    private function mcpAuthorizationPayload(array $payload): array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return $payload;
        }

        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        if (! in_array(trim((string) ($params['name'] ?? '')), ['shd_mcp_read', 'shd_mcp_write'], true)) {
            return $payload;
        }

        $facadeArguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $tool = trim((string) ($facadeArguments['tool_name'] ?? ''));
        $arguments = $facadeArguments['arguments'] ?? null;
        if ($tool === '' || ! is_array($arguments)) {
            return $payload;
        }

        $payload['params']['name'] = $tool;
        $payload['params']['arguments'] = $arguments;

        return $payload;
    }

    /**
     * Task project id references that are not site projects belong to the
     * organization. Returns true when such a project is visible to the user,
     * false when it is hidden or foreign, and null for site projects and
     * non-id references (they keep the SHD project checks).
     *
     * @param array{kind?:string,value?:string} $reference
     */
    private function mcpOrganizationTaskProjectReference(
        ShdUser $user,
        array $reference,
        bool $allowTimeTrackingManager = false,
    ): ?bool {
        $value = trim((string) ($reference['value'] ?? ''));
        if ((string) ($reference['kind'] ?? '') !== 'id' || ! ctype_digit($value) || (int) $value < 1) {
            return null;
        }
        $taskProject = \App\Models\Tasks\TaskProject::query()->find((int) $value);
        if (! $taskProject instanceof \App\Models\Tasks\TaskProject || $taskProject->isSiteProject()) {
            return null;
        }
        $organizationId = (int) (app(CurrentOrganizationResolver::class)->currentOrganizationId($user, request()) ?? 0);
        if ($organizationId < 1 || (int) ($taskProject->organization_id ?? 0) !== $organizationId) {
            return false;
        }
        if (app(\App\Services\Tasks\TasksAccessService::class)->canViewProjectForUser($taskProject, $user)) {
            return true;
        }
        if ($allowTimeTrackingManager) {
            foreach (['time-tracking.approve', 'time-tracking.reports', 'time-tracking.rates', 'time-tracking.billing'] as $operation) {
                if ($this->mcpCanonicalOperationAllowed($user, $operation)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function authorizePersonalSshCredentialTarget(ShdUser $user, string $projectCode, string $tool, array $arguments): bool
    {
        if (! in_array($tool, [
            'shd_agents_list_ssh_credentials',
            'shd_agents_create_ssh_credential',
            'shd_agents_bind_controller_ssh_credential',
        ], true)
            || ! \App\Services\Agent\AgentAclService::isPersonalProjectCode($projectCode)
            || ! hash_equals($projectCode, (string) ($arguments['project'] ?? ''))) {
            return false;
        }

        $controllerId = (string) ($arguments['controller'] ?? '');
        if (trim($controllerId) === '') {
            return false;
        }
        $controller = app(\App\Services\Agent\AgentPersonalControllerResolver::class)
            ->resolve($projectCode, $controllerId);

        return $controller instanceof ProjectControllerModel
            && app(\App\Services\Agent\AgentAclService::class)->allows($user, $controller, 'terminal');
    }

    /** @return array{function_id:string,operation_class:string,context?:array<string,mixed>}|null */
    private function mcpProjectOwnerOperation(string $tool, string $module, string $access): ?array
    {
        $tool = strtolower(trim($tool));
        $module = strtolower(trim($module));
        if (str_starts_with($tool, 'shd_agents_network_')) {
            return [
                'function_id' => 'agents.diagnostics',
                'operation_class' => in_array($tool, [
                    'shd_agents_network_interfaces', 'shd_agents_network_routes',
                    'shd_agents_network_dns', 'shd_agents_network_connections',
                ], true) ? 'read' : 'manage',
            ];
        }
        if (str_starts_with($tool, 'shd_agents_controller_config_')) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => in_array($tool, ['shd_agents_controller_config_read', 'shd_agents_controller_config_history'], true) ? 'read' : 'manage',
            ];
        }
        if (in_array($tool, [
            'shd_agents_mcp_terminal_connect',
            'shd_agents_create_tunnel',
            'shd_agents_create_controller_tcp_tunnel',
            'shd_agents_create_controller_ssh_tunnel',
            'shd_agents_create_user_agent_tcp_tunnel',
        ], true)) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'tunnel.open_existing_target',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }
        if ($tool === 'shd_agents_close_tunnel') {
            return [
                'function_id' => 'agents.realtime_sessions',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'session.close_existing_stream',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }
        if ($tool === 'shd_test_voice_agent_rule') {
            return [
                'function_id' => 'integrations.voice_agent',
                'operation_class' => 'use',
                'context' => [
                    'action_id' => 'voice_agent.test_existing_rule',
                    'existing_resource' => true,
                    'persistent_change' => false,
                ],
            ];
        }

        if (in_array($tool, [
            'shd_agents_list_ssh_credentials',
            'shd_agents_create_ssh_credential',
            'shd_agents_bind_controller_ssh_credential',
        ], true)) {
            return [
                'function_id' => 'agents.remote_access',
                'operation_class' => $tool === 'shd_agents_list_ssh_credentials' ? 'read' : 'manage',
            ];
        }

        $exactMap = [
            'shd_agents_systemd_status' => ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'],
            'shd_agents_systemd_action' => ['function_id' => 'integrations.controller_commands', 'operation_class' => 'manage'],
            'shd_agents_systemd_logs' => ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'],
            'shd_agents_systemd_job_status' => ['function_id' => 'integrations.controller_observability', 'operation_class' => 'read'],
            'shd_agents_systemd_unit_action' => ['function_id' => 'integrations.controller_commands', 'operation_class' => 'manage'],
            'shd_agents_controller_network_diagnostics_snapshot' => ['function_id' => 'agents.diagnostics', 'operation_class' => 'read'],
            'shd_agents_controller_network_diagnostics_probe' => ['function_id' => 'agents.diagnostics', 'operation_class' => 'manage'],
            'shd_agents_docker_container_list' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_container_logs' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_container_job_status' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_container_action' => ['function_id' => 'agents.remote_access', 'operation_class' => 'manage'],
            'shd_agents_docker_compose_list' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_compose_status' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_compose_validate' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_compose_job_status' => ['function_id' => 'agents.remote_access', 'operation_class' => 'read'],
            'shd_agents_docker_compose_action' => ['function_id' => 'agents.remote_access', 'operation_class' => 'manage'],
            'shd_agents_controller_network_tcp_probe' => ['function_id' => 'agents.diagnostics', 'operation_class' => 'manage'],
            'shd_agents_controller_network_http_probe' => ['function_id' => 'agents.diagnostics', 'operation_class' => 'manage'],
            'shd_agents_controller_job_status' => ['function_id' => 'agents.diagnostics', 'operation_class' => 'read'],
        ];
        if (isset($exactMap[$tool])) {
            return $exactMap[$tool];
        }

        $operationClass = $access === 'read' ? 'read' : 'manage';
        $functionId = match ($module) {
            'agents', 'machine-protocols' => match (true) {
                $tool === 'shd_agents_access_rules' => 'agents.roles_acl',
                $tool === 'shd_agents_save_access_rules' => 'agents.roles_acl',
                str_contains($tool, 'published_endpoint') => 'agents.published_endpoints',
                str_contains($tool, 'exit_network'), str_contains($tool, 'exit_node') => 'agents.network_routing',
                str_contains($tool, 'diagnostic'), str_contains($tool, 'history'), str_contains($tool, 'log_page'), str_contains($tool, 'speed_test_status'), str_contains($tool, 'async_status') => 'agents.diagnostics',
                str_contains($tool, 'lifecycle'), str_contains($tool, 'reboot'), str_contains($tool, 'update_user_agent') => 'agents.lifecycle',
                str_contains($tool, 'access_polic') || str_contains($tool, 'tunnel') || str_contains($tool, 'terminal') || str_contains($tool, 'sftp') => 'agents.remote_access',
                default => 'agents.controller_settings',
            },
            'alice' => 'integrations.alice',
            'stations' => 'integrations.stations',
            'grafana' => 'integrations.grafana',
            'homekit' => 'integrations.homekit',
            'home-app' => 'integrations.home_app',
            'voice-agent' => 'integrations.voice_agent',
            'projects-core' => 'project.settings',
            'controller-integrations' => match (true) {
                str_contains($tool, 'voice_agent'), str_contains($tool, 'voice-agent') => 'integrations.voice_agent',
                str_contains($tool, 'alice') => 'integrations.alice',
                str_contains($tool, 'stations') => 'integrations.stations',
                str_contains($tool, 'grafana') => 'integrations.grafana',
                str_contains($tool, 'homekit') => 'integrations.homekit',
                str_contains($tool, 'home_app'), str_contains($tool, 'home-app') => 'integrations.home_app',
                str_contains($tool, 'wb_rule') => 'integrations.controller_rules',
                str_contains($tool, 'command') => 'integrations.controller_commands',
                str_contains($tool, 'diagnostic'), str_contains($tool, 'health'), str_contains($tool, 'telemetry'), str_contains($tool, 'history') => 'integrations.controller_observability',
                default => 'integrations.controller_configuration',
            },
            default => null,
        };

        return is_string($functionId)
            ? ['function_id' => $functionId, 'operation_class' => $operationClass]
            : null;
    }

    private function userCanAccessProject(ShdUser $user, ProjectRepo $candidate): bool
    {
        $ownerScope = app(AccessDecisionService::class)->projectOwnerDecision(
            $user,
            $candidate,
            ['function_id' => 'agents.controller_settings', 'operation_class' => 'read'],
            [
                'transport' => 'mcp',
                'request' => request(),
                'transport_authenticated' => true,
            ],
        );
        if (is_array($ownerScope) && in_array((string) ($ownerScope['reason_code'] ?? ''), [
            'project_owner',
            'system_admin_project_access',
        ], true)) {
            return true;
        }

        return app(CurrentOrganizationResolver::class)->userCanAccessProject($user, $candidate);
    }

    /** @return array{status:int,body:string}|null */
    private function mcpControllerSourceOperationError(array $payload): ?array
    {
        if ($this->payloadMethod($payload) !== 'tools/call') {
            return null;
        }

        $tool = trim((string) ($payload['params']['name'] ?? ''));
        $operation = match ($tool) {
            'shd_get_wb_rules',
            'shd_get_wb_rule',
            'shd_preview_wb_rule',
            'shd_get_wb_rule_versions' => 'controller-integrations.rules.read',
            'shd_create_wb_rule',
            'shd_update_wb_rule',
            'shd_rename_wb_rule',
            'shd_set_wb_rule_state' => 'controller-integrations.rules.write',
            'shd_delete_wb_rule' => 'controller-integrations.rules.delete',
            'shd_restore_wb_rule_version' => 'controller-integrations.restore',
            'shd_get_loxone_scenes',
            'shd_get_loxone_scene',
            'shd_get_loxone_moods',
            'shd_get_loxone_mood',
            'shd_get_loxone_calendar',
            'shd_get_loxone_control_metadata',
            'shd_get_loxone_control_notes' => 'controller-integrations.configuration.read',
            'shd_preview_loxone_scene',
            'shd_preview_loxone_mood',
            'shd_preview_loxone_calendar_entry' => 'controller-integrations.configuration.read',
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
            'shd_delete_loxone_calendar_entry' => 'controller-integrations.configuration.write',
            'shd_preview_loxone_control_lock' => 'controller-integrations.privileged.read',
            'shd_lock_loxone_control',
            'shd_unlock_loxone_control' => 'controller-integrations.privileged.write',
            'shd_get_loxone_web_services',
            'shd_get_loxone_control_permissions',
            'shd_get_loxone_users',
            'shd_get_loxone_user' => 'controller-integrations.privileged.read',
            'shd_run_loxone_sd_test' => 'controller-integrations.privileged.write',
            'shd_create_loxone_user',
            'shd_update_loxone_user',
            'shd_delete_loxone_user' => 'controller-integrations.privileged.write',
            default => null,
        };
        if ($operation === null) {
            return null;
        }

        $user = $this->validatedMcpUser;
        if (! $user instanceof ShdUser) {
            return $this->jsonRpcError($payload, -32001, 'Unable to resolve MCP user.', 401);
        }

        $arguments = $payload['params']['arguments'] ?? [];
        $arguments = is_array($arguments) ? $arguments : [];
        if ($tool === 'shd_get_loxone_control_metadata'
            && in_array($arguments['include_secured'] ?? false, [true, 1, '1'], true)) {
            $operation = 'controller-integrations.privileged.read';
        }
        $scope = $this->mcpToolProjectScope($tool, $arguments);
        $subject = $this->mcpGenericProjectSubject('controller-integrations', is_array($scope) ? $scope : []);
        if (! $this->mcpCanonicalOperationAllowed($user, $operation, $subject)) {
            return $this->jsonRpcError($payload, -32003, 'MCP controller source operation access denied.', 403);
        }

        return null;
    }
}
