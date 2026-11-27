import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';

const widgetFiles = [
  'plugins/shd-mcp-plugin/widgets/_shared/universal-widget.html',
  'plugins/shd-mcp-plugin/widgets/_shared/write-actions.js',
  'plugins/shd-mcp-plugin/widgets/active-projects/source.html',
  'plugins/shd-mcp-plugin/widgets/controller-observability/source.html',
];

for (const file of widgetFiles) {
  test(`${file} restricts parent messaging to a trusted PM origin`, async () => {
    const source = await readFile(new URL(`../${file}`, import.meta.url), 'utf8');
    assert.match(source, /https:\/\/dev-pm\.shd\.guru/);
    assert.match(source, /https:\/\/pm\.shd\.guru/);
    assert.match(source, /new URL\(document\.referrer\)\.origin/);
    assert.match(source, /event\.source === window\.parent|event\.source===window\.parent/);
    assert.match(source, /event\.origin === parentOrigin|event\.origin===parentOrigin/);

    const postMessageCalls = source.match(/[^\n]*\.postMessage\([^\n]*/g) ?? [];
    assert.ok(postMessageCalls.length > 0, 'expected parent postMessage calls');
    assert.ok(postMessageCalls.every((call) => call.includes('parentOrigin')));
    assert.ok(postMessageCalls.every((call) => !/['"]\*['"]/.test(call)));
  });
}
