import assert from 'node:assert/strict';
import { access, readFile, readdir } from 'node:fs/promises';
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

test('versioned widget artifacts retain the parent-origin checks', async (context) => {
  const root = new URL('../plugins/shd-mcp-plugin/widgets/', import.meta.url);
  const widgets = (await readdir(root, { withFileTypes: true }))
    .filter((entry) => entry.isDirectory() && entry.name !== '_shared')
    .map((entry) => entry.name);

  const artifactsExist = await Promise.all(widgets.map(async (widget) => {
    try {
      await access(new URL(`${widget}/v1/index.html`, root));
      return true;
    } catch (error) {
      if (error.code !== 'ENOENT') throw error;
      return false;
    }
  }));
  if (!artifactsExist.some(Boolean)) {
    context.skip('versioned widget artifacts are absent from the checkout');
    return;
  }

  for (const widget of widgets) {
    const html = await readFile(new URL(`${widget}/v1/index.html`, root), 'utf8');
    const postMessageCalls = html.split('\n').filter((line) => line.includes('.postMessage('));
    assert.ok(postMessageCalls.length > 0, widget);
    for (const call of postMessageCalls) {
      assert.match(call, /,\s*parentOrigin\)/, widget);
      assert.doesNotMatch(call, /,\s*['"]\*['"]\)/, widget);
    }

    const listeners = html.match(/addEventListener\('message',\s*function\s*\(\w+\)\s*\{\s*[^\n]*/g) ?? [];
    const expectedListeners = html.includes('data-shd-widget-write-actions="js"') ? 2 : 1;
    assert.equal(listeners.length, expectedListeners, widget);
    for (const listener of listeners) {
      assert.match(listener, /\{\s*if\s*\(!isTrustedParentMessage\(/, widget);
    }
  }
});
