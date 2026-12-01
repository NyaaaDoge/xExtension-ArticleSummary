/**
 * Article Summary Extension - Frontend JavaScript
 * Article Summary Extension - 前端JavaScript
 */

// Initialize summarize buttons when DOM is loaded
// 当DOM加载完成时初始化总结按钮
if (document.readyState && document.readyState !== 'loading') {
  configureSummarizeButtons();
  configureConnectionTest();
  initializeSavedSummaries(document);
  configureFeedSummarySettings();
} else {
  document.addEventListener('DOMContentLoaded', function () {
    configureSummarizeButtons();
    configureConnectionTest();
    initializeSavedSummaries(document);
    configureFeedSummarySettings();
  }, false);
}

// Native events cover keyboard navigation, reader mode, pagination and the subscription slider.
document.addEventListener('freshrss:openArticle', handleSummaryArticleOpen);
document.addEventListener('freshrss:load-more', () => initializeSavedSummaries(document));
document.addEventListener('freshrss:slider-load', configureFeedSummarySettings, true);

function escapeSummaryHtml(text) {
  return String(text).replace(/[&<>"']/g, (character) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[character]);
}

function renderSummaryMarkdown(text) {
  // Model output is untrusted. Reuse marked, disable raw HTML, and allow only safe link schemes.
  const renderer = new marked.Renderer();
  renderer.html = (token) => escapeSummaryHtml(token.text);
  renderer.link = function (token) {
    const label = this.parser.parseInline(token.tokens);
    if (!/^(https?:|mailto:)/i.test(token.href)) return label;
    return '<a href="' + escapeSummaryHtml(token.href) + '" rel="noreferrer noopener">' + label + '</a>';
  };
  renderer.image = (token) => escapeSummaryHtml(token.text);
  return marked.parse(text, { renderer });
}

function initializeSavedSummaries(root) {
  root.querySelectorAll('.oai-summary-source').forEach((source) => {
    const container = source.closest('.oai-summary-wrap');
    container.oaiSavedSummary = source.textContent;
    container.querySelector('.oai-summary-content').innerHTML = renderSummaryMarkdown(source.textContent);
  });
}

function handleSummaryArticleOpen(event) {
  const article = event.target;
  if (!article.querySelector) return;
  initializeSavedSummaries(article);
  const container = article.querySelector('.oai-summary-wrap');
  if (!container || container.dataset.automatic !== '1' || container.dataset.saved === '1'
    || container.oaiAutoAttempted || container.classList.contains('oai-loading')) return;
  container.oaiAutoAttempted = true;
  summarizeButtonClick(container.querySelector('.oai-summary-btn'), true);
}

/**
 * Configure event listeners for summarize buttons
 * 为总结按钮配置事件监听器
 */
function configureSummarizeButtons() {
  const globalElement = document.getElementById('global');
  if (!globalElement) return;

  globalElement.addEventListener('click', function (e) {
    for (var target = e.target; target && target != this; target = target.parentNode) {
      // Handle summarize button click
      // 处理总结按钮点击
      if (target.matches('.oai-summary-btn')) {
        e.preventDefault();
        e.stopPropagation();
        if (target.dataset.request) {
          summarizeButtonClick(target);
        }
        break;
      }
    }
  }, false);
}

/**
 * Set the state of the AI summary component
 * 设置AI总结组件的状态
 * 
 * @param {HTMLElement} container - The summary container element
 * @param {number} statusType - Status type: 1=loading, 2=error, 0=success
 * @param {string} statusMsg - Status message to display
 * @param {string} summaryText - Summary text to display when completed
 */
function setOaiState(container, statusType, statusMsg, summaryText) {
  const button = container.querySelector('.oai-summary-btn');
  const content = container.querySelector('.oai-summary-content');
  const status = container.querySelector('.oai-summary-status') || content;
  
  // Set different states based on statusType
  // 根据statusType设置不同状态
  if (statusType === 1) {
    // Loading state
    // 加载状态
    container.classList.add('oai-loading');
    container.classList.remove('oai-error');
    status.textContent = statusMsg;
    button.disabled = true;
  } else if (statusType === 2) {
    // Error state
    // 错误状态
    container.classList.remove('oai-loading');
    container.classList.add('oai-error');
    status.textContent = statusMsg;
    button.disabled = false;
  } else {
    // Success state
    // 成功状态
    container.classList.remove('oai-error');
    if (statusMsg === 'finish'){
      container.classList.remove('oai-loading');
      button.disabled = false;
      status.textContent = '';
    }
  }

  // Update content with summary text if provided
  // Note: summaryText from marked.parse() is already HTML, no need to convert newlines
  if (summaryText) {
    content.innerHTML = summaryText;
  }
}

/**
 * Handle summarize button click event
 * 处理总结按钮点击事件
 * 
 * @param {HTMLElement} target - The clicked button element
 */
async function summarizeButtonClick(target, automatic = false) {
  var container = target.closest
    ? target.closest('.oai-summary-wrap')
    : findSummaryContainer(target);
  if (!container) {
    return;
  }
  if (container.classList.contains('oai-loading')) {
    return;
  }

  const button = container.querySelector('.oai-summary-btn');
  initializeSavedSummaries(container);
  setOaiState(container, 1, button.dataset.loadingText, null);

  try {
    const body = new URLSearchParams({ ajax: 'true', _csrf: context.csrf });
    if (automatic) body.set('automatic', '1');
    else if (container.dataset.saved === '1') {
      body.set('regenerate', '1');
      body.set('revision', container.dataset.revision || '');
    }
    const response = await fetch(target.dataset.request, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
      credentials: 'same-origin'
    });
    const contentType = (response.headers.get('content-type') || '').toLowerCase();
    if (!response.ok || !contentType.includes('text/event-stream')) {
      const result = await response.json().catch(() => ({}));
      throw new Error(result.message || button.dataset.requestFailedText || 'Request Failed');
    }
    await consumeSummaryStream(response, container);
  } catch (error) {
    console.error(error);
    if (automatic) container.oaiAutoAttempted = false;
    container.querySelector('.oai-summary-content').innerHTML = container.oaiSavedSummary
      ? renderSummaryMarkdown(container.oaiSavedSummary) : '';
    setOaiState(container, 2, error.message || 'Request Failed', null);
  }
}

async function consumeSummaryStream(response, container) {
  if (!response.body) {
    throw new Error('The server did not return a readable response stream.');
  }
  const reader = response.body.getReader();
  const decoder = new TextDecoder('utf-8');
  let buffer = '';
  let text = '';
  let finished = false;
  let saved = false;
  let revision = '';

  const consumeFrame = (frame) => {
    const data = frame.split(/\r?\n/)
      .filter((line) => line.startsWith('data:'))
      .map((line) => line.slice(5).trimStart())
      .join('\n');
    if (!data) return;
    if (data === '[DONE]') {
      finished = true;
      return;
    }
    let event;
    try {
      event = JSON.parse(data);
    } catch (error) {
      throw new Error('The server returned an invalid summary event.');
    }
    if (event.error) {
      throw new Error(event.error);
    }
    if (event.saved === true) {
      saved = true;
      revision = event.revision || '';
    }
    if (typeof event.text === 'string' && event.text !== '') {
      text += event.text;
      setOaiState(container, 0, null, renderSummaryMarkdown(text));
    }
  };

  try {
    while (true) {
      const chunk = await reader.read();
      if (chunk.done) break;
      buffer += decoder.decode(chunk.value, { stream: true });
      let separator;
      while ((separator = buffer.search(/\r?\n\r?\n/)) !== -1) {
        const frame = buffer.slice(0, separator);
        const delimiter = buffer.slice(separator).match(/^\r?\n\r?\n/)[0];
        buffer = buffer.slice(separator + delimiter.length);
        consumeFrame(frame);
        if (finished) break;
      }
      if (finished) break;
    }
    buffer += decoder.decode();
    if (!finished && buffer.trim() !== '') consumeFrame(buffer);
    if (!finished) {
      throw new Error('The summary stream ended unexpectedly.');
    }
    if (!saved || !text.trim()) throw new Error('The summary was not saved. Please try again.');
    container.oaiSavedSummary = text;
    container.dataset.saved = '1';
    container.dataset.revision = revision;
    const button = container.querySelector('.oai-summary-btn');
    button.textContent = button.dataset.regenerateText || button.dataset.summarizeText;
    setOaiState(container, 0, 'finish', null);
  } finally {
    if (!finished && reader.cancel) await reader.cancel().catch(() => {});
    if (reader.releaseLock) reader.releaseLock();
  }
}

function configureFeedSummarySettings() {
  const config = typeof context !== 'undefined' && context.extensions && context.extensions.ArticleSummary;
  if (!config) return;
  // A full feed settings page and a slider can coexist, including duplicate native root IDs.
  document.querySelectorAll('#feed_update').forEach((root) => configureFeedSummaryForm(root, config));
}

async function configureFeedSummaryForm(root, config) {
  const form = root.querySelector('form');
  if (!form || form.querySelector('.oai-feed-settings')) return;

  const labels = config.labels;
  const fieldset = document.createElement('fieldset');
  fieldset.className = 'oai-feed-settings';
  const legend = fieldset.appendChild(document.createElement('legend'));
  legend.textContent = labels.title;
  const status = fieldset.appendChild(document.createElement('p'));
  status.setAttribute('role', 'status');
  status.setAttribute('aria-live', 'polite');
  status.textContent = labels.loading;
  let actions = form.querySelector('.form-actions');
  while (actions && actions.parentNode !== form) actions = actions.parentNode;
  form.insertBefore(fieldset, actions);

  // Until loaded, leave the native form alone and never overwrite saved AI settings with defaults.
  let ready = false;
  let saving = false;
  let resubmitting = false;
  let enabled;
  let minimum;
  const url = new URL(config.feedSettingsUrl, document.baseURI);
  url.searchParams.set('id', root.dataset.feedId);

  form.addEventListener('submit', async (event) => {
    if (resubmitting) { resubmitting = false; return; }
    if (!ready) return;
    // Preview, refresh, truncate and delete buttons use separate native actions.
    if (event.submitter && event.submitter.hasAttribute('formaction')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    if (saving) return;
    if (!minimum.reportValidity()) return;
    saving = true;
    status.textContent = labels.saving;
    try {
      const body = new URLSearchParams({
        _csrf: context.csrf, enabled: enabled.checked ? '1' : '0', min_characters: minimum.value
      });
      const response = await fetch(url.href, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' }, body: body.toString()
      });
      const result = await response.json();
      if (!response.ok || !result.success) throw new Error(result.message || labels.save_failed);
      if (form.isConnected) {
        resubmitting = true;
        form.requestSubmit(event.submitter || undefined);
      }
    } catch (error) {
      status.textContent = error.message || labels.save_failed;
    } finally {
      saving = false;
    }
  }, true);

  try {
    const response = await fetch(url.href, { credentials: 'same-origin' });
    const result = await response.json();
    if (!response.ok || !result.success) throw new Error(labels.load_failed);
    const group = fieldset.appendChild(document.createElement('div'));
    group.className = 'form-group';
    const name = group.appendChild(document.createElement('div'));
    name.className = 'group-name';
    name.textContent = labels.title;
    const controls = group.appendChild(document.createElement('div'));
    controls.className = 'group-controls';
    const enableLabel = controls.appendChild(document.createElement('label'));
    enabled = enableLabel.appendChild(document.createElement('input'));
    enabled.type = 'checkbox';
    enabled.defaultChecked = enabled.checked = result.settings.enabled;
    enabled.dataset.leaveValidation = String(Number(enabled.checked));
    enableLabel.appendChild(document.createTextNode(' ' + labels.enabled));
    const minLabel = controls.appendChild(document.createElement('label'));
    minLabel.textContent = labels.minimum + ' ';
    minimum = minLabel.appendChild(document.createElement('input'));
    minimum.type = 'number';
    minimum.min = '0';
    minimum.step = '1';
    minimum.required = true;
    minimum.defaultValue = minimum.value = String(result.settings.min_characters);
    minimum.dataset.leaveValidation = minimum.value;
    const help = controls.appendChild(document.createElement('p'));
    help.className = 'help';
    help.textContent = labels.minimum_help;
    const warning = controls.appendChild(document.createElement('p'));
    warning.className = 'alert alert-warn';
    warning.textContent = labels.warning;
    ready = true;
    status.textContent = '';
  } catch (error) {
    status.textContent = labels.load_failed;
  }
}

function findSummaryContainer(target) {
  for (var element = target; element; element = element.parentNode) {
    if (element.matches && element.matches('.oai-summary-wrap')) {
      return element;
    }
  }

  return null;
}

function configureConnectionTest() {
  // The FreshRSS slider inserts configuration forms after the page has loaded.
  // FreshRSS 侧栏会在页面加载完成后才插入配置表单。
  document.addEventListener('click', handleConnectionTestClick, false);
}

function handleConnectionTestClick(event) {
  const button = event.target.closest && event.target.closest('#oai-test-connection');
  if (!button || button.disabled) return;
  event.preventDefault();
  return testConnection(button);
}

async function testConnection(button) {
  const form = button.closest('form');
  const status = document.getElementById('oai-test-connection-status');
  if (!form || !status) return;

  const originalText = button.textContent;
  button.disabled = true;
  button.textContent = button.dataset.runningText || 'Testing…';
  status.textContent = '';
  status.dataset.state = '';

  try {
    const body = new URLSearchParams();
    new FormData(form).forEach((value, name) => body.append(name, String(value)));
    const response = await fetch(button.dataset.testUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
      credentials: 'same-origin'
    });
    const result = await response.json().catch(() => ({}));
    if (!response.ok || !result.success) {
      throw new Error(result.message || 'Connection test failed.');
    }
    status.textContent = button.dataset.successText || result.message || 'Connection successful.';
    status.dataset.state = 'success';
  } catch (error) {
    status.textContent = error.message || 'Connection test failed.';
    status.dataset.state = 'error';
  } finally {
    button.disabled = false;
    button.textContent = originalText;
  }
}
