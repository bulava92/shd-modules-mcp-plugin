import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

function createFakeDom({ lang = 'en', referrer = 'https://dev-pm.shd.guru/tasks' } = {}) {
  class FakeElement {
    constructor(tagName) {
      this.tagName = String(tagName || 'div').toUpperCase();
      this.children = [];
      this.parentNode = null;
      this.className = '';
      this.textContent = '';
      this.hidden = false;
      this.disabled = false;
      this.required = false;
      this.type = '';
      this.name = '';
      this.value = '';
      this.checked = false;
      this.rows = 0;
      this.placeholder = '';
      this.id = '';
      this.dataset = {};
      this.attributes = new Map();
      this.listeners = new Map();
    }
    setAttribute(name, value) {
      this.attributes.set(name, String(value));
      if (name === 'name') this.name = String(value);
      if (name === 'id') this.id = String(value);
    }
    getAttribute(name) {
      if (name === 'name' && this.name) return this.name;
      if (name === 'id' && this.id) return this.id;
      return this.attributes.has(name) ? this.attributes.get(name) : null;
    }
    append(...nodes) {
      for (const node of nodes) {
        if (!node) continue;
        node.parentNode = this;
        this.children.push(node);
      }
    }
    replaceChildren(...nodes) {
      this.children = [];
      this.append(...nodes);
    }
    get lastChild() {
      return this.children[this.children.length - 1] || null;
    }
    addEventListener(type, fn) {
      if (!this.listeners.has(type)) this.listeners.set(type, []);
      this.listeners.get(type).push(fn);
    }
    dispatchEvent(event) {
      const ev = typeof event === 'string' ? { type: event, preventDefault() {} } : event;
      ev.target = ev.target || this;
      ev.preventDefault = ev.preventDefault || (() => {});
      for (const fn of this.listeners.get(ev.type) || []) {
        fn(ev);
      }
    }
    click() {
      this.dispatchEvent({ type: 'click', preventDefault() {} });
    }
    contains(node) {
      let cur = node;
      while (cur) {
        if (cur === this) return true;
        cur = cur.parentNode;
      }
      return false;
    }
    querySelectorAll(selector) {
      const results = [];
      const walk = (el) => {
        for (const child of el.children) {
          if (matchesSelector(child, selector)) results.push(child);
          walk(child);
        }
      };
      walk(this);
      return results;
    }
    querySelector(selector) {
      return this.querySelectorAll(selector)[0] || null;
    }
  }

  function matchesSelector(el, selector) {
    if (selector === '[name]') return Boolean(el.name || el.attributes.has('name'));
    if (selector.startsWith('.')) {
      return el.className.split(/\s+/).includes(selector.slice(1));
    }
    const m = selector.match(/^([a-z]+)\[name="([^"]+)"\]$/i);
    if (m) {
      return el.tagName === m[1].toUpperCase() && el.name === m[2];
    }
    return el.tagName === selector.toUpperCase();
  }

  const body = new FakeElement('body');
  const main = new FakeElement('main');
  const refreshBtn = new FakeElement('button');
  refreshBtn.id = 'refresh';
  let refreshClicks = 0;
  refreshBtn.addEventListener('click', () => {
    refreshClicks += 1;
  });
  body.append(main, refreshBtn);

  const storage = new Map();
  const docListeners = new Map();
  const winListeners = new Map();

  const document = {
    referrer,
    documentElement: { lang },
    body,
    createElement: (tag) => new FakeElement(tag),
    querySelector: (sel) => (sel === 'main' ? main : body.querySelector(sel)),
    getElementById: (id) => (id === 'refresh' ? refreshBtn : null),
    addEventListener: (type, fn) => {
      if (!docListeners.has(type)) docListeners.set(type, []);
      docListeners.get(type).push(fn);
    },
  };

  const windowObj = {
    document,
    parent: {
      postMessage() {},
    },
    setTimeout,
    clearTimeout,
    __SHD_WIDGET_TIMEOUT_MS__: 50,
    sessionStorage: {
      getItem: (k) => (storage.has(k) ? storage.get(k) : null),
      setItem: (k, v) => storage.set(k, String(v)),
      removeItem: (k) => storage.delete(k),
    },
    addEventListener: (type, fn) => {
      if (!winListeners.has(type)) winListeners.set(type, []);
      winListeners.get(type).push(fn);
    },
  };

  return {
    window: windowObj,
    document,
    main,
    getRefreshClicks: () => refreshClicks,
  };
}

async function bootWidget({ callTool, lang = 'en' }) {
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const env = createFakeDom({ lang });
  env.window.openai = { callTool };
  const context = vm.createContext({
    window: env.window,
    document: env.document,
    URL,
    Map,
    Promise,
    Error,
    Number,
    Boolean,
    String,
    Object,
    Array,
    JSON,
    Date,
    Math,
    crypto: globalThis.crypto,
    setTimeout,
    clearTimeout,
  });
  vm.runInContext(source, context);
  return {
    ...env,
    update: env.window.__SHD_WIDGET_ACTIONS_UPDATE__,
    getState: env.window.__SHD_WIDGET_ACTIONS_STATE__,
  };
}

