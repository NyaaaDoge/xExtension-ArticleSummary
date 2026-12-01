const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');

function createElement(classNames, dataset = {}) {
  const element = {
    classNames: new Set(classNames.split(/\s+/).filter(Boolean)),
    dataset,
    disabled: false,
    innerHTML: '',
    parentNode: null,
    children: [],
    classList: {
      add(name) {
        this.owner.classNames.add(name);
      },
      remove(name) {
        this.owner.classNames.delete(name);
      },
      contains(name) {
        return this.owner.classNames.has(name);
      },
    },
    appendChild(child) {
      child.parentNode = this;
      this.children.push(child);
      return child;
    },
    matches(selector) {
      const className = selector.startsWith('.') ? selector.slice(1) : selector;
      return this.classNames.has(className);
    },
    querySelector(selector) {
      const className = selector.startsWith('.') ? selector.slice(1) : selector;
      const stack = [...this.children];
      while (stack.length > 0) {
        const current = stack.shift();
        if (current.classNames.has(className)) {
          return current;
        }
        stack.push(...current.children);
      }

      return null;
    },
    querySelectorAll(selector) {
      const matches = [];
      const stack = [...this.children];
      while (stack.length) {
        const current = stack.shift();
        if (current.matches(selector)) matches.push(current);
        stack.push(...current.children);
      }
      return matches;
    },
  };

  element.classList.owner = element;

  return element;
}

function loadScript() {
  const script = fs.readFileSync('static/script.js', 'utf8');
  const context = {
    console: {
      log() {},
      error() {},
    },
    __duringFetch: null,
    __documentListeners: {},
    context: { csrf: 'csrf-token' },
    marked: require('../static/marked.js'),
    TextDecoder,
    TextEncoder,
    URLSearchParams,
    fetch: async (url, options) => {
      if (context.__duringFetch) {
        context.__duringFetch(url, options);
      }
      const stream = new TextEncoder().encode('data: {"text":"Summary"}\n\ndata: {"saved":true,"revision":"revision-1"}\n\ndata: [DONE]\n\n');
      let read = false;
      return {
        ok: true,
        status: 200,
        headers: { get: () => 'text/event-stream; charset=utf-8' },
        body: {
          getReader() {
            return {
              async read() {
                if (read) return { done: true };
                read = true;
                return { done: false, value: stream };
              },
            };
          },
        },
      };
    },
    document: {
      readyState: 'loading',
      querySelectorAll() { return []; },
      addEventListener(name, callback) {
        context.__documentListeners[name] = callback;
      },
      getElementById() {
        return {
          addEventListener() {},
        };
      },
    },
  };

  vm.createContext(context);
  vm.runInContext(script, context);
  return context;
}

test('summary click resolves the outer summary wrapper when button is inside header', async () => {
  const context = loadScript();
  const wrapper = createElement('oai-summary-wrap');
  const header = wrapper.appendChild(createElement('oai-summary-header'));
  const button = header.appendChild(createElement('btn btn-important oai-summary-btn', {
    loadingText: 'Loading...',
    request: '/summary',
  }));
  const content = wrapper.appendChild(createElement('oai-summary-content'));
  const status = wrapper.appendChild(createElement('oai-summary-status'));
  let sawLoadingBeforeBackendResponse = false;

  context.__duringFetch = (url, options) => {
    assert.equal(status.textContent, 'Loading...');
    assert.equal(button.disabled, true);
    assert.equal(wrapper.classList.contains('oai-loading'), true);
    assert.equal(url, '/summary');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.body, 'ajax=true&_csrf=csrf-token');
    sawLoadingBeforeBackendResponse = true;
  };

  await context.summarizeButtonClick(button);

  assert.equal(sawLoadingBeforeBackendResponse, true);
  assert.equal(content.innerHTML, '<p>Summary</p>\n');
  assert.equal(button.disabled, false);
});

function createConnectionTestForm(context) {
  const listeners = {};
  const status = { textContent: '', dataset: {} };
  const form = {
    fields: {
      _csrf: 'csrf-token',
      oai_url: 'https://api.example.test',
    },
  };
  const button = {
    dataset: {
      testUrl: '/test-connection',
      runningText: 'Testing…',
      successText: 'Connection successful.',
    },
    disabled: false,
    textContent: 'Test connection',
    addEventListener(name, callback) {
      listeners[name] = callback;
    },
    closest(selector) {
      if (selector === 'form') return form;
      if (selector === '#oai-test-connection') return this;
      return null;
    },
  };

  context.document.getElementById = (id) => {
    if (id === 'global') return null;
    if (id === 'oai-test-connection') return button;
    if (id === 'oai-test-connection-status') return status;
    return null;
  };
  context.FormData = class {
    constructor(source) {
      assert.equal(source, form);
    }

    forEach(callback) {
      Object.entries(form.fields).forEach(([name, value]) => callback(value, name));
    }
  };

  return {
    button,
    status,
    form,
    click(target = button) {
      if (button.disabled) return Promise.resolve();
      const event = { target, preventDefault() {} };
      const handlers = [listeners.click, context.__documentListeners.click].filter(Boolean);
      return Promise.all(handlers.map((handler) => handler(event)));
    },
  };
}

