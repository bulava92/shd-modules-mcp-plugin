import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..');

function read(relPath) {
    return fs.readFileSync(path.join(repoRoot, relPath), 'utf8');
}

test('shd-routing module-map.md and SKILL.md define Time Tracking as an independent domain with explicit web-only boundaries', () => {
    const moduleMap = read('plugins/shd-mcp-plugin/skills/shd-routing/references/module-map.md');
    const routingSkill = read('plugins/shd-mcp-plugin/skills/shd-routing/SKILL.md');
    const ttSkill = read('plugins/shd-mcp-plugin/skills/shd-time-tracking/SKILL.md');
    const ttBounds = read('plugins/shd-mcp-plugin/skills/shd-time-tracking/references/channel-boundaries.md');

    for (const doc of [moduleMap, routingSkill, ttSkill]) {
        assert.ok(doc.includes('shd_time_tracking_daily_reconciliation'), 'Prompt shd_time_tracking_daily_reconciliation must be documented');
        assert.ok(doc.includes('shd://modules/time-tracking/guide'), 'Guide resource must be documented');
        assert.ok(!doc.includes('shd_find_time_operation'), 'Nonexistent shd_find_time_operation must not be referenced');
    }

    // Unsupported Time Tracking actions and fields must be explicitly documented with safe web paths
    for (const marker of [
        'DELETE /api/v1/time-tracking/budgets/{budget}',
        'DELETE /api/v1/time-tracking/rates/{rate}',
        'GET /api/v1/time-tracking/reports/export.csv',
        'GET /api/v1/time-tracking/billing/handoffs',
        'entry_ids',
        'task_id',
        'tax_rate',
        'discount_amount',
        'issued_at',
        'due_date',
        'only_approved',
        '/time-tracking/billing',
    ]) {
        assert.ok(moduleMap.includes(marker), `module-map.md missing Time Tracking boundary: ${marker}`);
        assert.ok(ttBounds.includes(marker), `channel-boundaries.md missing Time Tracking boundary: ${marker}`);
    }

    // Platform module boundaries (PCC, Home App, Services, Estimates, Automation)
    for (const marker of [
        'Project Client Cabinet',
        'agents',
        '/client-cabinet/access',
        '/p/{project}/client/field-reports/{report}/evidence/{asset}',
        'Home App',
        'manage_home_app',
        '/p/{project}/integrations/app-home-agent/*',
        'Services',
        'shd://services/catalog',
        'Estimates',
        '/estimates/public/{token}',
        'Automation',
        '/api/v1/automation/events/ingest',
    ]) {
        assert.ok(moduleMap.includes(marker), `module-map.md missing platform entry/boundary: ${marker}`);
    }
});

test('McpTasksAndDocumentsExecutionOperations.php maps exact registered Time Tracking MCP tools without stale names', () => {
    const php = read('backend/host/Http/Controllers/Api/McpTasksAndDocumentsExecutionOperations.php');
    assert.ok(!php.includes('shd_find_time_operation'), 'Stale shd_find_time_operation must be removed');
    assert.ok(!php.includes('shd_list_billing_handoffs'), 'Stale shd_list_billing_handoffs must be removed');

    const fnMatch = php.match(/private function mcpTimeTrackingOperations\(string \$tool\): \?array\s*\{([\s\S]*?)\n    \}/);
    assert.ok(fnMatch, 'mcpTimeTrackingOperations method not found');
    const mappedTools = [...new Set([...fnMatch[1].matchAll(/'(shd_[a-z0-9_]+)'/g)].map((m) => m[1]))].sort();
    assert.equal(mappedTools.length, 29, `Expected 29 Time Tracking tools, found ${mappedTools.length}`);

    const providerPath = '/var/www/shd-modules-time-tracking/backend/host/Mcp/Catalog/TimeTrackingToolCatalogProvider.php';
    if (fs.existsSync(providerPath)) {
        const providerPhp = fs.readFileSync(providerPath, 'utf8');
        const providerTools = [...new Set([...providerPhp.matchAll(/'(shd_[a-z0-9_]+)'/g)].map((m) => m[1]))].sort();
        assert.deepEqual(mappedTools, providerTools, 'mcpTimeTrackingOperations must match TimeTrackingToolCatalogProvider exactly');
    }
});