async function flushMicrotasks() {
  for (let i = 0; i < 8; i += 1) {
    await Promise.resolve();
  }
}

test('S.05/W.02: preserves original idempotency_key & version on disconnect/timeout retry, separates Find result and Create another', async () => {
  const calls = [];
  let mode = 'timeout';

  const app = await bootWidget({
    callTool: async (name, args) => {
      calls.push({ name, args });
      if (mode === 'timeout') {
        const err = new Error('Gateway timed out');
        err.shdOutcome = 'uncertain';
        throw err;
      }
      if (mode === 'success') {
        return {
          structuredContent: {
            ok: true,
            replayed: calls.length > 1,
            owner_receipt: {
              owner_module: 'tasks',
              entity_id: 901,
              version: '2026-12-13T10:00:00Z',
              idempotency_key: args.idempotency_key,
              deliveries: [
                { channel: 'telegram', recipient: 'u1', state: 'delivered' },
                { channel: 'email', recipient: 'u2', state: 'failed' },
              ],
            },
          },
        };
      }
      if (mode === 'receipt_found') {
        return {
          structuredContent: {
            found: true,
            owner_receipt: {
              owner_module: 'tasks',
              entity_id: 901,
              version: '2026-12-13T10:00:00Z',
              idempotency_key: args.idempotency_key,
            },
          },
        };
      }
      return { structuredContent: { ok: true } };
    },
  });

  app.update({
    data: [{ id: 10, project_id: 7, title: 'Original', updated_at: '2026-12-12T08:00:00Z' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'create-task',
            tool: 'shd_create_task',
            label: { en: 'Create task', ru: 'Создать задачу' },
            idempotencyKey: true,
            receiptTool: 'shd_lookup_task_receipt',
            fields: [
              { name: 'project_id', label: { en: 'Project' }, type: 'number', required: true, default: 7 },
              { name: 'title', label: { en: 'Title' }, type: 'text', required: true },
              { name: 'expected_updated_at', label: { en: 'Version' }, type: 'text', default: '2026-12-12T08:00:00Z' },
            ],
          },
        ],
      },
    },
  });

  const select = app.main.querySelector('.shd-widget-actions-select');
  select.value = 'create-task';
  select.dispatchEvent('change');

  const titleInput = app.main.querySelector('input[name="title"]');
  titleInput.value = 'Install relay';
  titleInput.dispatchEvent('input');

  // 1. First submit -> timeout/uncertain
  const form = app.main.querySelector('.shd-widget-actions-form');
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls.length, 1);
  const originalKey = calls[0].args.idempotency_key;
  assert.ok(typeof originalKey === 'string' && originalKey.startsWith('shd-widget-'));
  assert.equal(calls[0].args.expected_updated_at, '2026-12-12T08:00:00Z');

  const st1 = app.getState();
  assert.equal(st1.intent.outcome, 'uncertain');
  assert.equal(st1.intent.idempotencyKey, originalKey);
  assert.equal(app.main.querySelector('.shd-widget-actions-retry').hidden, false);
  assert.equal(app.main.querySelector('.shd-widget-actions-lookup').hidden, false);
  assert.equal(app.main.querySelector('.shd-widget-actions-submit').hidden, true);
  assert.equal(app.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'uncertain');

  // 2. Changing input while uncertain intent is open MUST NOT silently create a new key
  titleInput.value = 'Different title';
  titleInput.dispatchEvent('input');
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();
  assert.equal(calls.length, 1, 'changed input during uncertain intent must not silently fire a new key');

  // 3. Clicking Retry MUST send the EXACT SAME original key & original pinned arguments
  mode = 'success';
  app.main.querySelector('.shd-widget-actions-retry').click();
  await flushMicrotasks();

  assert.equal(calls.length, 2);
  assert.equal(calls[1].name, 'shd_create_task');
  assert.equal(calls[1].args.idempotency_key, originalKey, 'retry must preserve exact original idempotency_key');
  assert.equal(calls[1].args.title, 'Install relay', 'retry must resend original pinned payload');
  assert.equal(calls[1].args.expected_updated_at, '2026-12-12T08:00:00Z');

  const st2 = app.getState();
  assert.equal(st2.intent.outcome, 'succeeded');
  const receiptText = app.main.querySelector('.shd-widget-actions-receipt').textContent;
  assert.match(receiptText, /tasks/);
  assert.match(receiptText, /901/);
  assert.match(receiptText, /telegram\(u1\)=delivered/);
  assert.match(receiptText, /email\(u2\)=failed/);

  // 4. Create another -> fresh distinct key for a deliberate second identical command
  app.main.querySelector('.shd-widget-actions-new').click();
  const titleInput2 = app.main.querySelector('input[name="title"]');
  titleInput2.value = 'Install relay';
  titleInput2.dispatchEvent('input');
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls.length, 3);
  assert.notEqual(calls[2].args.idempotency_key, originalKey, 'deliberate new intent must get a fresh idempotency_key');

  // 5. Timeout followed by Find result (read-only lookup without mutating!)
  mode = 'timeout';
  app.main.querySelector('.shd-widget-actions-new').click();
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();
  assert.equal(calls.length, 4);
  const thirdKey = calls[3].args.idempotency_key;

  mode = 'receipt_found';
  app.main.querySelector('.shd-widget-actions-lookup').click();
  await flushMicrotasks();
  assert.equal(calls.length, 5);
  assert.equal(calls[4].name, 'shd_lookup_task_receipt', 'Find result must call read-only receiptTool, not mutate');
  assert.equal(calls[4].args.idempotency_key, thirdKey);
  assert.equal(app.getState().intent.outcome, 'succeeded');
});