test('connection test remains available when the summary root is absent', async () => {
  const context = loadScript();
  const { button, status, click } = createConnectionTestForm(context);
  let request;

  context.fetch = async (url, options) => {
    request = { url, options };
    return {
      ok: true,
      async json() {
        return { success: true, message: 'Connection successful.' };
      },
    };
  };

  context.__documentListeners.DOMContentLoaded();
  await click();

  assert.equal(request.url, '/test-connection');
  assert.equal(request.options.method, 'POST');
  assert.equal(request.options.credentials, 'same-origin');
  assert.match(request.options.body, /_csrf=csrf-token/);
  assert.match(request.options.body, /oai_url=https%3A%2F%2Fapi.example.test/);
  assert.equal(status.textContent, 'Connection successful.');
  assert.equal(status.dataset.state, 'success');
  assert.equal(button.disabled, false);
  assert.equal(button.textContent, 'Test connection');
});

test('connection test works when the configuration slider is opened and reopened after page load', async () => {
  const context = loadScript();
  context.document.getElementById = () => null;
  context.__documentListeners.DOMContentLoaded();
  const requests = [];
  context.fetch = async (url, options) => {
    requests.push({ url, options });
    return {
      ok: true,
      async json() {
        return { success: true };
      },
    };
  };

  for (let opening = 1; opening <= 2; opening++) {
    const { button, status, form, click } = createConnectionTestForm(context);
    form.fields.oai_url = `https://api-${opening}.example.test`;
    const child = { closest: (selector) => button.closest(selector) };

    await click(child);

    assert.equal(requests.length, opening);
    assert.equal(requests[opening - 1].url, '/test-connection');
    assert.equal(new URLSearchParams(requests[opening - 1].options.body).get('oai_url'), form.fields.oai_url);
    assert.equal(status.dataset.state, 'success');
    assert.equal(button.disabled, false);
  }
});

test('connection test shows loading and server errors for a dynamically inserted form', async () => {
  const context = loadScript();
  context.document.getElementById = () => null;
  context.__documentListeners.DOMContentLoaded();
  const { button, status, click } = createConnectionTestForm(context);
  let finishRequest;
  let requestCount = 0;
  context.fetch = () => {
    requestCount++;
    return new Promise((resolve) => { finishRequest = resolve; });
  };

  const pendingClick = click();
  assert.equal(button.disabled, true);
  assert.equal(button.textContent, 'Testing…');
  assert.equal(requestCount, 1);
  await click();
  assert.equal(requestCount, 1);

  finishRequest({
    ok: false,
    async json() {
      return { success: false, message: 'The server could not connect to the API.' };
    },
  });
  await pendingClick;

  assert.equal(status.dataset.state, 'error');
  assert.equal(status.textContent, 'The server could not connect to the API.');
  assert.equal(button.disabled, false);
  assert.equal(button.textContent, 'Test connection');
});

function summaryComponent(dataset = {}) {
  const article = createElement('flux');
  const wrapper = article.appendChild(createElement('oai-summary-wrap', dataset));
  const button = wrapper.appendChild(createElement('oai-summary-btn', {
    loadingText: 'Loading...', request: '/summary', regenerateText: 'Regenerate summary'
  }));
  const content = wrapper.appendChild(createElement('oai-summary-content'));
  const status = wrapper.appendChild(createElement('oai-summary-status'));
  return { article, wrapper, button, content, status };
}

