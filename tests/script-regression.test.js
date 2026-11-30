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
    marked: {
      parse(text) {
        return `<p>${text}</p>`;
      },
    },
    TextDecoder,
    TextEncoder,
    URLSearchParams,
    fetch: async (url, options) => {
      if (context.__duringFetch) {
        context.__duringFetch(url, options);
      }
      const stream = new TextEncoder().encode('data: {"text":"Summary"}\n\ndata: [DONE]\n\n');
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
  let sawLoadingBeforeBackendResponse = false;

  context.__duringFetch = (url, options) => {
    assert.equal(content.innerHTML, 'Loading...');
    assert.equal(button.disabled, true);
    assert.equal(wrapper.classList.contains('oai-loading'), true);
    assert.equal(url, '/summary');
    assert.equal(options.credentials, 'same-origin');
    assert.equal(options.body, 'ajax=true&_csrf=csrf-token');
    sawLoadingBeforeBackendResponse = true;
  };

  await context.summarizeButtonClick(button);

  assert.equal(sawLoadingBeforeBackendResponse, true);
  assert.equal(content.innerHTML, '<p>Summary</p>');
  assert.equal(button.disabled, false);
});

test('connection test remains available when the summary root is absent', async () => {
  const context = loadScript();
  const listeners = {};
  const status = { textContent: '', dataset: {} };
  const form = {};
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
      assert.equal(selector, 'form');
      return form;
    },
  };
  let request;

  context.document.getElementById = (id) => {
    if (id === 'global') return null;
    if (id === 'oai-test-connection') return button;
    if (id === 'oai-test-connection-status') return status;
    return null;
  };
  context.FormData = class {
    forEach(callback) {
      callback('csrf-token', '_csrf');
      callback('https://api.example.test', 'oai_url');
    }
  };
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
  assert.equal(typeof listeners.click, 'function');
  await listeners.click();

  assert.equal(request.url, '/test-connection');
  assert.match(request.options.body, /_csrf=csrf-token/);
  assert.match(request.options.body, /oai_url=https%3A%2F%2Fapi.example.test/);
  assert.equal(status.textContent, 'Connection successful.');
  assert.equal(status.dataset.state, 'success');
  assert.equal(button.disabled, false);
});