test('S.05/W.02: distinguishes domain conflict (409) and access denial (403) while preserving draft on conflict', async () => {
  let nextResponse = null;
  const app = await bootWidget({
    callTool: async () => nextResponse,
  });

  app.update({
    data: [{ id: 55, title: 'Draft', updated_at: '2026-12-10T01:00:00Z' }],
    meta: {
      widget: {
        id: 'finance',
        actions: [
          {
            id: 'archive-doc',
            tool: 'shd_finance_document_action',
            label: { en: 'Archive' },
            idempotencyKey: true,
            fields: [
              { name: 'expected_updated_at', label: { en: 'Version' }, type: 'text', default: '2026-12-10T01:00:00Z' },
              { name: 'comment', label: { en: 'Comment' }, type: 'text' },
            ],
          },
        ],
      },
    },
  });

  const select = app.main.querySelector('.shd-widget-actions-select');
  select.value = 'archive-doc';
  select.dispatchEvent('change');

  const commentInput = app.main.querySelector('input[name="comment"]');
  commentInput.value = 'Keep my draft';
  commentInput.dispatchEvent('input');

  const form = app.main.querySelector('.shd-widget-actions-form');

  // Domain conflict (409)
  nextResponse = {
    isError: true,
    structuredContent: { ok: false, status: 409, error: 'version_mismatch', message: 'Record changed since preview' },
  };
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(app.getState().intent.outcome, 'conflict');
  assert.equal(app.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'conflict');
  assert.equal(app.getState().inputs.comment, 'Keep my draft', 'draft must be preserved on conflict');

  // Access denial (403)
  nextResponse = {
    isError: true,
    structuredContent: { ok: false, status: 403, error: 'forbidden', message: 'Access denied' },
  };
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(app.getState().intent.outcome, 'denied');
  assert.equal(app.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'denied');
});

test('S.05: blocks initial submit when sessionStorage.setItem fails so no command fires without a persisted key', async () => {
  const calls = [];
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const env = createFakeDom({ lang: 'en' });
  env.window.sessionStorage.setItem = () => {
    const err = new Error('QuotaExceededError');
    err.name = 'QuotaExceededError';
    throw err;
  };
  env.window.openai = {
    callTool: async (name, args) => {
      calls.push({ name, args });
      return { structuredContent: { ok: true } };
    },
  };
  const context = vm.createContext({
    window: env.window,
    document: env.document,
    URL,
    Map,
    Promise,
    Error,
    Number,
    Boolean,
    String,
    Object,
    Array,
    JSON,
    Date,
    Math,
    crypto: globalThis.crypto,
    setTimeout,
    clearTimeout,
  });
  vm.runInContext(source, context);

  env.window.__SHD_WIDGET_ACTIONS_UPDATE__({
    data: [{ id: 10, title: 'Original' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'create-task',
            tool: 'shd_create_task',
            label: { en: 'Create task' },
            idempotencyKey: true,
            fields: [{ name: 'title', label: { en: 'Title' }, type: 'text', required: true }],
          },
        ],
      },
    },
  });

  const select = env.main.querySelector('.shd-widget-actions-select');
  select.value = 'create-task';
  select.dispatchEvent('change');

  const titleInput = env.main.querySelector('input[name="title"]');
  titleInput.value = 'Will be blocked';
  titleInput.dispatchEvent('input');

  const form = env.main.querySelector('.shd-widget-actions-form');
  form.dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls.length, 0, 'tool must NOT be called when intent persistence fails');
  assert.equal(env.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'error');
  assert.match(env.main.querySelector('.shd-widget-actions-status').textContent, /sessionStorage|tab storage/i);
});

