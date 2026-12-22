<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Catalog\NativeCatalog;
use App\Mcp\Catalog\NativeCatalogResourceTemplate;
use App\Mcp\Catalog\NativeTool;
use Illuminate\Http\Request;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

class ShdMcpServer extends Server
{
    protected string $name = 'shd-mcp';

    protected string $version = '2.0.1';

    public int $defaultPaginationLength = 500;

    public int $maxPaginationLength = 500;

    protected string $instructions = <<<'MARKDOWN'
This MCP server lets AI agents interact with our Laravel application.

For a multi-step SHD request, use shd_prompt_search to find a matching reusable workflow and shd_prompt_get to render it with the needed arguments. Follow its message as task-specific guidance, while carrying out only actions the user requested. For operations, use shd_mcp_search and then shd_mcp_read or shd_mcp_write with the exact returned tool name and schema.

AirBase data questions: prefer shd_airbase_query for a natural-language, cross-table read. Give it the selected base, the question, and up to four concrete search terms such as a room, device, cable or breaker label. The tool automatically scans up to 20 pages of tables, with up to six tables per page, and merges duplicate matches. When the task needs full table coverage, continue each non-null next_table_offset automatically; do not ask the user to manage pagination. When the task explicitly needs every matching record, finish scanning all table pages, then query each returned table with each normalized search_term separately. This avoids losing matches to the overall max_results cap. For a scoped table/term query, treat each truncated_searches next_cursor as opaque: repeat shd_airbase_query with the same base, question and view_id, that table_id, the single search_term, and search_cursor until no cursor remains. Merge results by table id and record id. Do not fetch every cursor page for ordinary questions when the current results answer the question. For very large exhaustive lists, use table records/export rather than placing thousands of rows in one answer. Inspect partial/truncated, reverse_scans, missing_reverse_schema_tables, failed_reverse_scans, truncated_reverse_scans and relationship_depth_limit_reached before giving a complete-sounding answer. If a relation is outside the traversed result, automatically make a targeted follow-up with the returned record title and canonical table identity using shd_airbase_query or shd_airbase_schema and shd_airbase_records when needed. Tables are separate; UI groups only organize them. Never infer a missing breaker, cable, terminal, module or room link from a device name or UI grouping. Empty record_ids mean an empty link. Use canonical table codes or IDs from live AirBase results, not stale IDs copied from a UI page. shd_mcp_search searches the MCP tool registry, not AirBase records. State when a link or table has no data; never infer missing values.

For smart matching on a linked-record field, use shd_airbase_deep_match_linked_records only when that field has ai_deep_match configured. It returns suggestions and does not set links; use the normal linked-record write action only when the user requests the change. AI matching may use the organization AI allowance. Bulk validate/create/upsert tools accept at most 50 rows per call; a larger request is rejected without processing rows, so split larger sets into batches of at most 50. Preview/validate each batch before committing and report the returned created, updated, skipped and rejected counts. For a retry of the identical batch, reuse its operation_id/idempotency_key so the receipt replays; after changing the batch, use a new key.

AirBase scripts can be run manually through shd_airbase_action with action="run-script", params.script set to the selected script ID, and payload.cursor.activeTableId set to the target table. The script's Auto flag and schedule do not control a manual run. Pass the user's requested record/field selection and settings_values when needed. Prefer dry_run=true to preview when the script supports it; run the actual script only when requested, and inspect its run_id/status and output.

OmniGraffle-on-Mac actions use shd_airbase_omni_agent_devices followed by shd_airbase_omni_agent_run with the exact registered device, plugin_id and action_id. These runs require the selected Mac bridge to be online, confirm=true and an idempotency_key; if the bridge is unavailable, report that runtime dependency instead of treating the action as an AirBase script.

Project editing: use the shd_project_edit_* tools only after confirming access. Select repository, database connection, or service IDs from the corresponding catalogs. Read a file and preserve its returned SHA-256 as expected_sha256 before updating; use expected_sha256="new" only to create a missing source file, and set confirm=true. Database connections include a secret-free target fingerprint and remain blocked until an administrator verifies a target as non-production outside MCP and pins that exact fingerprint in project_edit.database_target_fingerprints. Never infer database safety from a connection name. For row writes, inspect the selected connection and schema first, use bound values, run dry_run=true first, then require explicit confirm=true and a bounded readback query. For schema changes, read the exact table fingerprint, use the typed schema mutation tool, preview first, and pass the unchanged fingerprint; confirm=true is required to apply. For migrations, inspect every listed migration source and hash, preview the pending set, and require matching migration fingerprint and confirm=true. Migration PHP runs with Laravel process privileges and is not sandboxed; execution is blocked until every configured database target is pinned as non-production. The catalog includes fixed service IDs and loaded instances only from configured DEV templates; preserve the selected instance exactly. One-shot units are status-only. Shared PHP-FPM, MySQL, Redis, and Valkey units require an administrator to verify and pin the exact non-production target in project_edit.systemd_target_fingerprints before restart. Project service restarts must match the configured repository, working directory, executable path, and any expected template arguments. Restart requires the installed host sudoers allowlist. Never use arbitrary SQL, shell commands, paths outside listed repositories, or service IDs outside the service catalog.
MARKDOWN;

