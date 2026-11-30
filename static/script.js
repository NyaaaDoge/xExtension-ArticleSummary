/**
 * Article Summary Extension - Frontend JavaScript
 * Article Summary Extension - 前端JavaScript
 */

// Initialize summarize buttons when DOM is loaded
// 当DOM加载完成时初始化总结按钮
if (document.readyState && document.readyState !== 'loading') {
  configureSummarizeButtons();
  configureConnectionTest();
} else {
  document.addEventListener('DOMContentLoaded', function () {
    configureSummarizeButtons();
    configureConnectionTest();
  }, false);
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
  
  // Set different states based on statusType
  // 根据statusType设置不同状态
  if (statusType === 1) {
    // Loading state
    // 加载状态
    container.classList.add('oai-loading');
    container.classList.remove('oai-error');
    content.innerHTML = statusMsg;
    button.disabled = true;
  } else if (statusType === 2) {
    // Error state
    // 错误状态
    container.classList.remove('oai-loading');
    container.classList.add('oai-error');
    content.textContent = statusMsg;
    button.disabled = false;
  } else {
    // Success state
    // 成功状态
    container.classList.remove('oai-loading');
    container.classList.remove('oai-error');
    if (statusMsg === 'finish'){
      button.disabled = false;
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
async function summarizeButtonClick(target) {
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
  setOaiState(container, 1, button.dataset.loadingText, null);

  try {
    const response = await fetch(target.dataset.request, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: new URLSearchParams({ ajax: 'true', _csrf: context.csrf }).toString(),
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
    if (typeof event.text === 'string' && event.text !== '') {
      text += event.text;
      setOaiState(container, 0, null, marked.parse(text));
    }
  };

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
  setOaiState(container, 0, 'finish', null);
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