test('S.05: switching action and returning preserves uncertain key & allows receipt lookup even if storage is cleared/full afterwards', async () => {
  const calls = [];
  let mode = 'timeout';
  const app = await bootWidget({
    callTool: async (name, args) => {
      calls.push({ name, args });
      if (mode === 'timeout') {
        const err = new Error('Disconnect');
        err.shdOutcome = 'uncertain';
        throw err;
      }
      if (mode === 'receipt_found') {
        return {
          structuredContent: {
            found: true,
            owner_receipt: {
              owner_module: 'tasks',
              entity_id: 777,
              version: '2026-12-13T11:00:00Z',
              idempotency_key: args.idempotency_key,
            },
          },
        };
      }
      return { structuredContent: { ok: true } };
    },
  });

  app.update({
    data: [{ id: 10, title: 'Original' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'create-task',
            tool: 'shd_create_task',
            label: { en: 'Create task' },
            idempotencyKey: true,
            receiptTool: 'shd_lookup_task_receipt',
            fields: [{ name: 'title', label: { en: 'Title' }, type: 'text', required: true }],
          },
          {
            id: 'other-action',
            tool: 'shd_other_action',
            label: { en: 'Other action' },
            idempotencyKey: true,
            fields: [{ name: 'note', label: { en: 'Note' }, type: 'text' }],
          },
        ],
      },
    },
  });

  const select = app.main.querySelector('.shd-widget-actions-select');
  select.value = 'create-task';
  select.dispatchEvent('change');

  const titleInput = app.main.querySelector('input[name="title"]');
  titleInput.value = 'Switch test task';
  titleInput.dispatchEvent('input');

  app.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls.length, 1);
  const originalKey = calls[0].args.idempotency_key;
  assert.equal(app.getState().intent.outcome, 'uncertain');

  // Now simulate storage becoming empty & unwritable before switching away and returning
  app.window.sessionStorage.getItem = () => null;
  app.window.sessionStorage.setItem = () => {
    throw new Error('QuotaExceededError');
  };

  // Switch to another action and back
  select.value = 'other-action';
  select.dispatchEvent('change');
  assert.equal(app.getState().action.id, 'other-action');
  assert.equal(app.getState().intent, null);

  select.value = 'create-task';
  select.dispatchEvent('change');
  assert.equal(app.getState().action.id, 'create-task');
  assert.equal(app.getState().intent?.outcome, 'uncertain', 'uncertain intent must survive action switch');
  assert.equal(app.getState().intent?.idempotencyKey, originalKey, 'original idempotency_key must be preserved on return');
  assert.equal(app.main.querySelector('.shd-widget-actions-lookup').hidden, false);
  assert.equal(app.main.querySelector('.shd-widget-actions-retry').hidden, false);
  assert.equal(app.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'uncertain');

  // Verify receipt lookup uses the exact original key
  mode = 'receipt_found';
  app.main.querySelector('.shd-widget-actions-lookup').click();
  await flushMicrotasks();
  assert.equal(calls.length, 2);
  assert.equal(calls[1].name, 'shd_lookup_task_receipt');
  assert.equal(calls[1].args.idempotency_key, originalKey);
  assert.equal(app.getState().intent.outcome, 'succeeded');
});

