import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';

function source(file) {
    return fs.readFileSync(new URL('../backend/host/Http/Controllers/Api/' + file + '.php', import.meta.url), 'utf8');
}

test('the registered Estimates project-filtered list maps by exact name to the Estimates owner', () => {
    const policy = source('McpResourcesPromptsActions');
    const mapping = policy.match(/private function mcpToolModule\(string \$tool, array \$arguments\): string\s*\{([\s\S]*?)\n    \}/);
    assert.ok(mapping, 'mcpToolModule is present');
    assert.match(mapping[1], /if \(\$tool === 'shd_list_estimates'\) \{\s*return 'estimates';\s*\}/);
    assert.doesNotMatch(mapping[1], /['"]shd_list_estimates_?['"]\s*=>\s*['"]estimates['"]/);
    assert.doesNotMatch(mapping[1], /\$arguments\[['"]module['"]\][\s\S]{0,120}return ['"]estimates['"]/);
});

test('canonical Estimates scope still requires module admission and resolved project owner access', () => {
    const scope = source('McpToolProjectScope');
    const authorization = source('McpProjectScopeAuthorization');
    const moduleAccess = source('McpHttpAccessAuthorization');
    assert.match(scope, /\['project_id'\]/);
    assert.match(scope, /\['project_id' => \$projectIds\[0\]\]/);
    assert.match(scope, /\(\$hasProjectArgument \|\| \$projectIds !== \[\]\) && \$controllerModule === ''[\s\S]{0,390}\$controllerModule = self::UNKNOWN_PROJECT_MODULE;/);
    assert.match(authorization, /userCanReadMcp\(\s*\$user,\s*\$scopeModule,\s*\$requiredAccess,\s*\$scopeSubject,/);
    assert.match(authorization, /\['kind' => 'id', 'value' => \$projectId\]/);
    assert.match(authorization, /userCanAccessProject\(\$user, \$candidate\)/);
    assert.match(moduleAccess, /\['estimates', 'read'\] => \['estimates\.read'\]/);
});