test('real marked renderer escapes HTML and unsafe links while preserving ordinary markdown', () => {
  const context = loadScript();
  const html = context.renderSummaryMarkdown('**bold** <img src=x onerror=alert(1)> [bad](javascript:alert%281%29) [good](https://example.test/ "title")');
  assert.match(html, /<strong>bold<\/strong>/);
  assert.doesNotMatch(html, /<img|href="javascript:/);
  assert.match(html, /&lt;img/);
  assert.match(html, /href="https:\/\/example.test\//);
});

test('automatic summaries run only on eligible article-open events, never on DOM initialization', async () => {
  const context = loadScript();
  let requests = 0;
  let body;
  context.__duringFetch = (_url, options) => { requests++; body = new URLSearchParams(options.body); };
  context.__documentListeners.DOMContentLoaded();
  assert.equal(requests, 0);
  for (const dataset of [{ automatic: '0' }, { automatic: '1', saved: '1' }]) {
    context.handleSummaryArticleOpen({ target: summaryComponent(dataset).article });
  }
  assert.equal(requests, 0);
  const component = summaryComponent({ automatic: '1', saved: '0' });
  context.handleSummaryArticleOpen({ target: component.article });
  context.handleSummaryArticleOpen({ target: component.article });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(requests, 1);
  assert.equal(body.get('automatic'), '1');
  assert.equal(body.has('regenerate'), false);
  assert.equal(component.wrapper.dataset.saved, '1');
});

test('manual regeneration includes revision and keeps old summary on HTTP failure', async () => {
  const context = loadScript();
  const { wrapper, button, content, status } = summaryComponent({ saved: '1', revision: 'old-revision' });
  wrapper.oaiSavedSummary = '**Old**';
  context.fetch = async (_url, options) => {
    const body = new URLSearchParams(options.body);
    assert.equal(body.get('regenerate'), '1');
    assert.equal(body.get('revision'), 'old-revision');
    assert.equal(body.has('automatic'), false);
    return { ok: false, headers: { get: () => 'application/json' }, json: async () => ({ message: 'Upstream failed' }) };
  };
  await context.summarizeButtonClick(button);
  assert.match(content.innerHTML, /<strong>Old<\/strong>/);
  assert.equal(status.textContent, 'Upstream failed');
  assert.equal(wrapper.dataset.revision, 'old-revision');
  assert.equal(button.disabled, false);
});

test('failed automatic calls can retry on a later article open without looping', async () => {
  const context = loadScript();
  const { article, wrapper } = summaryComponent({ automatic: '1', saved: '0' });
  let requests = 0;
  context.fetch = async () => {
    requests++;
    return { ok: false, headers: { get: () => 'application/json' }, json: async () => ({ message: 'Busy' }) };
  };
  context.handleSummaryArticleOpen({ target: article });
  context.handleSummaryArticleOpen({ target: article });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(requests, 1);
  assert.equal(wrapper.oaiAutoAttempted, false);
  context.handleSummaryArticleOpen({ target: article });
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(requests, 2);
});

test('partial streamed text keeps the component busy until saving completes', async () => {
  const context = loadScript();
  const { article, wrapper, button } = summaryComponent({ automatic: '1', saved: '0' });
  let upstream;
  let requests = 0;
  context.fetch = async () => {
    requests++;
    return { ok: true, headers: { get: () => 'text/event-stream' },
      body: new ReadableStream({ start(controller) { upstream = controller; controller.enqueue(new TextEncoder().encode('data: {"text":"Partial"}\n\n')); } }) };
  };
  const pending = context.summarizeButtonClick(button);
  await new Promise((resolve) => setImmediate(resolve));
  assert.equal(wrapper.classList.contains('oai-loading'), true);
  context.handleSummaryArticleOpen({ target: article });
  await context.summarizeButtonClick(button);
  assert.equal(requests, 1);
  upstream.enqueue(new TextEncoder().encode('data: {"saved":true,"revision":"new"}\n\ndata: [DONE]\n\n'));
  upstream.close();
  await pending;
  assert.equal(wrapper.classList.contains('oai-loading'), false);
});

test('interrupted or unsaved streams never replace a previously saved summary', async () => {
  for (const stream of ['data: {"text":"Partial"}\n\n', 'data: {"text":"Partial"}\n\ndata: [DONE]\n\n',
    'data: {"text":"Partial"}\n\ndata: {"error":"Persistence failed"}\n\n']) {
    const context = loadScript();
    const { wrapper, button, content, status } = summaryComponent({ saved: '1', revision: 'old' });
    wrapper.oaiSavedSummary = 'Old';
    context.fetch = async () => ({
      ok: true, headers: { get: () => 'text/event-stream' },
      body: new ReadableStream({ start(controller) { controller.enqueue(new TextEncoder().encode(stream)); controller.close(); } })
    });
    await context.summarizeButtonClick(button);
    assert.equal(wrapper.oaiSavedSummary, 'Old');
    assert.equal(wrapper.dataset.revision, 'old');
    assert.match(content.innerHTML, /Old/);
    assert.ok(status.textContent);
    assert.equal(button.disabled, false);
  }
});

test('SSE parser preserves split unicode chunks and accepts success only after saved confirmation', async () => {
  const context = loadScript();
  const { wrapper, button, content } = summaryComponent();
  const data = new TextEncoder().encode('data: {"text":"你好"}\r\n\r\ndata: {"saved":true,"revision":"new"}\r\n\r\ndata: [DONE]\r\n\r\n');
  context.fetch = async () => ({
    ok: true, headers: { get: () => 'text/event-stream' },
    body: new ReadableStream({ start(controller) { for (const byte of data) controller.enqueue(Uint8Array.of(byte)); controller.close(); } })
  });
  await context.summarizeButtonClick(button);
  assert.equal(wrapper.oaiSavedSummary, '你好');
  assert.equal(wrapper.dataset.revision, 'new');
  assert.match(content.innerHTML, /你好/);
  assert.equal(button.textContent, 'Regenerate summary');
});