test('S.05: widget reload during in_flight promotes orphaned intent to uncertain, blocks new-key submit, and preserves key across action switch for lookup & retry', async () => {
  const sharedStorage = new Map();
  const makeEnvWithStorage = (lang = 'en') => {
    const env = createFakeDom({ lang });
    env.window.sessionStorage = {
      getItem: (k) => (sharedStorage.has(k) ? sharedStorage.get(k) : null),
      setItem: (k, v) => sharedStorage.set(k, String(v)),
      removeItem: (k) => sharedStorage.delete(k),
    };
    return env;
  };
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const bootIntoEnv = (env, callTool) => {
    env.window.openai = { callTool };
    const context = vm.createContext({
      window: env.window,
      document: env.document,
      URL,
      Map,
      Promise,
      Error,
      Number,
      Boolean,
      String,
      Object,
      Array,
      JSON,
      Date,
      Math,
      crypto: globalThis.crypto,
      setTimeout,
      clearTimeout,
    });
    vm.runInContext(source, context);
    return {
      ...env,
      update: env.window.__SHD_WIDGET_ACTIONS_UPDATE__,
      getState: env.window.__SHD_WIDGET_ACTIONS_STATE__,
    };
  };

  const widgetPayload = {
    data: [{ id: 10, title: 'Original' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'create-task',
            tool: 'shd_create_task',
            label: { en: 'Create task' },
            idempotencyKey: true,
            receiptTool: 'shd_lookup_task_receipt',
            fields: [{ name: 'title', label: { en: 'Title' }, type: 'text', required: true }],
          },
          {
            id: 'other-action',
            tool: 'shd_other_action',
            label: { en: 'Other action' },
            idempotencyKey: true,
            fields: [{ name: 'note', label: { en: 'Note' }, type: 'text' }],
          },
        ],
      },
    },
  };

  // 1. First widget instance sends a write command whose promise NEVER resolves (widget reloads mid-flight!)
  const firstCalls = [];
  const app1 = bootIntoEnv(makeEnvWithStorage('en'), (name, args) => {
    firstCalls.push({ name, args });
    return new Promise(() => {}); // Never resolves before reload
  });
  app1.update(widgetPayload);

  const select1 = app1.main.querySelector('.shd-widget-actions-select');
  select1.value = 'create-task';
  select1.dispatchEvent('change');
  const title1 = app1.main.querySelector('input[name="title"]');
  title1.value = 'Install gateway';
  title1.dispatchEvent('input');
  app1.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(firstCalls.length, 1);
  const originalKey = firstCalls[0].args.idempotency_key;
  assert.ok(typeof originalKey === 'string' && originalKey.startsWith('shd-widget-'));
  const storedRaw = sharedStorage.get('shd-widget-intent:tasks:create-task');
  assert.ok(storedRaw, 'in_flight intent must be persisted in sessionStorage before reload');
  assert.equal(JSON.parse(storedRaw).outcome, 'in_flight');

  // 2. Simulate full widget reload (fresh JS VM sharing the same tab sessionStorage)
  const secondCalls = [];
  let secondMode = 'not_found';
  const app2 = bootIntoEnv(makeEnvWithStorage('en'), async (name, args) => {
    secondCalls.push({ name, args });
    if (name === 'shd_lookup_task_receipt') {
      if (secondMode === 'receipt_found') {
        return {
          structuredContent: {
            found: true,
            owner_receipt: {
              owner_module: 'tasks',
              entity_id: 955,
              idempotency_key: args.idempotency_key,
            },
          },
        };
      }
      return { structuredContent: { found: false } };
    }
    return {
      structuredContent: {
        ok: true,
        replayed: true,
        owner_receipt: {
          owner_module: 'tasks',
          entity_id: 955,
          idempotency_key: args.idempotency_key,
        },
      },
    };
  });
  app2.update(widgetPayload);

  // Select action after reload -> orphaned in_flight MUST automatically become uncertain!
  const select2 = app2.main.querySelector('.shd-widget-actions-select');
  select2.value = 'create-task';
  select2.dispatchEvent('change');

  assert.equal(app2.getState().intent?.outcome, 'uncertain', 'orphaned in_flight must be promoted to uncertain after reload');
  assert.equal(app2.getState().intent?.idempotencyKey, originalKey);
  assert.equal(app2.main.querySelector('.shd-widget-actions-submit').hidden, true, 'normal submit must be hidden until resolved');
  assert.equal(app2.main.querySelector('.shd-widget-actions-retry').hidden, false, 'Retry must be visible after reload');
  assert.equal(app2.main.querySelector('.shd-widget-actions-lookup').hidden, false, 'Find result must be visible after reload');
  assert.equal(app2.main.querySelector('.shd-widget-actions-new').hidden, false, 'New intent must be visible after reload');
  assert.equal(app2.main.querySelector('.shd-widget-actions-status').getAttribute('data-shd-outcome'), 'uncertain');

  // Attempting normal submit (even with identical input!) MUST NOT generate a new key or overwrite originalKey!
  app2.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();
  assert.equal(secondCalls.length, 0, 'normal submit during restored in_flight/uncertain MUST be blocked');
  assert.equal(app2.getState().intent?.idempotencyKey, originalKey);

  // Switch away to another action and back -> originalKey & uncertain status STILL preserved!
  select2.value = 'other-action';
  select2.dispatchEvent('change');
  select2.value = 'create-task';
  select2.dispatchEvent('change');
  assert.equal(app2.getState().intent?.outcome, 'uncertain');
  assert.equal(app2.getState().intent?.idempotencyKey, originalKey);
  assert.equal(app2.main.querySelector('.shd-widget-actions-lookup').hidden, false);
  assert.equal(app2.main.querySelector('.shd-widget-actions-retry').hidden, false);

  // Find result uses exact originalKey (not found -> stays uncertain with same key)
  app2.main.querySelector('.shd-widget-actions-lookup').click();
  await flushMicrotasks();
  assert.equal(secondCalls.length, 1);
  assert.equal(secondCalls[0].name, 'shd_lookup_task_receipt');
  assert.equal(secondCalls[0].args.idempotency_key, originalKey);
  assert.equal(app2.getState().intent?.outcome, 'uncertain');

  // Retry sends exact originalKey & original pinned payload
  app2.main.querySelector('.shd-widget-actions-retry').click();
  await flushMicrotasks();
  assert.equal(secondCalls.length, 2);
  assert.equal(secondCalls[1].name, 'shd_create_task');
  assert.equal(secondCalls[1].args.idempotency_key, originalKey);
  assert.equal(secondCalls[1].args.title, 'Install gateway');
  assert.equal(app2.getState().intent?.outcome, 'succeeded');

  // Explicit New intent allows minting a fresh distinct key
  app2.main.querySelector('.shd-widget-actions-new').click();
  app2.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();
  assert.equal(secondCalls.length, 3);
  assert.notEqual(secondCalls[2].args.idempotency_key, originalKey);
});

