import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import vm from 'node:vm';

function createFakeDom({ lang = 'en', referrer = 'https://dev-pm.shd.guru/projects' } = {}) {
  const docListeners = new Map();
  const winListeners = new Map();

  class FakeElement {
    constructor(tagName) {
      this.tagName = String(tagName || 'div').toUpperCase();
      this.children = [];
      this.parentNode = null;
      this.className = '';
      this.textContent = '';
      this.innerHTML = '';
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
      this.classList = {
        add: (...cls) => {
          const set = new Set(this.className.split(/\s+/).filter(Boolean));
          for (const c of cls) set.add(c);
          this.className = Array.from(set).join(' ');
        },
        remove: (...cls) => {
          const set = new Set(this.className.split(/\s+/).filter(Boolean));
          for (const c of cls) set.delete(c);
          this.className = Array.from(set).join(' ');
        },
        toggle: (c, force) => {
          const set = new Set(this.className.split(/\s+/).filter(Boolean));
          const has = set.has(c);
          const next = force === undefined ? !has : Boolean(force);
          if (next) set.add(c); else set.delete(c);
          this.className = Array.from(set).join(' ');
          return next;
        },
        contains: (c) => this.className.split(/\s+/).includes(c),
      };
    }
    setAttribute(name, value) {
      this.attributes.set(name, String(value));
      if (name === 'name') this.name = String(value);
      if (name === 'id') this.id = String(value);
      if (name.startsWith('data-')) {
        const camel = name.slice(5).replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
        this.dataset[camel] = String(value);
      }
    }
    getAttribute(name) {
      if (name === 'name' && this.name) return this.name;
      if (name === 'id' && this.id) return this.id;
      return this.attributes.has(name) ? this.attributes.get(name) : null;
    }
    removeAttribute(name) {
      this.attributes.delete(name);
    }
    append(...nodes) {
      for (const node of nodes) {
        if (node === null || node === undefined) continue;
        if (typeof node === 'object') {
          node.parentNode = this;
          this.children.push(node);
        } else {
          this.textContent += String(node);
        }
      }
    }
    appendChild(node) {
      this.append(node);
      return node;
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
      const ev = typeof event === 'string' ? { type: event, preventDefault() {}, stopPropagation() {} } : event;
      ev.target = ev.target || this;
      ev.preventDefault = ev.preventDefault || (() => {});
      ev.stopPropagation = ev.stopPropagation || (() => {});
      // Capture phase on document
      for (const fn of docListeners.get(`${ev.type}:capture`) || []) fn(ev);
      for (const fn of this.listeners.get(ev.type) || []) fn(ev);
      // Bubble phase on document
      for (const fn of docListeners.get(ev.type) || []) fn(ev);
    }
    click() {
      this.dispatchEvent({ type: 'click', preventDefault() {}, stopPropagation() {} });
    }
    contains(node) {
      let cur = node;
      while (cur) {
        if (cur === this) return true;
        cur = cur.parentNode;
      }
      return false;
    }
    closest(selector) {
      const parts = selector.split(',').map((s) => s.trim()).filter(Boolean);
      let cur = this;
      while (cur) {
        if (parts.some((p) => matchesSelector(cur, p))) return cur;
        cur = cur.parentNode;
      }
      return null;
    }
    querySelectorAll(selector) {
      const parts = selector.split(',').map((s) => s.trim()).filter(Boolean);
      const results = [];
      const walk = (el) => {
        for (const child of el.children) {
          if (parts.some((p) => matchesSelector(child, p))) results.push(child);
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
    if (selector === '[data-i18n]') return el.attributes.has('data-i18n');
    if (selector === '[data-shd-record-id]') return el.attributes.has('data-shd-record-id');
    if (selector.startsWith('#')) return el.id === selector.slice(1);
    if (selector.startsWith('.')) {
      return el.className.split(/\s+/).includes(selector.slice(1));
    }
    const attrM = selector.match(/^\[([a-z0-9_-]+)\]$/i);
    if (attrM) return el.attributes.has(attrM[1]);
    const m = selector.match(/^([a-z]+)\[name="([^"]+)"\]$/i);
    if (m) {
      return el.tagName === m[1].toUpperCase() && el.name === m[2];
    }
    return el.tagName === selector.toUpperCase();
  }

  const body = new FakeElement('body');
  const main = new FakeElement('main');
  body.append(main);
  const byId = new Map();

  function addEl(tag, id, parent = main) {
    const el = new FakeElement(tag);
    if (id) {
      el.id = id;
      byId.set(id, el);
    }
    parent.append(el);
    return el;
  }

  const storage = new Map();

  const document = {
    referrer,
    documentElement: { lang },
    body,
    createElement: (tag) => new FakeElement(tag),
    querySelector: (sel) => (sel === 'main' ? main : body.querySelector(sel)),
    querySelectorAll: (sel) => body.querySelectorAll(sel),
    getElementById: (id) => byId.get(id) || body.querySelector(`#${id}`),
    addEventListener: (type, fn, opts) => {
      const key = opts === true || (opts && opts.capture) ? `${type}:capture` : type;
      if (!docListeners.has(key)) docListeners.set(key, []);
      docListeners.get(key).push(fn);
    },
  };

  const windowObj = {
    document,
    parent: { postMessage() {} },
    navigator: { language: lang },
    setTimeout,
    clearTimeout,
    __SHD_WIDGET_TIMEOUT_MS__: 50,
    sessionStorage: {
      getItem: (k) => (storage.has(k) ? storage.get(k) : null),
      setItem: (k, v) => storage.set(k, String(v)),
      removeItem: (k) => storage.delete(k),
      _raw: storage,
    },
    addEventListener: (type, fn) => {
      if (!winListeners.has(type)) winListeners.set(type, []);
      winListeners.get(type).push(fn);
    },
    dispatchEvent: (ev) => {
      const list = winListeners.get(ev.type) || [];
      for (const fn of list) fn(ev);
    },
    CustomEvent: class CustomEvent {
      constructor(type, init = {}) {
        this.type = type;
        this.detail = init.detail;
      }
    },
  };
  windowObj.window = windowObj;

  return { window: windowObj, document, body, main, addEl, byId, storage };
}

async function flushMicrotasks() {
  for (let i = 0; i < 12; i += 1) {
    await Promise.resolve();
  }
}

async function bootActiveProjects({ callTool, toolOutput, lang = 'en' }) {
  const html = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/active-projects/source.html', import.meta.url),
    'utf8',
  );
  const scripts = [...html.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/gi)].map((m) => m[1]);
  assert.ok(scripts.length >= 1, 'expected inline script in active-projects/source.html');
  const scriptSrc = scripts.find((s) => s.includes('shd_list_projects')) || scripts[scripts.length - 1];

  const env = createFakeDom({ lang });
  const ids = [
    ['h1', 'title'], ['p', 'subtitle'], ['div', 'summary'], ['input', 'search'],
    ['select', 'project-filter'], ['button', 'refresh'], ['div', 'rows'],
    ['div', 'empty'], ['div', 'error'], ['nav', 'pagination'], ['span', 'page-info'],
    ['button', 'page-prev'], ['button', 'page-next'], ['section', 'details'],
    ['h2', 'details-title'], ['span', 'details-code'], ['button', 'close-details'],
    ['div', 'details-grid'], ['div', 'details-loading'],
  ];
  const tbl = env.addEl('div'); tbl.className = 'table';
  for (const [tag, id] of ids) env.addEl(tag, id);
  env.byId.get('project-filter').value = 'active';
  env.byId.get('details').hidden = true;
  env.byId.get('pagination').hidden = true;

  const dispatchedEvents = [];
  const origDispatch = env.window.dispatchEvent;
  env.window.dispatchEvent = (ev) => {
    dispatchedEvents.push(ev);
    return origDispatch(ev);
  };

  env.window.openai = { callTool, toolOutput };

  const context = vm.createContext({
    window: env.window,
    document: env.document,
    navigator: env.window.navigator,
    CustomEvent: env.window.CustomEvent,
    URL, Map, Set, Promise, Error, Number, Boolean, String, Object, Array, JSON, Date, Math,
    crypto: globalThis.crypto,
    setTimeout, clearTimeout,
  });
  vm.runInContext(scriptSrc, context);
  await flushMicrotasks();
  return { ...env, dispatchedEvents };
}

async function bootWriteActions({ callTool, lang = 'en', initialStorage = null }) {
  const source = await readFile(
    new URL('../plugins/shd-mcp-plugin/widgets/_shared/write-actions.js', import.meta.url),
    'utf8',
  );
  const env = createFakeDom({ lang });
  if (initialStorage) {
    for (const [k, v] of initialStorage.entries()) env.storage.set(k, v);
  }
  env.addEl('button', 'refresh', env.body);
  env.window.openai = { callTool };
  const context = vm.createContext({
    window: env.window,
    document: env.document,
    URL, Map, Set, Promise, Error, Number, Boolean, String, Object, Array, JSON, Date, Math,
    crypto: globalThis.crypto,
    setTimeout, clearTimeout,
  });
  vm.runInContext(source, context);
  return {
    ...env,
    update: env.window.__SHD_WIDGET_ACTIONS_UPDATE__,
    getState: env.window.__SHD_WIDGET_ACTIONS_STATE__,
  };
}

test('K01/K19 active-projects: paginates beyond 100, preserves q/archived/offset on refresh, keeps page 1 on error, dispatches data.projects', async () => {
  const calls = [];
  let failNext = false;
  const pageItems = (offset, count, prefix = 'Project') =>
    Array.from({ length: count }, (_, idx) => ({
      code: `PRJ-${offset + idx + 1}`,
      name: `${prefix} ${offset + idx + 1}`,
      stage: 'active',
      progress: 40,
    }));

  const app = await bootActiveProjects({
    lang: 'en',
    toolOutput: {
      data: {
        projects: pageItems(0, 100),
        total: 201,
        limit: 100,
        offset: 0,
      },
    },
    callTool: async (name, args) => {
      calls.push({ name, args });
      if (failNext) {
        failNext = false;
        throw new Error('Upstream unavailable');
      }
      const off = Number(args.offset || 0);
      const count = off >= 200 ? 1 : 100;
      const prefix = args.q ? `${args.q} Project` : 'Project';
      return {
        structuredContent: {
          data: {
            projects: pageItems(off, count, prefix),
            total: 201,
            limit: Number(args.limit || 100),
            offset: off,
          },
        },
      };
    },
  });

  assert.equal(app.byId.get('rows').children.length, 100);
  assert.equal(app.byId.get('pagination').hidden, false);
  assert.equal(app.byId.get('page-prev').disabled, true);
  assert.equal(app.byId.get('page-next').disabled, false);
  assert.match(app.byId.get('page-info').textContent, /1–100 of 201/);
  const summaryText = app.byId.get('summary').children.map((c) => c.textContent).join(' ');
  assert.match(summaryText, /do not create a duplicate/i);

  const widgetEvents = app.dispatchedEvents.filter((e) => e.type === 'shd-widget-data');
  assert.ok(widgetEvents.length >= 1);
  assert.equal(widgetEvents[widgetEvents.length - 1].detail.data.projects.length, 100);

  // Next page -> offset 100
  app.byId.get('page-next').click();
  await flushMicrotasks();
  assert.equal(calls.length, 1);
  assert.equal(calls[0].name, 'shd_list_projects');
  assert.deepEqual(JSON.parse(JSON.stringify(calls[0].args)), { limit: 100, offset: 100, archived: false });
  assert.match(app.byId.get('page-info').textContent, /101–200 of 201/);

  // Next page -> offset 200 (201st project)
  app.byId.get('page-next').click();
  await flushMicrotasks();
  assert.equal(calls[1].args.offset, 200);
  assert.equal(app.byId.get('rows').children.length, 1);
  assert.equal(app.byId.get('page-next').disabled, true);
  assert.equal(app.byId.get('page-prev').disabled, false);

  // Archived filter resets offset to 0
  app.byId.get('project-filter').value = 'archived';
  app.byId.get('project-filter').dispatchEvent({ type: 'change' });
  await flushMicrotasks();
  assert.equal(calls[2].args.archived, true);
  assert.equal(calls[2].args.offset, 0);

  // Search query + Enter resets offset to 0 and sends q + archived
  app.byId.get('search').value = 'Villa';
  app.byId.get('search').dispatchEvent({ type: 'input' });
  app.byId.get('search').dispatchEvent({ type: 'keydown', key: 'Enter' });
  await flushMicrotasks();
  assert.equal(calls[3].args.q, 'Villa');
  assert.equal(calls[3].args.archived, true);
  assert.equal(calls[3].args.offset, 0);

  // Move to page 2 with q='Villa' and archived=true, then click Refresh -> preserves q, archived, limit, offset
  app.byId.get('page-next').click();
  await flushMicrotasks();
  assert.deepEqual(JSON.parse(JSON.stringify(calls[4].args)), { limit: 100, offset: 100, archived: true, q: 'Villa' });

  app.byId.get('refresh').click();
  await flushMicrotasks();
  assert.deepEqual(JSON.parse(JSON.stringify(calls[5].args)), { limit: 100, offset: 100, archived: true, q: 'Villa' });

  // Error on Next page keeps current page rows intact and displays error banner
  failNext = true;
  app.byId.get('page-next').click();
  await flushMicrotasks();
  assert.equal(app.byId.get('rows').children.length, 100);
  assert.equal(app.byId.get('error').hidden, false);
  assert.match(app.byId.get('error').textContent, /Upstream unavailable/);
});

test('K01/M3/M4/M8 write-actions: data.projects parsing, exact record-id targeting, no retry without idempotencyKey, com.shd.error, async 202 accepted, redaction, row switch detach', async () => {
  const calls = [];
  let responder = async () => ({});
  const app = await bootWriteActions({
    lang: 'en',
    callTool: async (name, args) => {
      calls.push({ name, args });
      return responder(name, args);
    },
  });

  // Render rows: two with exact data-shd-record-id, one with ONLY title (must NOT match write target!)
  const list = app.document.createElement('div');
  const row1 = app.document.createElement('button');
  row1.className = 'project-row';
  row1.setAttribute('data-shd-record-id', 'PRJ-101');
  const rowFake = app.document.createElement('button');
  rowFake.className = 'project-row';
  rowFake.setAttribute('title', 'Project 101');
  rowFake.setAttribute('aria-label', 'Project 101');
  const row2 = app.document.createElement('button');
  row2.className = 'project-row';
  row2.setAttribute('data-shd-record-id', 'PRJ-102');
  list.append(row1, rowFake, row2);
  app.main.append(list);

  app.update({
    meta: {
      organization_id: 42,
      widget: {
        id: 'active-projects',
        actions: [
          {
            id: 'update_project',
            label: { en: 'Update project', ru: 'Обновить проект' },
            tool: 'shd_project_update',
            targets: [{ name: 'code', path: 'code' }],
            fields: [
              { name: 'api_secret', label: { en: 'Secret' }, type: 'text', required: false },
            ],
            // Deliberately NO idempotencyKey -> retry must be disabled!
          },
          {
            id: 'run_async_op',
            label: { en: 'Run async op', ru: 'Асинхронная операция' },
            tool: 'shd_agents_execute',
            idempotencyKey: true,
            targets: [{ name: 'code', path: 'code' }],
            fields: [{ name: 'note', label: { en: 'Note' }, type: 'text', default: 'restart' }],
          },
        ],
      },
    },
    data: {
      projects: [
        { code: 'PRJ-101', name: 'Project 101' },
        { code: 'PRJ-102', name: 'Project 102' },
      ],
    },
  });

  // Unified data.projects parsing populated state.records
  assert.equal(app.getState().records.length, 2);

  // Clicking title-only row MUST NOT select a write target
  rowFake.click();
  assert.equal(app.getState().selected, null);

  // Clicking real data-shd-record-id row selects PRJ-101
  row1.click();
  assert.equal(app.getState().selected.code, 'PRJ-101');

  // Open non-idempotent action on PRJ-101 via selector
  const select = app.main.querySelector('.shd-widget-actions-select');
  assert.ok(select);
  select.value = 'update_project';
  select.dispatchEvent('change');

  // Cancel button must be labeled "Close form"
  const cancelBtn = app.main.querySelectorAll('button').find((b) => b.textContent === 'Close form');
  assert.ok(cancelBtn, 'cancel button must be labeled "Close form"');

  // Fill secret field & submit returning empty {} -> classified as uncertain (NOT succeeded!)
  const secretInput = app.main.querySelector('input[name="api_secret"]');
  assert.ok(secretInput);
  secretInput.value = 'super-top-secret-999';
  secretInput.dispatchEvent('input');

  responder = async () => ({ structuredContent: {} });
  app.main.querySelector('form').dispatchEvent('submit');
  await flushMicrotasks();
  assert.equal(app.getState().intent.outcome, 'uncertain');

  // Sensitive field MUST be redacted in sessionStorage
  for (const [, val] of app.storage.entries()) {
    assert.ok(!val.includes('super-top-secret-999'), 'sensitive field leaked into sessionStorage');
  }

  // Retry button MUST be hidden/disabled when action has no idempotencyKey
  const retryBtn = app.main.querySelectorAll('button').find((b) => b.textContent === 'Retry');
  assert.ok(!retryBtn || retryBtn.hidden || retryBtn.disabled, 'Retry must not be enabled without idempotencyKey');

  // Clicking a different row (PRJ-102) detaches PRJ-101 intent!
  row2.click();
  assert.equal(app.getState().selected.code, 'PRJ-102');
  assert.equal(app.getState().intent, null);

  // Open idempotent async action on PRJ-102
  select.value = 'run_async_op';
  select.dispatchEvent('change');

  // M8: Async admission (status: 'admitted', execution_started: false) -> MUST be accepted (NOT succeeded)
  responder = async (_name, args) => ({
    structuredContent: {
      status: 'admitted',
      execution_started: false,
      operation_id: 'op-async-77',
      idempotency_key: args.idempotency_key,
    },
  });
  app.main.querySelector('form').dispatchEvent('submit');
  await flushMicrotasks();
  assert.equal(app.getState().intent.outcome, 'accepted');

  // M4: _meta["com.shd.error"] triggers conflict outcome even without top-level isError
  select.value = 'run_async_op';
  select.dispatchEvent('change');
  responder = async () => ({
    _meta: {
      'com.shd.error': {
        code: 'conflict',
        message: 'Revision mismatch',
      },
    },
    structuredContent: { ok: false },
  });
  app.main.querySelector('form').dispatchEvent('submit');
  await flushMicrotasks();
  assert.equal(app.getState().intent.outcome, 'conflict');
});


test('K01/M4 write-actions: redacted sensitive args disable blind Retry after sessionStorage restore while keeping lookup & new-intent + actor_id storage isolation', async () => {
  const calls = [];
  const widgetPayload = {
    meta: {
      widget: {
        id: 'active-projects',
        organization_id: 42,
        actor_id: 707,
        actions: [
          {
            id: 'rotate_token',
            label: { en: 'Rotate token' },
            tool: 'shd_secret_rotate',
            idempotencyKey: true,
            targets: [{ name: 'code', source: 'project_code' }],
            fields: [
              { name: 'note', label: { en: 'Note' }, type: 'text', default: 'rot-1' },
              { name: 'api_secret', label: { en: 'API Secret' }, type: 'text', required: true },
            ],
          },
        ],
      },
    },
    data: {
      projects: [
        { project_code: 'PRJ-CODE-1', key: 'KEY-IGNORED', name: 'Alpha' },
      ],
    },
  };

  // First mount: submit idempotent action with sensitive field -> uncertain outcome
  const app1 = await bootWriteActions({
    lang: 'en',
    callTool: async (name, args) => {
      calls.push({ name, args });
      return { structuredContent: {} };
    },
  });
  const row1 = app1.document.createElement('button');
  row1.className = 'project-row';
  row1.setAttribute('data-shd-record-id', 'PRJ-CODE-1');
  app1.main.append(row1);
  app1.update(widgetPayload);
  row1.click();
  assert.equal(app1.getState().selected.project_code, 'PRJ-CODE-1');

  const select1 = app1.main.querySelector('.shd-widget-actions-select');
  select1.value = 'rotate_token';
  select1.dispatchEvent('change');

  const secretInput = app1.main.querySelector('input[name="api_secret"]');
  secretInput.value = 'top-secret-value-xyz';
  secretInput.dispatchEvent('input');

  app1.main.querySelector('form').dispatchEvent('submit');
  await flushMicrotasks();
  assert.equal(app1.getState().intent.outcome, 'uncertain');

  // Verify storage key includes org + actor and persisted intent has argsRedacted: true without secret
  const keys = [...app1.storage.keys()];
  assert.equal(keys.length, 1);
  assert.match(keys[0], /:org=42:actor=707$/);
  const persisted = JSON.parse(app1.storage.get(keys[0]));
  assert.equal(persisted.argsRedacted, true);
  assert.equal(persisted.args.api_secret, undefined);
  assert.ok(!app1.storage.get(keys[0]).includes('top-secret-value-xyz'));

  // Second mount (reload from sessionStorage): Retry MUST be hidden and blocked, Lookup & New action remain visible
  const reloadCalls = [];
  const app2 = await bootWriteActions({
    lang: 'en',
    initialStorage: app1.storage,
    callTool: async (name, args) => {
      reloadCalls.push({ name, args });
      return { structuredContent: { ok: true } };
    },
  });
  const row2 = app2.document.createElement('button');
  row2.className = 'project-row';
  row2.setAttribute('data-shd-record-id', 'PRJ-CODE-1');
  app2.main.append(row2);
  app2.update(widgetPayload);
  row2.click();

  const select2 = app2.main.querySelector('.shd-widget-actions-select');
  select2.value = 'rotate_token';
  select2.dispatchEvent('change');

  assert.equal(app2.getState().intent.outcome, 'uncertain');
  assert.equal(app2.getState().intent.argsRedacted, true);

  const buttons = app2.main.querySelectorAll('button');
  const retryBtn = buttons.find((b) => b.textContent === 'Retry');
  const lookupBtn = buttons.find((b) => /find result|check result/i.test(b.textContent));
  const newBtn = buttons.find((b) => /new intent|new action|start new/i.test(b.textContent));
  assert.ok(retryBtn && retryBtn.hidden === true, 'Retry button must be hidden when argsRedacted === true');
  assert.ok(lookupBtn && lookupBtn.hidden === false, 'Check result (lookup) must remain visible');
  assert.ok(newBtn && newBtn.hidden === false, 'Start new action must remain visible');

  // Even clicking retry directly must not invoke tools/call with redacted args
  retryBtn.click();
  await flushMicrotasks();
  assert.equal(reloadCalls.length, 0, 'blind Retry must not call tool when argsRedacted === true');
});

test('K01 active-projects: resets searchDirty after Enter refresh so new server q updates search input, and prefers project_code over key in data-shd-record-id', async () => {
  const app = await bootActiveProjects({
    lang: 'en',
    toolOutput: {
      data: {
        projects: [
          { project_code: 'PRJ-CODE-1', key: 'LEGACY-KEY', name: 'Villa Alpha' },
        ],
        total: 1,
        limit: 100,
        offset: 0,
        q: '',
      },
    },
    callTool: async (_name, args) => ({
      structuredContent: {
        data: {
          projects: [
            { project_code: 'PRJ-CODE-1', key: 'LEGACY-KEY', name: 'Villa Alpha' },
          ],
          total: 1,
          limit: 100,
          offset: 0,
          q: args.q || '',
        },
      },
    }),
  });

  // Verify unified record ID order: project_code before key
  const firstRow = app.byId.get('rows').children[0];
  assert.equal(firstRow.dataset.shdRecordId, 'PRJ-CODE-1');

  // User types query and presses Enter -> searchDirty resets after refresh
  app.byId.get('search').value = 'Villa';
  app.byId.get('search').dispatchEvent({ type: 'input' });
  app.byId.get('search').dispatchEvent({ type: 'keydown', key: 'Enter' });
  await flushMicrotasks();
  assert.equal(app.byId.get('search').value, 'Villa');

  // Subsequent ui/notifications/tool-result with new server q updates #search.value
  app.window.dispatchEvent({
    type: 'message',
    source: app.window.parent,
    origin: 'https://dev-pm.shd.guru',
    data: {
      jsonrpc: '2.0',
      method: 'ui/notifications/tool-result',
      params: {
        structuredContent: {
          data: {
            projects: [
              { project_code: 'PRJ-CODE-2', name: 'Penthouse Beta' },
            ],
            total: 1,
            limit: 100,
            offset: 0,
            q: 'Penthouse',
          },
        },
      },
    },
  });
  await flushMicrotasks();
  assert.equal(app.byId.get('search').value, 'Penthouse');
});