    protected function boot(): void
    {
        // Keep the legacy initialize handshake available alongside modern discovery.
        unset($this->methods['subscriptions/listen']);

        $catalog = app(NativeCatalog::class);
        $request = request();
        $method = $request->input('method');
        $method = is_string($method) ? $method : '';

        switch ($method) {
            case 'tools/call':
                $this->tools = $this->resolveCalledTools($catalog, $request);
                $this->resources = [];
                $this->prompts = [];
                break;

            case 'tools/list':
                $this->tools = $catalog->toolsForRequest($request);
                $this->resources = [];
                $this->prompts = [];
                break;

            case 'resources/list':
            case 'resources/templates/list':
                $this->tools = [];
                $this->resources = $catalog->resourcesForRequest($request);
                $this->prompts = [];
                break;

            case 'resources/read':
                $this->tools = [];
                $this->resources = $this->resolveReadResources($catalog, $request);
                $this->prompts = [];
                break;

            case 'prompts/list':
            case 'prompts/get':
                $this->tools = [];
                $this->resources = [];
                $this->prompts = $catalog->promptsForRequest($request);
                break;

            case 'initialize':
            case 'server/discover':
            case 'ping':
                // Capabilities are static on Server except UI extension detection from resources.
                $this->tools = [];
                $this->resources = $method === 'ping' ? [] : $catalog->resourcesForRequest($request);
                $this->prompts = [];
                break;

            default:
                $this->tools = $catalog->toolsForRequest($request);
                $this->resources = $catalog->resourcesForRequest($request);
                $this->prompts = $catalog->promptsForRequest($request);
                break;
        }
    }

    /** @return list<NativeTool> */
    private function resolveCalledTools(NativeCatalog $catalog, Request $request): array
    {
        $name = $request->input('params.name');
        if (! is_string($name) || $name === '') {
            return [];
        }

        $tool = $catalog->tool($name, $request);
        if ($tool !== null) {
            return [$tool];
        }

        // Direct tools/call on both root /mcp and module-scoped /<module>/mcp resolves any
        // tool accessible in the caller's current context (including scheme-editor-v2 tools
        // such as shd_scheme_v2_apply_operation) while keeping root tools/list compact.
        // Execution access and scope are rechecked in NativeToolExecutor.
        $arguments = $request->input('params.arguments', []);
        $normalizedArgs = is_array($arguments) && ! array_is_list($arguments) ? $arguments : null;
        $tool = $catalog->accessibleTool($name, $request, $normalizedArgs);
        if ($tool !== null) {
            return [$tool];
        }

        return [];
    }

    /** @return list<Resource> */
    private function resolveReadResources(NativeCatalog $catalog, Request $request): array
    {
        $resources = $catalog->resourcesForRequest($request);
        $uri = $request->input('params.uri');
        if (is_string($uri) && str_starts_with($uri, 'shd://dashboards/projects/')) {
            foreach ($catalog->resources() as $resource) {
                if ($resource instanceof NativeCatalogResourceTemplate
                    && $resource->uriTemplate()->match($uri) !== null
                    && $resource->isAccessibleForUri($request, $uri)
                    && ! collect($resources)->contains(fn ($registered) => $registered->name() === $resource->name())) {
                    $resources[] = $resource;
                }
            }
        }

        return $resources;
    }

    protected function send(JsonRpcResponse $response, ServerContext $context, ?JsonRpcRequest $request = null): void
    {
        if ($request?->isLegacy()) {
            $this->transport->send($response->toJson());

            return;
        }

        parent::send($response, $context, $request);
    }
}