test('S.05 v5: sessionStorage.getItem error after reload blocks new-key submit even if setItem recovers, and restores original key once readable', async () => {
  const sharedStorage = new Map();
  let getItemThrows = false;
  let getItemThrowCount = 0;
  let setItemCalledCount = 0;

  const makeFlakyEnv = (lang = 'en') => {
    const env = createFakeDom({ lang });
    env.window.sessionStorage = {
      getItem: (k) => {
        if (getItemThrows) {
          getItemThrowCount += 1;
          throw new Error('SecurityError: sessionStorage temporarily unreadable');
        }
        return sharedStorage.has(k) ? sharedStorage.get(k) : null;
      },
      setItem: (k, v) => {
        setItemCalledCount += 1;
        sharedStorage.set(k, String(v));
      },
      removeItem: (k) => sharedStorage.delete(k),
    };
    return env;
  };
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const bootIntoEnv = (env, callTool) => {
    env.window.openai = { callTool };
    const context = vm.createContext({
      window: env.window,
      document: env.document,
      URL,
      Map,
      Set,
      Promise,
      Error,
      Number,
      Boolean,
      String,
      Object,
      Array,
      JSON,
      Date,
      Math,
      crypto: globalThis.crypto,
      setTimeout,
      clearTimeout,
    });
    vm.runInContext(source, context);
    return {
      ...env,
      update: env.window.__SHD_WIDGET_ACTIONS_UPDATE__,
      getState: env.window.__SHD_WIDGET_ACTIONS_STATE__,
    };
  };

  const widgetPayload = {
    data: [{ id: 10, title: 'Original' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'create-task',
            tool: 'shd_create_task',
            label: { en: 'Create task' },
            idempotencyKey: true,
            receiptTool: 'shd_lookup_task_receipt',
            fields: [{ name: 'title', label: { en: 'Title' }, type: 'text', required: true }],
          },
          {
            id: 'other-action',
            tool: 'shd_other_action',
            label: { en: 'Other action' },
            idempotencyKey: true,
            fields: [{ name: 'note', label: { en: 'Note' }, type: 'text' }],
          },
        ],
      },
    },
  };

  // 1. Instance 1 sends action A and reloads while in_flight
  const calls1 = [];
  const app1 = bootIntoEnv(makeFlakyEnv('en'), (name, args) => {
    calls1.push({ name, args });
    return new Promise(() => {});
  });
  app1.update(widgetPayload);
  const sel1 = app1.main.querySelector('.shd-widget-actions-select');
  sel1.value = 'create-task';
  sel1.dispatchEvent('change');
  const title1 = app1.main.querySelector('input[name="title"]');
  title1.value = 'Critical command A';
  title1.dispatchEvent('input');
  app1.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls1.length, 1);
  const originalKey = calls1[0].args.idempotency_key;
  assert.equal(JSON.parse(sharedStorage.get('shd-widget-intent:tasks:create-task')).idempotencyKey, originalKey);

  // 2. Reload into fresh VM where getItem throws on select AND on resolveIntentForSubmit, while setItem WOULD succeed!
  getItemThrows = true;
  setItemCalledCount = 0;
  const calls2 = [];
  const app2 = bootIntoEnv(makeFlakyEnv('en'), async (name, args) => {
    calls2.push({ name, args });
    return {
      structuredContent: {
        ok: true,
        replayed: true,
        owner_receipt: { owner_module: 'tasks', entity_id: 999, idempotency_key: args.idempotency_key },
      },
    };
  });
  app2.update(widgetPayload);

  const sel2 = app2.main.querySelector('.shd-widget-actions-select');
  sel2.value = 'create-task';
  sel2.dispatchEvent('change');

  assert.ok(app2.getState().recoveryReadError, 'recoveryReadError must be tracked distinctly when getItem throws');
  assert.equal(app2.getState().recoveryReadError.code, 'storage_read_unavailable');
  assert.equal(app2.main.querySelector('.shd-widget-actions-submit').hidden, true, 'submit must be hidden on storage read error');
  assert.equal(app2.main.querySelector('.shd-widget-actions-check-storage').hidden, false, 'check storage recovery button must be visible');
  assert.equal(app2.main.querySelector('.shd-widget-actions-retry').hidden, true, 'write retry must stay hidden while storage is unreadable');
  assert.equal(app2.main.querySelector('.shd-widget-actions-new').hidden, false, 'explicit New intent must be available');

  // Fill same input and attempt submit while getItem throws (even though setItem is writable!)
  const title2 = app2.main.querySelector('input[name="title"]');
  title2.value = 'Critical command A';
  title2.dispatchEvent('input');
  app2.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls2.length, 0, 'tools/call MUST NOT run while storage read fails');
  assert.equal(setItemCalledCount, 0, 'setItem MUST NOT overwrite old in_flight key');
  assert.equal(JSON.parse(sharedStorage.get('shd-widget-intent:tasks:create-task')).idempotencyKey, originalKey, 'original in_flight key in sessionStorage preserved untouched');

  // Switch to another action and return while getItem still throws -> still blocked!
  sel2.value = 'other-action';
  sel2.dispatchEvent('change');
  sel2.value = 'create-task';
  sel2.dispatchEvent('change');
  assert.ok(app2.getState().recoveryReadError, 'returning to action A while unreadable keeps recoveryReadError active');
  assert.equal(app2.main.querySelector('.shd-widget-actions-submit').hidden, true);

  // 3. Storage read recovers -> switching away & back OR submitting restores original in_flight -> uncertain key (NO new key!)
  getItemThrows = false;
  sel2.value = 'other-action';
  sel2.dispatchEvent('change');
  sel2.value = 'create-task';
  sel2.dispatchEvent('change');

  assert.equal(app2.getState().recoveryReadError, null, 'recoveryReadError cleared once read succeeds');
  assert.equal(app2.getState().intent?.outcome, 'uncertain');
  assert.equal(app2.getState().intent?.idempotencyKey, originalKey, 'original key recovered after storage access restored');
  assert.equal(app2.main.querySelector('.shd-widget-actions-submit').hidden, true);
  assert.equal(app2.main.querySelector('.shd-widget-actions-retry').hidden, false);
  assert.equal(app2.main.querySelector('.shd-widget-actions-lookup').hidden, false);

  // Retry sends EXACT original key & original pinned payload
  app2.main.querySelector('.shd-widget-actions-retry').click();
  await flushMicrotasks();
  assert.equal(calls2.length, 1);
  assert.equal(calls2[0].args.idempotency_key, originalKey);
  assert.equal(calls2[0].args.title, 'Critical command A');
  assert.equal(app2.getState().intent?.outcome, 'succeeded');

  // 4. Separate reload with unreadable storage -> explicit New intent allows starting fresh once writable
  sharedStorage.set('shd-widget-intent:tasks:create-task', JSON.stringify({
    actionId: 'create-task',
    tool: 'shd_create_task',
    keyName: 'idempotency_key',
    idempotencyKey: 'old-abandoned-key',
    fingerprint: '{}',
    args: { title: 'Old', idempotency_key: 'old-abandoned-key' },
    draftValues: { title: 'Old' },
    outcome: 'in_flight',
  }));
  getItemThrows = true;
  const calls3 = [];
  const app3 = bootIntoEnv(makeFlakyEnv('en'), async (name, args) => {
    calls3.push({ name, args });
    return { structuredContent: { ok: true } };
  });
  app3.update(widgetPayload);
  const sel3 = app3.main.querySelector('.shd-widget-actions-select');
  sel3.value = 'create-task';
  sel3.dispatchEvent('change');
  assert.ok(app3.getState().recoveryReadError);

  // User explicitly clicks New intent to abandon previous command, storage becomes writable
  getItemThrows = false;
  app3.main.querySelector('.shd-widget-actions-new').click();
  assert.equal(app3.getState().recoveryReadError, null);
  assert.equal(app3.main.querySelector('.shd-widget-actions-submit').hidden, false);
  const title3 = app3.main.querySelector('input[name="title"]');
  title3.value = 'Deliberate fresh command';
  title3.dispatchEvent('input');
  app3.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();
  assert.equal(calls3.length, 1);
  assert.notEqual(calls3[0].args.idempotency_key, 'old-abandoned-key');
});

