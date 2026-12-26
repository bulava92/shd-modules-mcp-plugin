(function () {
  'use strict';

  if (window.__SHD_WIDGET_WRITE_ACTIONS__) return;
  window.__SHD_WIDGET_WRITE_ACTIONS__ = true;

  var trustedParentOrigins = ['https://dev-pm.shd.guru', 'https://pm.shd.guru'];
  function resolveTrustedParentOrigin() {
    try {
      var origin = new URL(document.referrer).origin;
      return trustedParentOrigins.indexOf(origin) !== -1 ? origin : '';
    } catch (error) {
      return '';
    }
  }
  var parentOrigin = resolveTrustedParentOrigin();
  function isTrustedParentMessage(event) {
    return event.source === window.parent && trustedParentOrigins.indexOf(event.origin) !== -1 && event.origin === parentOrigin;
  }

  var copy = {
    ru: {
      actions: 'Действия',
      chooseAction: 'Выберите действие',
      selectRecord: 'Сначала выберите запись.',
      submit: 'Сохранить',
      cancel: 'Закрыть форму',
      retry: 'Повторить',
      findResult: 'Найти результат',
      createAnother: 'Создать ещё',
      newIntent: 'Новое намерение',
      confirm: 'Подтверждаю действие',
      warning: 'Проверьте данные перед записью.',
      destructive: 'Операция может изменить или удалить данные.',
      required: 'Заполните обязательное поле.',
      invalidJson: 'Введите корректный JSON.',
      success: 'Изменения сохранены.',
      failure: 'Не удалось сохранить изменения.',
      loading: 'Сохраняю…',
      checkingResult: 'Проверяю результат у владельца…',
      noActions: 'Для этого виджета нет доступных действий.',
      refreshed: 'Список обновлён.',
      fieldValue: 'Значение',
      uncertainOutcome: 'Исход операции не подтверждён (обрыв или таймаут). Ключ намерения сохранён — проверьте результат или повторите с тем же ключом.',
      uncertainInputChanged: 'Есть незавершённое намерение с прежним ключом. Повторите его, найдите результат или явно начните новое намерение.',
      conflictOutcome: 'Конфликт данных или версии. Черновик сохранён — обновите запись и проверьте изменения.',
      deniedOutcome: 'Операция отклонена: недостаточно прав или доступ изменён.',
      validationOutcome: 'Проверьте заполнение полей — команда не выполнена.',
      resultFound: 'Подтверждённый результат найден по исходному ключу.',
      resultNotFound: 'Подтверждённая квитанция пока не найдена. Вы можете безопасно повторить с тем же ключом.',
      resultCheckRefreshed: 'Список обновлён. Проверьте, появилась ли запись, перед повтором с тем же ключом.',
      receiptOwner: 'Владелец',
      receiptResultId: 'Объект',
      receiptVersion: 'Версия',
      receiptKey: 'Ключ',
      receiptDeliveries: 'Доставки',
      requestTimeout: 'Превышено время ожидания ответа.',
      storageUnavailable: 'Не удалось сохранить ключ намерения в хранилище вкладки. Освободите sessionStorage и повторите отправку.',
      storageReadUnavailable: 'Не удалось проверить сохранённое намерение в хранилище вкладки. Повторите проверку после восстановления доступа или явно начните новое намерение.',
      retryRecovery: 'Проверить хранилище',
      acceptedPending: 'Операция принята в работу и ожидает завершения. Не отправляйте повторно — проверьте статус по ID.',
      partialOutcome: 'Операция выполнена частично. Проверьте детали результата.',
      unconfirmedSuccess: 'Ответ сервера не содержит подтверждения результата (ID или квитанции). Проверьте результат у владельца.',
      targetMismatch: 'Ответ сервера относится к другой цели. Сверьте данные перед повторной отправкой.',
    },
    en: {
      actions: 'Actions',
      chooseAction: 'Choose an action',
      selectRecord: 'Select a record first.',
      submit: 'Save',
      cancel: 'Close form',
      retry: 'Retry',
      findResult: 'Find result',
      createAnother: 'Create another',
      newIntent: 'New intent',
      confirm: 'I confirm this action',
      warning: 'Review the values before writing.',
      destructive: 'This operation may change or remove data.',
      required: 'Fill in the required field.',
      invalidJson: 'Enter valid JSON.',
      success: 'Changes saved.',
      failure: 'Could not save changes.',
      loading: 'Saving…',
      checkingResult: 'Checking owner receipt…',
      noActions: 'No actions are available for this widget.',
      refreshed: 'List refreshed.',
      fieldValue: 'Value',
      uncertainOutcome: 'Outcome is uncertain (disconnect or timeout). The intent key is preserved — find the result or retry with the same key.',
      uncertainInputChanged: 'An uncertain intent with the previous key is still open. Retry it, find its result, or explicitly start a new intent.',
      conflictOutcome: 'Version or domain conflict. Your draft is preserved — refresh the record and review changes.',
      deniedOutcome: 'Action denied: permission refused or access changed.',
      validationOutcome: 'Validation failed — no mutation was applied.',
      resultFound: 'Confirmed result recovered for the original intent key.',
      resultNotFound: 'No confirmed receipt found yet. You can safely retry with the same key.',
      resultCheckRefreshed: 'List refreshed. Verify whether the change was applied before retrying with the same key.',
      receiptOwner: 'Owner',
      receiptResultId: 'Result',
      receiptVersion: 'Version',
      receiptKey: 'Key',
      receiptDeliveries: 'Deliveries',
      requestTimeout: 'Request timed out.',
      storageUnavailable: 'Could not persist the intent key in tab storage. Free up sessionStorage and try again.',
      storageReadUnavailable: 'Could not read saved intent state from tab storage. Retry recovery once storage is readable or explicitly start a new intent.',
      retryRecovery: 'Retry recovery',
      acceptedPending: 'Operation accepted and pending completion. Do not resubmit — check status by ID.',
      partialOutcome: 'Operation completed partially. Review result details.',
      unconfirmedSuccess: 'Server response did not include a verifiable result (ID or receipt). Verify owner state before retrying.',
      targetMismatch: 'Server response refers to a different target. Verify state before retrying.',
    },
  };

  var VERSION_KEYS = [
    'expected_updated_at',
    'updated_at',
    'expected_revision',
    'expected_timer_revision',
    'expected_version_id',
    'base_version',
    'expected_version',
    'version',
  ];

  var state = {
    widget: {},
    records: [],
    selected: null,
    action: null,
    inputs: {},
    intent: null,
    recoveryReadError: null,
    status: { message: '', kind: '' },
    busy: false,
    lang: String(document.documentElement.lang || 'ru').toLowerCase().indexOf('ru') === 0 ? 'ru' : 'en',
  };
  var pending = new Map();
  var intentsByAction = new Map();
  var recoveryErrorsByAction = new Map();
  var abandonedRecoveryByAction = new Map();
  var activeInFlight = new Map();
  var nextRequestId = 1;
  var elements = {};

  function hasActiveInFlightRequest(actionId) {
    return Boolean(actionId && activeInFlight.has(actionId));
  }

  function t(key) {
    return (copy[state.lang] && copy[state.lang][key]) || copy.en[key] || key;
  }

  function object(value) {
    return Boolean(value && typeof value === 'object' && !Array.isArray(value));
  }

  function cloneValue(value) {
    if (value === undefined || value === null || typeof value !== 'object') return value;
    try {
      return JSON.parse(JSON.stringify(value));
    } catch (error) {
      return value;
    }
  }

  function canonicalValue(value) {
    if (Array.isArray(value)) return value.map(canonicalValue);
    if (!object(value)) return value;
    var out = {};
    Object.keys(value).sort().forEach(function (key) {
      if (value[key] !== undefined) out[key] = canonicalValue(value[key]);
    });
    return out;
  }

  function shortNonSecretTag(str) {
    var h = 2166136261;
    for (var i = 0; i < str.length; i += 1) {
      h ^= str.charCodeAt(i);
      h = Math.imul(h, 16777619);
    }
    return '#redacted:' + str.length + ':' + ((h >>> 0).toString(16));
  }

  function fingerprintArgs(args, keyName) {
    var copyArgs = {};
    Object.keys(args || {}).forEach(function (key) {
      if (key === keyName) return;
      if (args[key] === undefined) return;
      copyArgs[key] = isSensitiveFieldName(key) ? shortNonSecretTag(String(args[key])) : args[key];
    });
    return JSON.stringify(canonicalValue(copyArgs));
  }

  function createIntentKey() {
    if (typeof crypto !== 'undefined' && crypto && typeof crypto.randomUUID === 'function') {
      return 'shd-widget-' + crypto.randomUUID();
    }
    return 'shd-widget-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10) + '-' + Math.random().toString(36).slice(2, 8);
  }

  function idempotencyKeyName(action) {
    if (!action) return null;
    if (typeof action.idempotencyArg === 'string' && action.idempotencyArg.trim()) return action.idempotencyArg.trim();
    if (typeof action.idempotencyKey === 'string' && action.idempotencyKey.trim()) return action.idempotencyKey.trim();
    if (action.idempotencyKey) return 'idempotency_key';
    return null;
  }

  function extractTargetId(action, args) {
    if (action) {
      var targets = targetList(action);
      for (var i = 0; i < targets.length; i += 1) {
        var targetName = targets[i] && targets[i].name;
        if (targetName && object(args) && args[targetName] !== undefined && args[targetName] !== null && String(args[targetName]).trim() !== '') {
          return String(args[targetName]);
        }
      }
    }
    if (object(args)) {
      var candidateKeys = ['entity_id', 'record_id', 'target_id', 'task_id', 'document_id', 'contract_id', 'booking_id', 'deal_id', 'lead_id', 'proposal_id', 'estimate_id', 'project_id', 'project_code', 'code', 'id'];
      for (var j = 0; j < candidateKeys.length; j += 1) {
        var key = candidateKeys[j];
        if (args[key] !== undefined && args[key] !== null && String(args[key]).trim() !== '') {
          return String(args[key]);
        }
      }
    }
    var selId = selectedRecordId(state.selected);
    if (selId) {
      return selId;
    }
    return null;
  }

  function extractExpectedVersion(args) {
    if (!object(args)) return null;
    for (var index = 0; index < VERSION_KEYS.length; index += 1) {
      var key = VERSION_KEYS[index];
      var val = args[key];
      if (val !== undefined && val !== null && String(val).trim() !== '') {
        return { field: key, value: val };
      }
    }
    return null;
  }

  function currentOrganizationId() {
    var w = state.widget || {};
    var org = w.organization_id || (w.context && w.context.organization_id)
      || (w.sourceArgs && w.sourceArgs.organization_id)
      || (w.listArgs && w.listArgs.organization_id);
    return org !== undefined && org !== null && String(org).trim() !== '' ? String(org).trim() : '';
  }

  function currentActorId() {
    var w = state.widget || {};
    var actor = w.actor_id || (w.context && w.context.actor_id);
    return actor !== undefined && actor !== null && String(actor).trim() !== '' ? String(actor).trim() : '';
  }

  function selectedRecordId(record) {
    var item = record || state.selected;
    if (!object(item)) return '';
    return text(item.id || item.code || item.project_code || item.key || item.number).trim();
  }

  function isSensitiveFieldName(name) {
    return /password|secret|totp|private_key|api_key|passphrase|access_token|refresh_token|bearer|attachment_content|file_content|one_time_url|signed_url/i.test(String(name || ''));
  }

  function redactSensitiveObject(obj, tracker) {
    if (Array.isArray(obj)) return obj.map(function (v) { return redactSensitiveObject(v, tracker); });
    if (!object(obj)) return obj;
    var out = {};
    Object.keys(obj).forEach(function (k) {
      if (isSensitiveFieldName(k)) {
        if (tracker) tracker.redacted = true;
        return;
      }
      out[k] = redactSensitiveObject(obj[k], tracker);
    });
    return out;
  }

  function sanitizeIntentForStorage(intent) {
    var copyIntent = cloneValue(intent);
    if (!object(copyIntent)) return copyIntent;
    var argsTracker = { redacted: false };
    if (object(copyIntent.draftValues)) copyIntent.draftValues = redactSensitiveObject(copyIntent.draftValues);
    if (object(copyIntent.args)) copyIntent.args = redactSensitiveObject(copyIntent.args, argsTracker);
    if (argsTracker.redacted) copyIntent.argsRedacted = true;
    return copyIntent;
  }

  function storageKey(actionId) {
    var widgetId = String((state.widget && (state.widget.id || state.widget.module || state.widget.name)) || 'default');
    var orgId = currentOrganizationId();
    var actorId = currentActorId();
    var suffix = (orgId ? (':org=' + orgId) : '') + (actorId ? (':actor=' + actorId) : '');
    return 'shd-widget-intent:' + widgetId + ':' + String(actionId || '') + suffix;
  }

  function persistIntent(intent) {
    if (!intent || !intent.actionId) return false;
    var key = storageKey(intent.actionId);
    intentsByAction.set(key, cloneValue(intent));
    try {
      if (typeof window === 'undefined' || !window.sessionStorage) return false;
      var serialized = JSON.stringify(sanitizeIntentForStorage(intent));
      window.sessionStorage.setItem(key, serialized);
      var verifiedRaw = window.sessionStorage.getItem(key);
      if (!verifiedRaw) return false;
      var verified = JSON.parse(verifiedRaw);
      if (!object(verified) || verified.actionId !== intent.actionId) return false;
      if (intent.idempotencyKey && verified.idempotencyKey !== intent.idempotencyKey) return false;
      return true;
    } catch (error) {
      return false;
    }
  }

  function reconcileRestoredIntent(intent) {
    if (!object(intent) || !intent.actionId) return intent;
    if (intent.outcome === 'in_flight' && !hasActiveInFlightRequest(intent.actionId)) {
      intent.outcome = 'uncertain';
      if (!intent.errorCode) intent.errorCode = 'interrupted_in_flight';
      if (!intent.errorMessage) intent.errorMessage = t('uncertainOutcome');
      persistIntent(intent);
    }
    return intent;
  }

  function readPersistedIntentResult(actionId) {
    if (!actionId) return { status: 'ok', intent: null, error: null };
    var key = storageKey(actionId);
    var storageReadFailed = false;
    try {
      if (typeof window === 'undefined' || !window.sessionStorage) {
        storageReadFailed = true;
      } else {
        var raw = window.sessionStorage.getItem(key);
        if (raw) {
          var parsed = JSON.parse(raw);
          if (object(parsed) && parsed.actionId === actionId) {
            recoveryErrorsByAction.delete(key);
            abandonedRecoveryByAction.delete(key);
            reconcileRestoredIntent(parsed);
            intentsByAction.set(key, cloneValue(parsed));
            return { status: 'ok', intent: parsed, error: null };
          }
          storageReadFailed = true;
        } else {
          recoveryErrorsByAction.delete(key);
        }
      }
    } catch (error) {
      storageReadFailed = true;
    }
    if (intentsByAction.has(key)) {
      var cached = intentsByAction.get(key);
      if (object(cached) && cached.actionId === actionId) {
        recoveryErrorsByAction.delete(key);
        return { status: 'ok', intent: reconcileRestoredIntent(cloneValue(cached)), error: null };
      }
    }
    if (storageReadFailed) {
      var readErr = {
        actionId: actionId,
        code: 'storage_read_unavailable',
        message: t('storageReadUnavailable'),
      };
      recoveryErrorsByAction.set(key, readErr);
      return { status: 'unreadable', intent: null, error: readErr };
    }
    return { status: 'ok', intent: null, error: null };
  }

  function loadPersistedIntent(actionId) {
    var result = readPersistedIntentResult(actionId);
    return result.status === 'ok' ? result.intent : null;
  }

  function clearPersistedIntent(actionId) {
    if (!actionId) return;
    var key = storageKey(actionId);
    intentsByAction.delete(key);
    try {
      if (typeof window === 'undefined' || !window.sessionStorage) return;
      window.sessionStorage.removeItem(key);
    } catch (error) {
      // Ignore storage errors inside restricted iframes.
    }
  }

  function normalize(value) {
    if (!value) return null;
    if (value.structuredContent) return normalize(value.structuredContent);
    if (value.toolOutput) return normalize(value.toolOutput);
    if (value.toolInput) return normalize(value.toolInput);
    if (value.arguments && !value.data && !value.items && !value.projects) return normalize(value.arguments);
    return value;
  }

  function widgetFrom(value) {
    var payload = normalize(value) || {};
    var meta = object(payload.meta) ? payload.meta : {};
    return object(meta.widget) ? meta.widget : {};
  }

  function hasRecordCollection(value) {
    var payload = normalize(value) || {};
    if (Array.isArray(payload.data) || Array.isArray(payload.items) || Array.isArray(payload.projects)) return true;
    var d = payload.data;
    return Boolean(d && typeof d === 'object' && (Array.isArray(d.projects) || Array.isArray(d.items) || Array.isArray(d.data) || Array.isArray(d.results)));
  }

  function recordsFrom(value) {
    var payload = normalize(value) || {};
    var data = Array.isArray(payload.items) ? payload.items : payload.projects;
    if (!Array.isArray(data)) data = payload.data;
    for (var depth = 0; depth < 3 && data && !Array.isArray(data) && typeof data === 'object'; depth += 1) {
      data = data.projects || data.items || data.data || data.results;
    }
    return Array.isArray(data) ? data.filter(function (item) { return object(item); }) : [];
  }

  function readPath(value, path) {
    if (!value || path === undefined || path === null) return undefined;
    var parts = String(path).split('.');
    var current = value;
    for (var index = 0; index < parts.length; index += 1) {
      if (current === undefined || current === null) return undefined;
      current = current[parts[index]];
    }
    return current;
  }

  function firstValue(paths) {
    var list = Array.isArray(paths) ? paths : [paths];
    var sources = [state.selected, state.widget.sourceArgs, state.widget.listArgs];
    for (var sourceIndex = 0; sourceIndex < sources.length; sourceIndex += 1) {
      var sourceObject = sources[sourceIndex];
      if (!sourceObject) continue;
      for (var pathIndex = 0; pathIndex < list.length; pathIndex += 1) {
        var value = readPath(sourceObject, list[pathIndex]);
        if (value !== undefined && value !== null && value !== '') return value;
      }
    }
    return undefined;
  }

  function text(value) {
    if (value === undefined || value === null) return '';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
  }

  function label(value) {
    if (object(value)) return value[state.lang] || value.ru || value.en || t('fieldValue');
    return String(value || t('fieldValue'));
  }

  function actionLabel(action) {
    return label(action && action.label) || action.id || action.tool || t('actions');
  }

  function hasTargets(action) {
    return Boolean(action && ((Array.isArray(action.targets) && action.targets.length) || action.target));
  }

  function matchesCondition(action) {
    if (!object(action && action.when)) return true;
    if (!state.selected || typeof action.when.path !== 'string') return false;
    return readPath(state.selected, action.when.path) === action.when.equals;
  }

  function actionList() {
    return Array.isArray(state.widget.actions) ? state.widget.actions.filter(function (action) {
      return action && action.tool && matchesCondition(action);
    }) : [];
  }

  function taggedError(message, outcome, code, status, payload) {
    var err = new Error(message || t('failure'));
    err.shdOutcome = outcome;
    if (code) err.shdCode = String(code);
    if (status) err.shdStatus = Number(status);
    if (payload) err.shdPayload = payload;
    return err;
  }

  function requestTimeoutMs() {
    var custom = typeof window !== 'undefined' ? Number(window.__SHD_WIDGET_TIMEOUT_MS__) : NaN;
    return Number.isFinite(custom) && custom > 0 ? custom : 15000;
  }

  function request(method, params) {
    var openai = typeof window !== 'undefined' ? window.openai : undefined;
    if (method === 'tools/call' && openai && typeof openai.callTool === 'function') {
      var timeoutMs = requestTimeoutMs();
      return new Promise(function (resolve, reject) {
        var settled = false;
        var timer = window.setTimeout(function () {
          if (settled) return;
          settled = true;
          reject(taggedError(t('requestTimeout'), 'uncertain', 'request_timeout'));
        }, timeoutMs);
        Promise.resolve().then(function () {
          return openai.callTool(params.name, params.arguments || {});
        }).then(function (res) {
          if (settled) return;
          settled = true;
          window.clearTimeout(timer);
          resolve(res);
        }).catch(function (err) {
          if (settled) return;
          settled = true;
          window.clearTimeout(timer);
          reject(err);
        });
      });
    }
    if (!parentOrigin) return Promise.reject(taggedError(t('uncertainOutcome'), 'uncertain', 'parent_origin_unavailable'));
    var id = 'actions-' + nextRequestId++;
    window.parent.postMessage({ jsonrpc: '2.0', id: id, method: method, params: params || {} }, parentOrigin);
    return new Promise(function (resolve, reject) {
      var timeout = window.setTimeout(function () {
        pending.delete(id);
        reject(taggedError(t('requestTimeout'), 'uncertain', 'request_timeout'));
      }, requestTimeoutMs());
      pending.set(id, { resolve: resolve, reject: reject, timeout: timeout });
    });
  }

  function classifyError(error, payload) {
    if (error && error.shdOutcome) return error.shdOutcome;
    var p = object(payload) ? payload : (error && object(error.shdPayload) ? error.shdPayload : {});
    var status = Number((error && error.shdStatus) || p.status || p.status_code || p.http_status || 0);
    var code = String(
      (error && error.shdCode)
      || (object(p.error) ? (p.error.code || p.error.type) : '')
      || p.error_code
      || (typeof p.error === 'string' ? p.error : '')
      || p.code
      || ''
    ).toLowerCase();
    var msg = String((error && error.message) || p.message || '').toLowerCase();

    if (
      status === 409 || status === 412
      || /conflict|version_mismatch|stale|target_changed|already_exists|payload_conflict|week_locked|optimistic|changed since/.test(code + ' ' + msg)
    ) {
      return 'conflict';
    }
    if (
      status === 401 || status === 403
      || /forbidden|unauthorized|access_denied|permission_denied|not_allowed|revoked|not available for this actor/.test(code + ' ' + msg)
    ) {
      return 'denied';
    }
    if (
      status === 400 || status === 422
      || /validation|invalid_argument|invalid_|required|missing_argument/.test(code + ' ' + msg)
    ) {
      return 'validation';
    }
    if (
      status >= 500 || status === 408 || status === 0
      || /timeout|timed out|network|disconnect|abort|uncertain|unknown|unavailable|fetch|connection|reset|eof/.test(code + ' ' + msg)
    ) {
      return 'uncertain';
    }
    return 'uncertain';
  }

  function extractMetaError(value, payload) {
    var candidates = [
      value && value._meta && value._meta['com.shd.error'],
      payload && payload._meta && payload._meta['com.shd.error'],
      value && value.meta && value.meta['com.shd.error'],
      payload && payload.meta && payload.meta['com.shd.error'],
    ];
    for (var i = 0; i < candidates.length; i += 1) {
      if (candidates[i]) return candidates[i];
    }
    return null;
  }

  function unwrap(value) {
    var payload = normalize(value);
    var metaErr = extractMetaError(value, payload);
    var isErr = Boolean(metaErr || (value && value.isError) || (payload && (payload.ok === false || payload.error)));
    if (isErr) {
      var metaErrObj = object(metaErr) ? metaErr : null;
      var errObj = payload && object(payload.error) ? payload.error : null;
      var rawMessage = (metaErrObj && (metaErrObj.message || metaErrObj.detail))
        || (typeof metaErr === 'string' ? metaErr : '')
        || (errObj && errObj.message)
        || (payload && typeof payload.message === 'string' ? payload.message : '')
        || (payload && payload.error ? text(payload.error) : '')
        || t('failure');
      var code = (metaErrObj && (metaErrObj.code || metaErrObj.error_code || metaErrObj.type))
        || (errObj && errObj.code)
        || (payload && (payload.error_code || (typeof payload.error === 'string' ? payload.error : '')))
        || '';
      var status = (metaErrObj && (metaErrObj.http_status || metaErrObj.status || metaErrObj.status_code))
        || (payload && (payload.status || payload.status_code || payload.http_status))
        || 0;
      var outcome = classifyError({ shdCode: code, shdStatus: status, message: rawMessage }, metaErrObj || payload);
      throw taggedError(rawMessage, outcome, code, status, metaErrObj || payload);
    }
    return payload || value;
  }

  function detectAsyncOutcome(payload) {
    if (!object(payload)) return null;
    var r = object(payload.owner_receipt) ? payload.owner_receipt : (object(payload.receipt) ? payload.receipt : {});
    var data = object(payload.data) ? payload.data : {};
    var httpStatus = Number(payload.http_status || r.http_status || 0);
    var statusVal = String(r.status || payload.status || data.status || payload.state || data.state || '').toLowerCase().trim();
    if (statusVal === 'partial') return 'partial';
    if (
      httpStatus === 202
      || payload.execution_started === false
      || data.execution_started === false
      || r.execution_started === false
      || /^(queued|running|pending|admitted|accepted|async_accepted_pending)$/.test(statusVal)
    ) {
      return 'accepted';
    }
    return null;
  }

  function extractReceipt(payload, intent) {
    if (!object(payload)) return null;
    var r = object(payload.owner_receipt)
      ? payload.owner_receipt
      : (object(payload.receipt) ? payload.receipt : {});
    var data = object(payload.data) ? payload.data : {};
    var meta = object(payload.meta) ? payload.meta : {};
    var nestedRequest = object(data.request) ? data.request : (object(payload.request) ? payload.request : {});

    var serverOwner = r.owner_module || r.owner || payload.owner_module || payload.owner || meta.owner_module || null;
    var resultId = r.result_id || r.entity_id || r.job_id || r.batch_id || r.operation_id
      || payload.result_id || payload.entity_id || payload.job_id || payload.batch_id || payload.operation_id
      || data.id || data.entity_id || data.code || data.project_code || data.job_id || data.batch_id || nestedRequest.id
      || payload.id || null;
    var version = r.source_version || r.version || r.revision || payload.source_version || payload.version || payload.revision
      || data.version || data.revision || data.updated_at || payload.updated_at || null;
    var rawDeliveries = Array.isArray(r.deliveries)
      ? r.deliveries
      : (Array.isArray(payload.deliveries) ? payload.deliveries : (Array.isArray(data.deliveries) ? data.deliveries : []));
    var deliveries = rawDeliveries.filter(function (item) { return object(item); }).map(function (item) {
      return {
        channel: item.channel || 'default',
        recipient: item.recipient || item.recipient_id || item.target || '',
        state: item.state || item.status || 'unknown',
      };
    });
    var serverKey = r.idempotency_key || r.intent_id || payload.idempotency_key || null;
    var replayed = Boolean(payload.replayed || payload.idempotent_replay || meta.idempotent_replay || r.replayed);
    var hasServerEvidence = Boolean(serverOwner || resultId !== null || version !== null || deliveries.length || serverKey || replayed);
    if (!hasServerEvidence) return null;
    var owner = serverOwner || (intent && intent.tool) || null;
    var key = serverKey || (intent && intent.idempotencyKey) || null;
    return {
      owner: owner ? String(owner) : null,
      resultId: resultId !== null && resultId !== undefined ? String(resultId) : null,
      version: version !== null && version !== undefined ? String(version) : null,
      key: key ? String(key) : null,
      status: String(r.status || payload.status || data.status || '').toLowerCase().trim() || null,
      replayed: replayed,
      deliveries: deliveries,
    };
  }

  function make(tag, value, className) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (value !== undefined) node.textContent = value;
    return node;
  }

  function ensurePanel() {
    if (elements.panel) return;
    var root = document.querySelector('main') || document.body;
    var panel = make('section', undefined, 'shd-widget-actions');
    panel.hidden = true;
    panel.setAttribute('aria-live', 'polite');
    var header = make('div', undefined, 'shd-widget-actions-header');
    header.append(make('strong', t('actions')), make('span', '', 'shd-widget-actions-selection'));
    var select = document.createElement('select');
    select.className = 'shd-widget-actions-select';
    select.setAttribute('aria-label', t('actions'));
    var form = make('form', undefined, 'shd-widget-actions-form');
    var status = make('div', '', 'shd-widget-actions-status');
    var receipt = make('div', '', 'shd-widget-actions-receipt');
    receipt.hidden = true;
    var buttons = make('div', undefined, 'shd-widget-actions-buttons');
    var submit = make('button', t('submit'), 'shd-widget-actions-submit');
    submit.type = 'submit';
    var retry = make('button', t('retry'), 'shd-widget-actions-retry');
    retry.type = 'button';
    retry.hidden = true;
    var checkStorage = make('button', t('retryRecovery'), 'shd-widget-actions-check-storage');
    checkStorage.type = 'button';
    checkStorage.hidden = true;
    var lookup = make('button', t('findResult'), 'shd-widget-actions-lookup');
    lookup.type = 'button';
    lookup.hidden = true;
    var newIntent = make('button', t('createAnother'), 'shd-widget-actions-new');
    newIntent.type = 'button';
    newIntent.hidden = true;
    var cancel = make('button', t('cancel'), 'shd-widget-actions-cancel');
    cancel.type = 'button';
    buttons.append(submit, checkStorage, retry, lookup, newIntent, cancel);
    panel.append(header, select, form, status, receipt, buttons);
    root.append(panel);
    elements = {
      panel: panel,
      selection: header.lastChild,
      select: select,
      form: form,
      status: status,
      receipt: receipt,
      submit: submit,
      checkStorage: checkStorage,
      retry: retry,
      lookup: lookup,
      newIntent: newIntent,
      cancel: cancel,
    };
    select.addEventListener('change', function () {
      var selected = actionList().find(function (action) { return action.id === select.value; });
      state.action = selected || null;
      state.inputs = {};
      state.intent = null;
      state.recoveryReadError = null;
      if (selected) {
        var restored = readPersistedIntentResult(selected.id);
        if (restored.status === 'unreadable') {
          state.recoveryReadError = restored.error;
          state.status = { message: restored.error.message, kind: 'uncertain' };
        } else {
          state.intent = restored.intent;
          if (state.intent && object(state.intent.draftValues)) {
            state.inputs = cloneValue(state.intent.draftValues);
          }
          if (state.intent && state.intent.outcome === 'uncertain') {
            state.status = { message: t('uncertainOutcome'), kind: 'uncertain' };
          } else {
            state.status = { message: '', kind: '' };
          }
        }
      } else {
        state.status = { message: '', kind: '' };
      }
      renderForm();
    });
    cancel.addEventListener('click', function () {
      state.action = null;
      state.inputs = {};
      state.status = { message: '', kind: '' };
      select.value = '';
      renderForm();
    });
    submit.addEventListener('click', function (event) {
      if (event && typeof event.preventDefault === 'function') event.preventDefault();
      submitAction({ mode: 'submit' });
    });
    checkStorage.addEventListener('click', function () {
      checkStorageRecoveryAction();
    });
    retry.addEventListener('click', function () {
      submitAction({ mode: 'retry' });
    });
    lookup.addEventListener('click', function () {
      findResultAction();
    });
    newIntent.addEventListener('click', function () {
      startNewIntent();
    });
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      submitAction({ mode: 'submit' });
    });
  }

  function snapshotFormDraft() {
    var draft = {};
    if (!elements.form) return draft;
    Array.prototype.forEach.call(elements.form.querySelectorAll('[name]'), function (node) {
      var name = node.getAttribute('name');
      if (!name || name === '__confirm') return;
      draft[name] = node.type === 'checkbox' ? Boolean(node.checked) : node.value;
    });
    return draft;
  }

  function inputValue(fieldConfig) {
    if (object(state.inputs) && Object.prototype.hasOwnProperty.call(state.inputs, fieldConfig.name)) {
      return state.inputs[fieldConfig.name];
    }
    var value = firstValue(fieldConfig.source || []);
    if (value === undefined && fieldConfig.default !== undefined) value = fieldConfig.default;
    return value;
  }

  function createInput(fieldConfig) {
    var type = fieldConfig.type || 'text';
    var input;
    if (type === 'textarea' || type === 'json') {
      input = document.createElement('textarea');
      input.rows = type === 'json' ? 4 : 3;
      if (type === 'json') input.placeholder = '{ }';
    } else if (type === 'select') {
      input = document.createElement('select');
      (fieldConfig.options || []).forEach(function (option) {
        var item = document.createElement('option');
        item.value = String(option[0]);
        item.textContent = state.lang === 'ru' ? String(option[1]) : String(option[2] || option[1]);
        input.append(item);
      });
    } else {
      input = document.createElement('input');
      input.type = type === 'number' || type === 'email' ? type : 'text';
    }
    input.className = 'shd-widget-actions-input';
    input.name = fieldConfig.name;
    var value = inputValue(fieldConfig);
    if (type === 'checkbox') {
      input.type = 'checkbox';
      input.checked = value === true || value === 'true' || value === 1 || value === '1';
    } else if (value !== undefined && value !== null) {
      input.value = type === 'json' && typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value);
    }
    if (fieldConfig.required) input.required = true;
    input.addEventListener('input', function () {
      state.inputs[fieldConfig.name] = type === 'checkbox' ? Boolean(input.checked) : input.value;
    });
    input.addEventListener('change', function () {
      state.inputs[fieldConfig.name] = type === 'checkbox' ? Boolean(input.checked) : input.value;
    });
    return input;
  }

  function renderReceipt() {
    if (!elements.receipt) return;
    var intent = state.intent;
    if (!intent || !state.action || intent.actionId !== state.action.id) {
      elements.receipt.hidden = true;
      elements.receipt.textContent = '';
      return;
    }
    var parts = [];
    var rec = intent.receipt;
    if (rec && rec.owner) parts.push(t('receiptOwner') + ': ' + rec.owner);
    var resultId = (rec && rec.resultId) || intent.targetId || extractTargetId(state.action, intent.args);
    if (resultId) parts.push(t('receiptResultId') + ': ' + resultId);
    if (rec && rec.version) parts.push(t('receiptVersion') + ': ' + rec.version);
    else if (intent.expectedVersion) parts.push(t('receiptVersion') + ': ' + String(intent.expectedVersion.value));
    if (intent.idempotencyKey) parts.push(t('receiptKey') + ': ' + intent.idempotencyKey);
    if (rec && Array.isArray(rec.deliveries) && rec.deliveries.length) {
      var deliveryText = rec.deliveries.map(function (d) {
        return d.channel + (d.recipient ? '(' + d.recipient + ')' : '') + '=' + d.state;
      }).join(', ');
      parts.push(t('receiptDeliveries') + ': ' + deliveryText);
    }
    if (!parts.length) {
      elements.receipt.hidden = true;
      elements.receipt.textContent = '';
      return;
    }
    elements.receipt.hidden = false;
    elements.receipt.textContent = parts.join(' · ');
  }

  function syncButtons() {
    if (!elements.submit) return;
    var hasAction = Boolean(state.action);
    var activeIntent = hasAction && state.intent && state.intent.actionId === state.action.id
      ? reconcileRestoredIntent(state.intent)
      : null;
    var hasRecoveryReadError = Boolean(hasAction && state.recoveryReadError && state.recoveryReadError.actionId === state.action.id);
    var isUncertain = Boolean(activeIntent && activeIntent.outcome === 'uncertain');
    var isSucceeded = Boolean(activeIntent && activeIntent.outcome === 'succeeded');
    var hasFinishedOrFailed = Boolean(activeIntent && activeIntent.outcome && activeIntent.outcome !== 'in_flight');

    elements.submit.hidden = !hasAction || isUncertain || hasRecoveryReadError;
    elements.cancel.hidden = !hasAction;
    if (elements.checkStorage) {
      elements.checkStorage.hidden = !hasRecoveryReadError;
      elements.checkStorage.textContent = t('retryRecovery');
      elements.checkStorage.disabled = state.busy;
    }
    var canRetry = Boolean(isUncertain && !hasRecoveryReadError && activeIntent && activeIntent.idempotencyKey && !activeIntent.argsRedacted);
    elements.retry.hidden = !canRetry;
    elements.retry.textContent = t('retry');
    elements.lookup.hidden = !isUncertain || hasRecoveryReadError;
    elements.newIntent.hidden = !(hasFinishedOrFailed || hasRecoveryReadError);
    elements.newIntent.textContent = isSucceeded ? t('createAnother') : t('newIntent');

    elements.submit.disabled = state.busy;
    elements.retry.disabled = state.busy;
    elements.lookup.disabled = state.busy;
    elements.newIntent.disabled = state.busy;
    elements.cancel.disabled = state.busy;
  }

  function renderForm() {
    ensurePanel();
    var actions = actionList();
    if (state.action && !actions.some(function (action) { return action.id === state.action.id; })) {
      state.action = null;
    }
    var selectedActionId = state.action ? state.action.id : '';
    elements.select.replaceChildren();
    var placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = t('chooseAction');
    elements.select.append(placeholder);
    actions.forEach(function (action) {
      var option = document.createElement('option');
      option.value = action.id;
      option.textContent = actionLabel(action);
      elements.select.append(option);
    });
    elements.select.value = selectedActionId;
    elements.select.hidden = actions.length === 0;
    elements.form.replaceChildren();
    setStatus(state.status.message, state.status.kind);
    var action = state.action;
    if (!action) {
      elements.selection.textContent = state.selected ? text(state.selected.title || state.selected.name || state.selected.id || '') : '';
      renderReceipt();
      syncButtons();
      if (actions.length && !state.selected && actions.every(hasTargets)) {
        elements.form.append(make('div', t('selectRecord'), 'shd-widget-actions-hint'));
      }
      return;
    }
    elements.selection.textContent = state.selected ? text(state.selected.title || state.selected.name || state.selected.id || '') : '';
    if (hasTargets(action) && !state.selected) elements.form.append(make('div', t('selectRecord'), 'shd-widget-actions-hint'));
    (action.fields || []).forEach(function (fieldConfig) {
      if (!fieldConfig || !fieldConfig.name || fieldConfig.generated || fieldConfig.type === 'hidden') return;
      var wrapper = make('label', undefined, 'shd-widget-actions-field');
      wrapper.append(make('span', label(fieldConfig.label)));
      wrapper.append(createInput(fieldConfig));
      elements.form.append(wrapper);
    });
    if (action.confirm) {
      var confirmLabel = make('label', undefined, 'shd-widget-actions-confirm');
      var confirm = document.createElement('input');
      confirm.type = 'checkbox';
      confirm.name = '__confirm';
      confirm.required = true;
      confirmLabel.append(confirm, make('span', t('confirm')));
      elements.form.append(confirmLabel);
    }
    var notice = make('div', action.destructive ? t('destructive') : t('warning'), action.destructive ? 'shd-widget-actions-warning shd-widget-actions-danger' : 'shd-widget-actions-warning');
    elements.form.append(notice);
    renderReceipt();
    syncButtons();
  }

  function coerce(value, type) {
    if (type === 'number') {
      var number = Number(value);
      return Number.isFinite(number) ? number : value;
    }
    if (type === 'checkbox') return Boolean(value);
    if (type === 'json') {
      try { return JSON.parse(value); } catch (error) { throw taggedError(t('invalidJson'), 'validation', 'invalid_json', 422); }
    }
    return value;
  }

  function targetType(name) {
    return /^(task|document|contract|booking|item|monitor|proposal|approval|page|notification|topic|membership|organization|space|status|project)_?id$/.test(name) || name === 'issue_number' || name === 'number' ? 'number' : 'text';
  }

  function targetList(action) {
    if (Array.isArray(action.targets)) return action.targets;
    return action.target ? [action.target] : [];
  }

  function collectSemanticArguments(action) {
    var args = Object.assign({}, action.fixed || {});
    (action.context || []).forEach(function (name) {
      var value = firstValue([name]);
      if (value !== undefined && value !== null && value !== '') args[name] = value;
    });
    targetList(action).forEach(function (targetConfig) {
      var value = firstValue(targetConfig.source || targetConfig.name);
      if (value === undefined || value === null || value === '') throw taggedError(t('selectRecord'), 'validation', 'select_record', 422);
      args[targetConfig.name] = coerce(value, targetConfig.type || targetType(targetConfig.name));
    });
    (action.fields || []).forEach(function (fieldConfig) {
      if (!fieldConfig || !fieldConfig.name || fieldConfig.generated || fieldConfig.type === 'hidden') return;
      var input = Array.prototype.find.call(elements.form.querySelectorAll('[name]'), function (node) {
        return node.getAttribute('name') === fieldConfig.name;
      });
      if (!input) return;
      var raw = fieldConfig.type === 'checkbox' ? input.checked : input.value.trim();
      if (raw === '' && !input.checked && !fieldConfig.required) return;
      if (raw === '' && fieldConfig.required) throw taggedError(t('required'), 'validation', 'required', 422);
      args[fieldConfig.name] = coerce(raw, fieldConfig.type || 'text');
    });
    if (action.confirm) {
      var confirmInput = elements.form.querySelector('input[name="__confirm"]');
      if (confirmInput && !confirmInput.checked) {
        throw taggedError(t('confirm'), 'validation', 'confirmation_required', 422);
      }
    }
    if (action.confirmArg) args.confirm = true;
    return args;
  }

  function setStatus(message, kind) {
    var normalizedKind = kind === true ? 'error' : (kind === false ? '' : String(kind || ''));
    state.status = { message: message || '', kind: normalizedKind };
    if (!elements.status) return;
    elements.status.textContent = message || '';
    var cls = 'shd-widget-actions-status';
    if (normalizedKind === 'error' || normalizedKind === 'denied' || normalizedKind === 'conflict' || normalizedKind === 'validation') {
      cls += ' shd-widget-actions-status-error';
    } else if (normalizedKind === 'uncertain') {
      cls += ' shd-widget-actions-status-uncertain';
    } else if (normalizedKind === 'success') {
      cls += ' shd-widget-actions-status-success';
    }
    elements.status.className = cls;
    elements.status.setAttribute('data-shd-outcome', normalizedKind || 'idle');
  }

  function startNewIntent() {
    if (state.busy || !state.action) return;
    var key = storageKey(state.action.id);
    if (recoveryErrorsByAction.has(key) || (state.recoveryReadError && state.recoveryReadError.actionId === state.action.id)) {
      abandonedRecoveryByAction.set(key, true);
    }
    recoveryErrorsByAction.delete(key);
    state.recoveryReadError = null;
    clearPersistedIntent(state.action.id);
    state.intent = null;
    setStatus('', '');
    renderReceipt();
    syncButtons();
  }

  function checkStorageRecoveryAction() {
    if (state.busy || !state.action) return;
    var action = state.action;
    var restored = readPersistedIntentResult(action.id);
    if (restored.status === 'unreadable') {
      state.recoveryReadError = restored.error;
      state.intent = null;
      setStatus(restored.error.message, 'uncertain');
      renderReceipt();
      syncButtons();
      return;
    }
    state.recoveryReadError = null;
    state.intent = restored.intent;
    if (state.intent) {
      if (object(state.intent.draftValues)) {
        state.inputs = cloneValue(state.intent.draftValues);
      }
      if (state.intent.outcome === 'uncertain') {
        state.status = { message: t('uncertainOutcome'), kind: 'uncertain' };
      } else {
        state.status = { message: '', kind: '' };
      }
      renderForm();
      return;
    }
    state.status = { message: '', kind: '' };
    renderForm();
  }

  function resolveIntentForSubmit(action, mode) {
    var keyName = idempotencyKeyName(action);
    var key = storageKey(action.id);
    var hadLoadedUncertain = Boolean(state.intent && state.intent.actionId === action.id && state.intent.outcome === 'uncertain');
    var active = null;
    if (state.intent && state.intent.actionId === action.id) {
      active = reconcileRestoredIntent(state.intent);
    } else if (!abandonedRecoveryByAction.has(key)) {
      var readResult = readPersistedIntentResult(action.id);
      if (readResult.status === 'unreadable') {
        state.recoveryReadError = readResult.error;
        state.intent = null;
        throw taggedError(readResult.error.message, 'uncertain', readResult.error.code);
      }
      state.recoveryReadError = null;
      active = readResult.intent;
      if (active) {
        state.intent = active;
        if (object(active.draftValues)) {
          state.inputs = cloneValue(active.draftValues);
        }
      }
    }

    if (mode === 'retry') {
      if (!active || active.outcome !== 'uncertain') {
        setStatus('', '');
        return null;
      }
      if (!active.idempotencyKey || active.argsRedacted) {
        setStatus(t('uncertainOutcome'), 'uncertain');
        return null;
      }
      if (!hadLoadedUncertain) {
        setStatus(t('uncertainOutcome'), 'uncertain');
        return null;
      }
      var curSelectedId = selectedRecordId();
      if (hasTargets(action) && active.targetId && curSelectedId && String(active.targetId).toLowerCase() !== curSelectedId.toLowerCase()) {
        setStatus(t('targetMismatch'), 'uncertain');
        return null;
      }
      return active;
    }

    if (active && active.outcome === 'in_flight') {
      return null;
    }

    if (active && active.outcome === 'uncertain') {
      var uncertainMsg = t('uncertainOutcome');
      try {
        var currentSemantic = collectSemanticArguments(action);
        if (fingerprintArgs(currentSemantic, keyName) !== active.fingerprint) {
          uncertainMsg = t('uncertainInputChanged');
        }
      } catch (ignoreValidation) {
        uncertainMsg = t('uncertainInputChanged');
      }
      throw taggedError(uncertainMsg, 'uncertain', 'uncertain_intent_active');
    }

    var semanticArgs = collectSemanticArguments(action);
    var draftValues = snapshotFormDraft();
    var fingerprint = fingerprintArgs(semanticArgs, keyName);

    var intentKey = keyName ? createIntentKey() : null;
    var pinnedArgs = cloneValue(semanticArgs);
    if (keyName && intentKey) {
      pinnedArgs[keyName] = intentKey;
    }

    return {
      actionId: action.id,
      tool: action.tool,
      keyName: keyName,
      idempotencyKey: intentKey,
      targetId: extractTargetId(action, pinnedArgs),
      expectedVersion: extractExpectedVersion(pinnedArgs),
      fingerprint: fingerprint,
      args: pinnedArgs,
      draftValues: draftValues,
      outcome: 'in_flight',
      receipt: null,
      errorCode: null,
      errorMessage: null,
    };
  }

  function outcomeMessage(outcome, detail) {
    var prefix = '';
    if (outcome === 'uncertain') prefix = t('uncertainOutcome');
    else if (outcome === 'conflict') prefix = t('conflictOutcome');
    else if (outcome === 'denied') prefix = t('deniedOutcome');
    else if (outcome === 'validation') prefix = t('validationOutcome');
    else prefix = t('failure');
    if (detail && detail !== prefix && detail !== t('failure') && detail !== t('requestTimeout')) {
      return prefix + ' (' + detail + ')';
    }
    return prefix;
  }

  function submitAction(options) {
    if (state.busy || !state.action) return;
    var mode = (options && options.mode) || 'submit';
    var action = state.action;
    var intent;
    try {
      intent = resolveIntentForSubmit(action, mode);
    } catch (error) {
      var errKind = (error && error.shdOutcome) || 'validation';
      setStatus(error && error.message ? error.message : t('failure'), errKind);
      renderReceipt();
      syncButtons();
      return;
    }
    if (!intent) {
      renderReceipt();
      syncButtons();
      return;
    }

    intent.outcome = 'in_flight';
    intent.errorCode = null;
    intent.errorMessage = null;
    var persisted = persistIntent(intent);
    if (!persisted && mode === 'submit' && intent.idempotencyKey) {
      clearPersistedIntent(action.id);
      state.intent = null;
      setStatus(t('storageUnavailable'), 'error');
      renderReceipt();
      syncButtons();
      return;
    }
    abandonedRecoveryByAction.delete(storageKey(action.id));
    recoveryErrorsByAction.delete(storageKey(action.id));
    state.recoveryReadError = null;
    state.intent = intent;

    state.busy = true;
    var requestToken = nextRequestId++;
    activeInFlight.set(action.id, requestToken);
    syncButtons();
    setStatus(t('loading'), '');
    renderReceipt();

    request('tools/call', { name: intent.tool, arguments: cloneValue(intent.args) }).then(function (result) {
      if (activeInFlight.get(action.id) !== requestToken) return;
      var payload = unwrap(result);
      var asyncOutcome = detectAsyncOutcome(payload);
      var rec = extractReceipt(payload, intent);
      if (asyncOutcome === 'accepted') {
        intent.outcome = 'accepted';
        intent.receipt = rec;
        clearPersistedIntent(action.id);
        setStatus(t('acceptedPending'), 'uncertain');
        renderReceipt();
        return;
      }
      if (asyncOutcome === 'partial') {
        intent.outcome = 'partial';
        intent.receipt = rec;
        clearPersistedIntent(action.id);
        setStatus(t('partialOutcome'), 'uncertain');
        renderReceipt();
        return;
      }
      if (hasTargets(action) && intent.targetId && rec && rec.resultId && String(rec.resultId).toLowerCase() !== String(intent.targetId).toLowerCase()) {
        intent.outcome = 'uncertain';
        intent.receipt = rec;
        intent.errorCode = 'target_mismatch';
        intent.errorMessage = t('targetMismatch');
        persistIntent(intent);
        setStatus(t('targetMismatch'), 'uncertain');
        renderReceipt();
        return;
      }
      var explicitBoolSuccess = Boolean(object(payload) && payload.ok === true && (payload.deleted === true || payload.updated === true || payload.created === true || payload.archived === true));
      if (!rec && !explicitBoolSuccess) {
        intent.outcome = 'uncertain';
        intent.errorCode = 'unconfirmed_result';
        intent.errorMessage = t('unconfirmedSuccess');
        persistIntent(intent);
        setStatus(t('unconfirmedSuccess'), 'uncertain');
        renderReceipt();
        return;
      }
      intent.outcome = 'succeeded';
      intent.receipt = rec;
      clearPersistedIntent(action.id);
      setStatus(t('success'), 'success');
      renderReceipt();
      var refresh = document.getElementById('refresh');
      if (refresh && typeof refresh.click === 'function') window.setTimeout(function () { refresh.click(); }, 250);
    }).catch(function (error) {
      if (activeInFlight.get(action.id) !== requestToken) return;
      var outcome = classifyError(error, error && error.shdPayload);
      intent.outcome = outcome;
      intent.errorCode = (error && error.shdCode) || outcome;
      intent.errorMessage = (error && error.message) || t('failure');
      if (outcome === 'uncertain') {
        persistIntent(intent);
      } else {
        clearPersistedIntent(action.id);
      }
      setStatus(outcomeMessage(outcome, error && error.message), outcome);
      renderReceipt();
    }).finally(function () {
      if (activeInFlight.get(action.id) === requestToken) {
        activeInFlight.delete(action.id);
        state.busy = false;
        syncButtons();
      }
    });
  }

  function buildLookupArguments(action, intent) {
    var args = Object.assign({}, action.receiptFixed || {});
    var keyArg = (typeof action.receiptKeyArg === 'string' && action.receiptKeyArg.trim())
      ? action.receiptKeyArg.trim()
      : (intent.keyName || 'idempotency_key');
    if (intent.idempotencyKey) args[keyArg] = intent.idempotencyKey;
    if (Array.isArray(action.receiptCopyArgs)) {
      action.receiptCopyArgs.forEach(function (name) {
        if (intent.args && intent.args[name] !== undefined) args[name] = intent.args[name];
      });
    }
    return args;
  }

  function findResultAction() {
    if (state.busy || !state.action || !state.intent || state.intent.actionId !== state.action.id) return;
    var action = state.action;
    var intent = state.intent;
    var receiptTool = action.receiptTool || action.lookupTool || null;

    if (receiptTool) {
      state.busy = true;
      syncButtons();
      setStatus(t('checkingResult'), '');
      request('tools/call', { name: receiptTool, arguments: buildLookupArguments(action, intent) }).then(function (result) {
        var payload = unwrap(result);
        var rec = extractReceipt(payload, intent);
        var asyncOutcome = detectAsyncOutcome(payload);
        var found = Boolean(payload && payload.found !== false && rec && rec.status !== 'not_found');
        if (found && asyncOutcome === 'accepted') {
          intent.outcome = 'accepted';
          intent.receipt = rec;
          clearPersistedIntent(action.id);
          setStatus(t('acceptedPending'), 'uncertain');
          renderReceipt();
        } else if (found) {
          intent.outcome = 'succeeded';
          intent.receipt = rec;
          clearPersistedIntent(action.id);
          setStatus(t('resultFound'), 'success');
          renderReceipt();
          var refresh = document.getElementById('refresh');
          if (refresh && typeof refresh.click === 'function') window.setTimeout(function () { refresh.click(); }, 250);
        } else {
          intent.outcome = 'uncertain';
          persistIntent(intent);
          setStatus(t('resultNotFound'), 'uncertain');
          renderReceipt();
        }
      }).catch(function () {
        intent.outcome = 'uncertain';
        persistIntent(intent);
        setStatus(t('resultNotFound'), 'uncertain');
        renderReceipt();
      }).finally(function () {
        state.busy = false;
        syncButtons();
      });
      return;
    }

    var readTool = action.readbackTool || state.widget.refreshTool || null;
    if (readTool) {
      state.busy = true;
      syncButtons();
      setStatus(t('checkingResult'), '');
      var readArgs = cloneValue(state.widget.sourceArgs || state.widget.listArgs || {});
      request('tools/call', { name: readTool, arguments: readArgs }).then(function (result) {
        var payload = unwrap(result);
        update(payload);
        setStatus(t('resultCheckRefreshed'), 'uncertain');
      }).catch(function () {
        setStatus(t('resultNotFound'), 'uncertain');
      }).finally(function () {
        state.busy = false;
        syncButtons();
      });
      return;
    }

    var refresh = document.getElementById('refresh');
    if (refresh && typeof refresh.click === 'function') {
      refresh.click();
      setStatus(t('resultCheckRefreshed'), 'uncertain');
    } else {
      setStatus(t('resultNotFound'), 'uncertain');
    }
  }

  function recordFromNode(node) {
    var data = node && node.dataset ? node.dataset : {};
    var recordId = String(data.shdRecordId || '').trim().toLowerCase();
    if (!recordId) return null;
    return state.records.find(function (item) {
      return text(item.id || item.code || item.project_code || item.key || item.number).trim().toLowerCase() === recordId;
    }) || null;
  }

  function update(value) {
    var payload = normalize(value) || {};
    var prevOrg = currentOrganizationId();
    var prevActor = currentActorId();
    var widget = widgetFrom(payload);
    if (Object.keys(widget).length) state.widget = widget;
    var nextOrg = currentOrganizationId();
    var nextActor = currentActorId();
    if ((prevOrg && nextOrg && prevOrg !== nextOrg) || (prevActor && nextActor && prevActor !== nextActor)) {
      state.selected = null;
      state.action = null;
      state.intent = null;
      state.inputs = {};
      state.status = { message: '', kind: '' };
    }
    var records = recordsFrom(payload);
    if (records.length || hasRecordCollection(payload)) {
      state.records = records;
      if (state.selected) {
        var selectedId = selectedRecordId(state.selected).toLowerCase();
        var selectedRecord = selectedId ? state.records.find(function (item) {
          var itemId = selectedRecordId(item).toLowerCase();
          return itemId && selectedId === itemId;
        }) : null;
        if (selectedRecord) state.selected = selectedRecord;
        else {
          state.selected = null;
          if (!state.intent || (state.intent.outcome !== 'uncertain' && state.intent.outcome !== 'in_flight')) {
            state.action = null;
            state.inputs = {};
          }
        }
      }
    }
    ensurePanel();
    var actions = actionList();
    elements.panel.hidden = actions.length === 0;
    if (actions.length) renderForm();
  }

  document.addEventListener('click', function (event) {
    var node = event.target && event.target.closest ? event.target.closest('.record,.project-row,.visual-card,.progress-card,.preview-card,.calendar-card,.timeline-card,.kanban-card') : null;
    if (!node || (elements.panel && elements.panel.contains(node))) return;
    var item = recordFromNode(node);
    if (!item) return;
    var prevId = selectedRecordId(state.selected).toLowerCase();
    var nextId = selectedRecordId(item).toLowerCase();
    state.selected = item;
    if (nextId !== prevId) {
      // Detach any open intent targeting a different row so stale args/confirmation never carry over.
      if (state.intent && state.intent.targetId && String(state.intent.targetId).toLowerCase() !== nextId) {
        state.intent = null;
        state.status = { message: '', kind: '' };
      }
      state.inputs = {};
    }
    ensurePanel();
    renderForm();
  }, true);

  window.addEventListener('shd-widget-data', function (event) {
    update(event && event.detail);
  });

  window.__SHD_WIDGET_ACTIONS_UPDATE__ = update;
  window.__SHD_WIDGET_ACTIONS_STATE__ = function () { return state; };

  window.addEventListener('message', function (event) {
    if (!isTrustedParentMessage(event)) return;
    var message = event.data;
    if (!message || message.jsonrpc !== '2.0') return;
    if (message.id !== undefined && pending.has(message.id)) {
      var requestState = pending.get(message.id);
      pending.delete(message.id);
      window.clearTimeout(requestState.timeout);
      if (message.error) {
        var rpcErr = taggedError(
          message.error.message || t('failure'),
          classifyError({ shdCode: message.error.code, message: message.error.message }, message.error.data),
          message.error.code,
          message.error.data && message.error.data.status,
          message.error.data
        );
        requestState.reject(rpcErr);
      } else {
        requestState.resolve(message.result);
      }
      return;
    }
  }, { passive: true });

  ensurePanel();
  var initial = typeof window !== 'undefined' && (window.__SHD_WIDGET_STATE__ || (window.openai && (window.openai.toolOutput || window.openai.toolInput)));
  if (initial) update(initial);
}());
