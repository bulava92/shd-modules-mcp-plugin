<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Mcp\GoMcpInternalClient;
use App\Models\Users\ShdUser;
use App\Services\Access\AccessDecisionService;
use App\Services\Organizations\CurrentOrganizationResolver;
use App\Services\Organizations\OrganizationModuleAccess;
use Illuminate\Http\Request;

final class McpVisibleModulesReader
{
    private const CANONICAL_MODULES = [
        'blog',
        'proposal',
        'proposals',
        'quizzes',
        'ai',
        'airbase',
        'system-base',
        'files',
        'documents',
        'export',
        'short-links',
        'finance',
        'crm',
        'tasks',
        'commissioning',
        'scheduling',
        'calendar',
        'inventory',
        'procurement',
        'organizations',
        'notes',
        'knowledge',
        'discussions',
        'services',
        'search',
        'telegram',
        'agents',
        'backups',
        'controller-integrations',
        'scheme-editor-v2',
        'panel-visualization',
        'logical-schemes',
        'notifications',
        'realtime',
        'transport-and-admin',
        'projects-core',
        'project-client-cabinet',
        'project-edit',
        'repository-code',
        'auth-profile',
        'gitea',
        'status-page',
        'stickers',
        'zulip',
        'dashboards',
        'alice',
        'homekit',
        'stations',
        'voice-agent',
        'home-app',
        'analytics-hub',
        'automation',
        'calls',
        'transcription',
        'estimates',
        'hr',
        'training',
        'time-tracking',
        'installed-assets',
        'service-desk',
        'secrets',
        'mail',
        'monitoring',
        'office',
        'tech-specs',
    ];


    /** @param list<string> $allowedModules
     *  @return list<string>
     */
    public function visibleModules(array $allowedModules): array
    {
        return array_values(array_filter(self::CANONICAL_MODULES,
            static fn (string $module): bool => in_array($module, $allowedModules, true)));
    }

    /** Keep authenticated web-session context without inheriting a token or exec transport. */
    public static function webCatalogRequest(Request $request, ShdUser $actor): Request
    {
        $catalogRequest = Request::createFrom($request);
        $catalogRequest->setUserResolver(static fn (): ShdUser => $actor);
        foreach (['Authorization', 'X-Mcp-Token', 'X-API-Token', 'X-SHD-Access-Exec-Context'] as $header) {
            $catalogRequest->headers->remove($header);
        }
        foreach ([
            'mcp_transport_authenticated', 'mcp_token_authenticated', 'mcp_access_exec_verified',
            'mcp_access_exec_token', 'mcp_access_exec_claims', 'api_token_authenticated', 'api_token',
            'vault_public_authenticated', 'vault_public_auth',
        ] as $attribute) {
            $catalogRequest->attributes->remove($attribute);
        }
        $catalogRequest->attributes->set('mcp_web_catalog_context', true);

        return $catalogRequest;
    }

    /** @return array{endpoints: int, modules: int} */
    public function countsForCurrentActor(Request $request, int $actorId, int $organizationId): array
    {
        $actor = $request->user();
        abort_unless($actor instanceof ShdUser && (int) $actor->getKey() === $actorId && $organizationId > 0, 403);
        $organization = app(CurrentOrganizationResolver::class)->currentOrganization($actor, $request);
        abort_unless((int) $organization?->getKey() === $organizationId, 403);
        abort_unless(app(OrganizationModuleAccess::class)->isEnabled($organization, 'mcp'), 404);
        abort_unless(app(AccessDecisionService::class)->allows($actor, 'mcp.read', null, ['transport' => 'web', 'request' => $request]), 403);

        $existingOrganizationId = (int) $request->attributes->get('mcp_token_organization_id', 0);
        abort_if($existingOrganizationId > 0 && $existingOrganizationId !== $organizationId, 403);
        $catalogRequest = self::webCatalogRequest($request, $actor);
        $modules = $this->visibleModules(app(GoMcpInternalClient::class)->allowedModules($actor, $catalogRequest, [
            'organization_id' => $organizationId,
            'transport' => 'web',
            'prefer_rpc' => false,
        ]));

        // Both proposal endpoints use the same Proposal transport and organization module.
        $uniqueModules = array_unique(array_map(static fn (string $module): string => $module === 'proposal' ? 'proposals' : $module, $modules));

        return ['endpoints' => count($modules), 'modules' => count($uniqueModules)];
    }
}