test('S.05 v6: clicking Check storage after storage read recovery NEVER invokes tools/call, displays object/version/key, and exposes Find result & explicit Retry', async () => {
  const sharedStorage = new Map();
  let getItemThrows = false;
  const makeFlakyEnv = (lang = 'ru') => {
    const env = createFakeDom({ lang });
    env.window.sessionStorage = {
      getItem: (k) => {
        if (getItemThrows) throw new Error('SecurityError: temporarily unreadable');
        return sharedStorage.has(k) ? sharedStorage.get(k) : null;
      },
      setItem: (k, v) => sharedStorage.set(k, String(v)),
      removeItem: (k) => sharedStorage.delete(k),
    };
    return env;
  };
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const bootIntoEnv = (env, callTool) => {
    env.window.openai = { callTool };
    const context = vm.createContext({
      window: env.window,
      document: env.document,
      URL,
      Map,
      Set,
      Promise,
      Error,
      Number,
      Boolean,
      String,
      Object,
      Array,
      JSON,
      Date,
      Math,
      crypto: globalThis.crypto,
      setTimeout,
      clearTimeout,
    });
    vm.runInContext(source, context);
    return {
      ...env,
      update: env.window.__SHD_WIDGET_ACTIONS_UPDATE__,
      getState: env.window.__SHD_WIDGET_ACTIONS_STATE__,
    };
  };

  const widgetPayload = {
    data: [{ id: 42, title: 'Task 42', updated_at: '2026-12-13T09:00:00Z' }],
    meta: {
      widget: {
        id: 'tasks',
        actions: [
          {
            id: 'update-task',
            tool: 'shd_update_task',
            label: { ru: 'Обновить задачу', en: 'Update task' },
            idempotencyKey: true,
            receiptTool: 'shd_lookup_task_receipt',
            fields: [
              { name: 'task_id', label: { ru: 'Задача' }, type: 'number', required: true, default: 42 },
              { name: 'expected_updated_at', label: { ru: 'Версия' }, type: 'text', default: '2026-12-13T09:00:00Z' },
              { name: 'title', label: { ru: 'Название' }, type: 'text', required: true },
            ],
          },
          {
            id: 'other-action',
            tool: 'shd_other_action',
            label: { ru: 'Другое действие' },
            idempotencyKey: true,
            fields: [{ name: 'note', label: { ru: 'Заметка' }, type: 'text' }],
          },
        ],
      },
    },
  };

  // 1. Send command A, interrupt before owner reply (remains in_flight in sessionStorage)
  const calls1 = [];
  const app1 = bootIntoEnv(makeFlakyEnv('ru'), (name, args) => {
    calls1.push({ name, args });
    return new Promise(() => {});
  });
  app1.update(widgetPayload);
  const sel1 = app1.main.querySelector('.shd-widget-actions-select');
  sel1.value = 'update-task';
  sel1.dispatchEvent('change');
  const title1 = app1.main.querySelector('input[name="title"]');
  title1.value = 'Renamed task A';
  title1.dispatchEvent('input');
  app1.main.querySelector('.shd-widget-actions-form').dispatchEvent({ type: 'submit', preventDefault() {} });
  await flushMicrotasks();

  assert.equal(calls1.length, 1);
  const keyA = calls1[0].args.idempotency_key;
  assert.equal(JSON.parse(sharedStorage.get('shd-widget-intent:tasks:update-task')).outcome, 'in_flight');

  // 2. Reload while storage read throws
  getItemThrows = true;
  const calls2 = [];
  const app2 = bootIntoEnv(makeFlakyEnv('ru'), async (name, args) => {
    calls2.push({ name, args });
    if (name === 'shd_lookup_task_receipt') {
      return { structuredContent: { found: false } };
    }
    return {
      structuredContent: {
        ok: true,
        owner_receipt: { owner_module: 'tasks', entity_id: 42, version: '2026-12-13T09:05:00Z', idempotency_key: args.idempotency_key },
      },
    };
  });
  app2.update(widgetPayload);
  const sel2 = app2.main.querySelector('.shd-widget-actions-select');
  sel2.value = 'update-task';
  sel2.dispatchEvent('change');

  const checkBtn = app2.main.querySelector('.shd-widget-actions-check-storage');
  const retryBtn = app2.main.querySelector('.shd-widget-actions-retry');
  const lookupBtn = app2.main.querySelector('.shd-widget-actions-lookup');
  const submitBtn = app2.main.querySelector('.shd-widget-actions-submit');
  assert.equal(checkBtn.hidden, false);
  assert.equal(checkBtn.textContent, 'Проверить хранилище');
  assert.equal(retryBtn.hidden, true);
  assert.equal(lookupBtn.hidden, true);
  assert.equal(submitBtn.hidden, true);

  // 3. Restore storage access and click "Проверить хранилище" -> MUST be read-only (ZERO tools/call!)
  getItemThrows = false;
  checkBtn.click();
  await flushMicrotasks();

  assert.equal(calls2.length, 0, 'S.05: Check storage button MUST NOT invoke tools/call');
  assert.equal(app2.getState().recoveryReadError, null);
  assert.equal(app2.getState().intent?.outcome, 'uncertain');
  assert.equal(app2.getState().intent?.idempotencyKey, keyA);
  assert.equal(checkBtn.hidden, true, 'Check storage hides once storage is readable');
  assert.equal(submitBtn.hidden, true, 'Normal submit remains hidden while uncertain');
  assert.equal(lookupBtn.hidden, false, 'Find result must be available after storage check');
  assert.equal(retryBtn.hidden, false, 'Explicit Retry must be available after storage check');
  assert.equal(retryBtn.textContent, 'Повторить');

  // Receipt panel must display object (42), version (2026-12-13T09:00:00Z), and key (keyA)
  const receiptText = app2.main.querySelector('.shd-widget-actions-receipt').textContent;
  assert.match(receiptText, /Объект: 42/);
  assert.match(receiptText, /Версия: 2026-12-13T09:00:00Z/);
  assert.match(receiptText, new RegExp(keyA));

  // 4. Switch to another action and return -> still read-only, ZERO tools/call!
  sel2.value = 'other-action';
  sel2.dispatchEvent('change');
  sel2.value = 'update-task';
  sel2.dispatchEvent('change');
  await flushMicrotasks();
  assert.equal(calls2.length, 0, 'S.05: returning to action MUST NOT invoke tools/call');
  assert.equal(app2.getState().intent?.outcome, 'uncertain');
  assert.equal(app2.getState().intent?.idempotencyKey, keyA);

  // 5. Explicit "Найти результат" invokes read-only receiptTool; explicit "Повторить" invokes write tool with exact keyA
  lookupBtn.click();
  await flushMicrotasks();
  assert.equal(calls2.length, 1);
  assert.equal(calls2[0].name, 'shd_lookup_task_receipt');
  assert.equal(calls2[0].args.idempotency_key, keyA);
  assert.equal(app2.getState().intent?.outcome, 'uncertain');

  retryBtn.click();
  await flushMicrotasks();
  assert.equal(calls2.length, 2);
  assert.equal(calls2[1].name, 'shd_update_task');
  assert.equal(calls2[1].args.idempotency_key, keyA);
  assert.equal(calls2[1].args.title, 'Renamed task A');
  assert.equal(app2.getState().intent?.outcome, 'succeeded');
});
