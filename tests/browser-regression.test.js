const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const { spawn } = require('node:child_process');
const { once } = require('node:events');

test('real browser handles cached summaries, native open events and dynamic feed settings forms', { timeout: 30000 }, async (t) => {
  const browser = process.env.ARTICLE_SUMMARY_BROWSER || [
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    'C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/chromium', '/usr/bin/chromium-browser'
  ].find((candidate) => fs.existsSync(candidate));
  if (!browser) { t.skip('Set ARTICLE_SUMMARY_BROWSER to a Chromium/Edge executable.'); return; }
  const cache = path.resolve('.phpunit.cache');
  fs.mkdirSync(cache, { recursive: true });
  const directory = fs.mkdtempSync(path.join(cache, 'browser-summary-'));
  const script = async function () {
    const results = [];
    const check = (value, message) => { if (!value) throw new Error(message); results.push(message); };
    const waitFor = async (condition) => {
      for (let i = 0; i < 100; i++) {
        if (condition()) return;
        await new Promise((resolve) => setTimeout(resolve, 5));
      }
      throw new Error('Timed out waiting for browser state.');
    };
    try {
      await new Promise((resolve) => setTimeout(resolve, 0));
      check(requests.length === 0, 'Initial list loading makes no model requests');
      check(document.querySelector('#cached strong').textContent === 'Saved', 'Saved Markdown renders after page load');
      check(!document.querySelector('#cached img') && !window.xss, 'Cached model HTML is inert');
      const article = document.querySelector('#eligible');
      article.dispatchEvent(new Event('freshrss:openArticle', { bubbles: true }));
      article.dispatchEvent(new Event('freshrss:openArticle', { bubbles: true }));
      await waitFor(() => article.querySelector('.oai-summary-wrap').dataset.saved === '1');
      check(requests.filter((request) => request.url.includes('/summary')).length === 1, 'Repeated open events send only one automatic request');
      check(new URLSearchParams(requests[0].body).get('automatic') === '1', 'Automatic trigger is explicitly marked');
      check(article.querySelector('button').textContent === 'Regenerate', 'Successful summary offers manual regeneration');

      const slider = document.getElementById('slider');
      const openSlider = async () => {
        slider.innerHTML = '<div id="feed_update" data-feed-id="1"><h1>Example feed</h1><form><fieldset><legend>Feed information</legend><label>Name <input name="name" value="Example feed"></label><div class="form-actions"><button type="submit">Save</button><button type="reset">Cancel</button><button type="submit" formaction="/preview" formtarget="_blank">Preview</button></div></fieldset></form></div>';
        slider.dispatchEvent(new Event('freshrss:slider-load'));
        const form = slider.querySelector('form');
        await waitFor(() => form.querySelector('.oai-feed-settings input[type=number]') || form.textContent.includes('Load failed'));
        return form;
      };
      let form = await openSlider();
      check(form.querySelectorAll('.oai-feed-settings').length === 1, 'Non-bubbling slider event inserts exactly one settings section');
      check(form.textContent.includes('High API usage warning'), 'Usage warning is visible next to automation controls');
      const checkbox = form.querySelector('.oai-feed-settings input[type=checkbox]');
      const minimum = form.querySelector('.oai-feed-settings input[type=number]');
      check(checkbox.checked && minimum.value === '400', 'Existing feed settings load into the native form');
      checkbox.checked = false;
      minimum.value = '123';
      form.querySelector('button[type=reset]').click();
      check(checkbox.checked && minimum.value === '400' && minimum.checkValidity(), 'Native Cancel restores loaded settings instead of clearing the required minimum');
      check(checkbox.dataset.leaveValidation === '1' && minimum.dataset.leaveValidation === '400', 'AI controls participate in native unsaved-change detection');
      checkbox.checked = false;
      minimum.value = '500';
      let previews = 0;
      form.addEventListener('submit', (event) => {
        if (event.submitter && event.submitter.hasAttribute('formaction')) { event.preventDefault(); previews++; }
      });
      const requestsBeforePreview = requests.length;
      saveFails = true;
      form.requestSubmit(form.querySelector('button[formaction]'));
      await Promise.resolve();
      check(previews === 1 && requests.length === requestsBeforePreview, 'Preview keeps its original submitter and does not save AI settings even when the AI endpoint fails');
      checkbox.checked = false;
      minimum.value = '500';
      let nativeSubmissions = 0;
      form.addEventListener('submit', (event) => { event.preventDefault(); nativeSubmissions++; });
      form.requestSubmit(form.querySelector('button'));
      await waitFor(() => form.textContent.includes('Save failed'));
      check(nativeSubmissions === 0 && minimum.value === '500', 'Save errors retain inputs and prevent premature native submission');
      saveFails = false;
      form.requestSubmit(form.querySelector('button'));
      await waitFor(() => nativeSubmissions === 1);
      const lastSave = requests.filter((request) => request.url.includes('/feed-settings') && request.method === 'POST').at(-1);
      const fields = new URLSearchParams(lastSave.body);
      check(fields.get('enabled') === '0' && fields.get('min_characters') === '500' && fields.get('_csrf') === 'browser-csrf', 'Form saves exact settings with CSRF before the native submit');
      check(nativeSubmissions === 1, 'Original native form resumes exactly once');

      form = await openSlider();
      check(form.querySelectorAll('.oai-feed-settings').length === 1, 'Reopening the slider initializes a fresh form without duplicate sections');
      slider.dispatchEvent(new Event('freshrss:slider-load'));
      check(form.querySelectorAll('.oai-feed-settings').length === 1, 'Repeated slider events do not duplicate the section');
      const fullPage = document.createElement('div');
      fullPage.innerHTML = '<div id="feed_update" data-feed-id="1"><form><fieldset><legend>Full-page feed settings</legend><div class="form-actions"><button type="submit">Save</button></div></fieldset></form></div>';
      document.body.prepend(fullPage);
      slider.dispatchEvent(new Event('freshrss:slider-load'));
      await waitFor(() => fullPage.querySelector('.oai-feed-settings input[type=number]'));
      check(form.querySelectorAll('.oai-feed-settings').length === 1 && fullPage.querySelectorAll('.oai-feed-settings').length === 1, 'Full-page and slider settings coexist despite duplicate native root IDs');
      fullPage.remove();
      loadFails = true;
      form = await openSlider();
      let otherSettingsSaved = false;
      form.addEventListener('submit', (event) => { event.preventDefault(); otherSettingsSaved = true; });
      const savesBefore = requests.filter((request) => request.method === 'POST').length;
      form.requestSubmit(form.querySelector('button'));
      check(otherSettingsSaved && requests.filter((request) => request.method === 'POST').length === savesBefore, 'Failed settings loads allow other native fields to save without overwriting AI preferences');
      loadFails = false;

      slider.innerHTML = '<form><button type="button" id="oai-test-connection" data-test-url="/test-connection" data-success-text="Connected">Test connection</button><span id="oai-test-connection-status"></span></form>';
      document.getElementById('oai-test-connection').click();
      await waitFor(() => document.getElementById('oai-test-connection-status').textContent === 'Connected');
      check(true, 'Dynamically inserted connection test still works');
      await openSlider();
      const output = document.getElementById('test-results');
      output.dataset.state = 'passed';
      output.textContent = JSON.stringify({ checks: results.length, results });
    } catch (error) {
      const output = document.getElementById('test-results');
      output.dataset.state = 'failed';
      output.textContent = error.stack || error.message;
    }
  };
  const html = `<!doctype html><meta charset="utf-8"><title>ArticleSummary browser regression</title>
    <link rel="stylesheet" href="/style.css"><style>body{font:16px system-ui;margin:32px;max-width:850px}fieldset{margin:16px 0;padding:16px}legend{font-weight:600}.form-group{display:flex;gap:20px}.group-name{min-width:150px}.alert-warn{padding:12px;border-left:4px solid #b98015;background:#fff7e6}input{font:inherit;padding:6px}button{padding:8px 16px}#test-results{white-space:pre-wrap;font-size:12px}</style>
    <div id="global"><article id="cached" class="flux"><div class="oai-summary-wrap" data-saved="1" data-automatic="1"><button class="oai-summary-btn">Regenerate</button><p class="oai-summary-status"></p><div class="oai-summary-content"><pre class="oai-summary-source">**Saved** &lt;img src=x onerror="window.xss=true"&gt;</pre></div></div></article>
    <article id="eligible" class="flux"><div class="oai-summary-wrap" data-saved="0" data-automatic="1"><button class="oai-summary-btn" data-request="/summary" data-loading-text="Loading" data-regenerate-text="Regenerate">AI summary</button><p class="oai-summary-status"></p><div class="oai-summary-content"></div></div></article></div><div id="slider"></div><pre id="test-results" data-state="running"></pre>
    <script>var requests=[],saveFails=false,loadFails=false;var context={csrf:'browser-csrf',extensions:{ArticleSummary:{feedSettingsUrl:'/feed-settings',labels:{title:'AI article summaries',enabled:'Automatically summarize when opened',minimum:'Minimum visible characters',minimum_help:'0 means no minimum; saved summaries are reused.',warning:'High API usage warning: enabling this may incur high costs.',loading:'Loading settings',load_failed:'Load failed; existing settings are unchanged.',saving:'Saving settings',save_failed:'Save failed'}}}};
    window.fetch=async function(url,options={}){requests.push({url:String(url),method:options.method||'GET',body:options.body});if(String(url).includes('/summary'))return new Response('data: {"text":"**Generated** summary"}\\n\\ndata: {"saved":true,"revision":"new"}\\n\\ndata: [DONE]\\n\\n'.replaceAll('\\\\n','\\n'),{headers:{'content-type':'text/event-stream'}});if(String(url).includes('/test-connection'))return Response.json({success:true});if(options.method==='POST'){return Response.json({success:!saveFails,message:'Save failed'},{status:saveFails?500:200});}if(loadFails)return Response.json({success:false},{status:500});return Response.json({success:true,settings:{enabled:true,min_characters:400}});};</script>
    <script src="/marked.js"></script><script src="/script.js"></script><script>document.addEventListener('DOMContentLoaded',${script.toString()});</script>`;
  const server = http.createServer((req, res) => {
    if (req.url === '/') { res.setHeader('content-type', 'text/html; charset=utf-8'); res.end(html); return; }
    const file = { '/script.js': 'static/script.js', '/marked.js': 'static/marked.js', '/style.css': 'static/style.css' }[req.url];
    if (!file) { res.writeHead(404); res.end(); return; }
    res.setHeader('content-type', file.endsWith('.css') ? 'text/css' : 'text/javascript');
    res.end(fs.readFileSync(file));
  });
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  t.after(async () => {
    server.closeAllConnections();
    await new Promise((resolve) => server.close(resolve));
    assert.ok(directory.startsWith(cache + path.sep));
    fs.rmSync(directory, { recursive: true, force: true, maxRetries: 10, retryDelay: 100 });
  });
  const child = spawn(browser, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
    '--disable-background-networking', '--disable-extensions', '--window-size=1280,1200',
    '--user-data-dir=' + path.join(directory, 'profile'), '--virtual-time-budget=6000', '--dump-dom',
    '--screenshot=' + path.join(cache, 'articlesummary-browser.png'), `http://127.0.0.1:${server.address().port}/`], { windowsHide: true });
  let output = '';
  let errors = '';
  child.stdout.on('data', (chunk) => { output += chunk; });
  child.stderr.on('data', (chunk) => { errors += chunk; });
  const [code] = await once(child, 'exit');
  assert.equal(code, 0, errors);
  const result = output.match(/<pre id="test-results" data-state="([^"]+)">([\s\S]*?)<\/pre>/);
  assert.ok(result, output);
  assert.equal(result[1], 'passed', result[2]);
  const data = JSON.parse(result[2].replaceAll('&amp;', '&').replaceAll('&lt;', '<').replaceAll('&gt;', '>'));
  assert.ok(data.checks >= 15);
  console.log(`Browser DOM checks: ${data.checks} passed.`);
});
