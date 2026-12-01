const assert = require('node:assert/strict');
const test = require('node:test');
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');
const { spawn, spawnSync } = require('node:child_process');
const { once } = require('node:events');

test('HTTP streaming, SQLite persistence, feed settings and server-side usage protection', { timeout: 30000 }, async (t) => {
  const cache = path.resolve('.phpunit.cache');
  fs.mkdirSync(cache, { recursive: true });
  const directory = fs.mkdtempSync(path.join(cache, 'http-summary-'));
  let mode = 'success';
  let requests = 0;
  let onRequest;
  const provider = http.createServer(async (req, res) => {
    let body = '';
    for await (const chunk of req) body += chunk;
    const input = JSON.parse(body);
    requests++;
    if (onRequest) { onRequest(); onRequest = null; }
    if (!input.stream) {
      res.setHeader('content-type', 'application/json');
      res.end(JSON.stringify({ choices: [{ message: { content: 'OK' } }] }));
      return;
    }
    if (mode === 'http-failure') { res.writeHead(503); res.end('{"error":{"message":"Fixture upstream failed"}}'); return; }
    res.setHeader('content-type', 'text/event-stream');
    if (mode === 'slow') await new Promise((resolve) => setTimeout(resolve, 200));
    res.write('data: {"choices":[{"delta":{"content":"**Saved summary** 中文"}}]}\n\n');
    if (mode !== 'truncated') res.write('data: {"choices":[{"delta":{},"finish_reason":"stop"}]}\n\ndata: [DONE]\n\n');
    res.end();
  });
  provider.listen(0, '127.0.0.1');
  await once(provider, 'listening');
  const children = [];
  t.after(async () => {
    for (const child of children) {
      if (child.exitCode === null) {
        const exited = once(child, 'exit');
        child.kill();
        await exited;
      }
    }
    provider.closeAllConnections();
    await new Promise((resolve) => provider.close(resolve));
    assert.ok(directory.startsWith(cache + path.sep));
    fs.rmSync(directory, { recursive: true, force: true });
  });
  const check = spawnSync('php', ['-r', 'echo extension_loaded("pdo_sqlite") ? "yes" : "no";'], { encoding: 'utf8' });
  const phpOptions = check.stdout === 'yes' ? [] : ['-d', 'extension=pdo_sqlite'];

  async function startPhp() {
    const probe = http.createServer();
    probe.listen(0, '127.0.0.1');
    await once(probe, 'listening');
    const port = probe.address().port;
    await new Promise((resolve) => probe.close(resolve));
    const child = spawn('php', [...phpOptions, '-S', `127.0.0.1:${port}`, path.resolve('tests/http-fixture.php')], {
      windowsHide: true,
      env: { ...process.env, ARTICLE_SUMMARY_TEST_STATE: path.join(directory, 'state.sqlite'),
        ARTICLE_SUMMARY_TEST_LOG: path.join(directory, 'errors.log'),
        ARTICLE_SUMMARY_TEST_PROVIDER: `http://127.0.0.1:${provider.address().port}` },
      stdio: ['ignore', 'ignore', 'pipe']
    });
    children.push(child);
    let errors = '';
    child.stderr.on('data', (chunk) => { errors += chunk; });
    const base = `http://127.0.0.1:${port}`;
    for (let attempt = 0; attempt < 100; attempt++) {
      try {
        if ((await fetch(base + '/health')).ok) return base;
      } catch {}
      if (child.exitCode !== null) throw new Error(errors);
      await new Promise((resolve) => setTimeout(resolve, 30));
    }
    throw new Error('PHP fixture did not start: ' + errors);
  }
  const base = await startPhp();
  const secondBase = await startPhp();
  const post = (url, fields = {}) => fetch(url, { method: 'POST', body: new URLSearchParams({ _csrf: 'fixture-csrf', ...fields }) });
  const summarize = (id, fields = {}, server = base) => post(`${server}/?a=summarize&id=${id}`, fields);
  const state = async () => (await fetch(base + '/state')).json();
  const attrs = (data, id) => JSON.parse(data.entries.find((entry) => entry.id === String(id)).attributes);

  await t.test('anonymous readers cannot change settings or spend the owner\'s API quota with their own CSRF token', async () => {
    const before = await state();
    assert.equal((await fetch(base + '/?a=feedSettings&id=1&anonymous=1')).status, 403);
    assert.equal((await post(base + '/?a=feedSettings&id=1&anonymous=1', { enabled: '1', min_characters: '0' })).status, 403);
    assert.equal((await post(base + '/?a=summarize&id=1&anonymous=1')).status, 403);
    assert.equal((await post(base + '/?a=testConnection&anonymous=1')).status, 403);
    assert.deepEqual(await state(), before);
    assert.equal(requests, 0);
  });

  await t.test('feed settings validate CSRF/ownership and preserve other extension attributes', async () => {
    const initial = await (await fetch(base + '/?a=feedSettings&id=1')).json();
    assert.deepEqual(initial.settings, { enabled: false, min_characters: 0 });
    assert.equal((await post(base + '/?a=feedSettings&id=1', { _csrf: 'wrong', enabled: '1', min_characters: '0' })).status, 403);
    assert.equal((await post(base + '/?a=feedSettings&id=999', { enabled: '1', min_characters: '0' })).status, 404);
    assert.equal((await post(base + '/?a=feedSettings&id=1', { enabled: '1', min_characters: '-1' })).status, 400);
    const saved = await (await post(base + '/?a=feedSettings&id=1', { enabled: '1', min_characters: '1000' })).json();
    assert.equal(saved.success, true);
    assert.equal(JSON.parse((await state()).feed.attributes).digest, true);
    assert.equal(requests, 0);
  });
  await t.test('automatic conditions are checked by the server before any provider call', async () => {
    const response = await summarize(1, { automatic: '1' });
    assert.equal(response.status, 409);
    assert.match((await response.json()).message, /not_eligible/);
    assert.equal(requests, 0);
  });
  let revision;
  await t.test('manual streaming stores one summary and reopening embeds it without an API call', async () => {
    const response = await summarize(1);
    assert.match(response.headers.get('content-type'), /text\/event-stream/);
    const stream = await response.text();
    assert.match(stream, /"saved":true/);
    revision = JSON.parse(stream.split('\n').find((line) => line.includes('"revision"')).slice(6)).revision;
    const data = await state();
    assert.equal(attrs(data, 1).articlesummary_summary, '**Saved summary** 中文');
    assert.equal(attrs(data, 1).other_extension, 'original');
    assert.equal(data.entries[0].content, '<p>Article body 字字字</p>');
    assert.equal(data.entries[0].is_read, 1);
    assert.equal(data.entries[0].is_favorite, 1);
    const html = await (await fetch(base + '/render?id=1')).text();
    assert.match(html, /oai-summary-source/);
    assert.match(html, /\*\*Saved summary\*\*/);
    assert.match(await (await summarize(1)).text(), /"saved":true/);
    assert.equal(requests, 1);
    assert.equal((await state()).usage, null);
  });
  await t.test('failed and truncated regeneration keeps the old saved summary', async () => {
    for (const failure of ['http-failure', 'truncated']) {
      mode = failure;
      const stream = await (await summarize(1, { regenerate: '1', revision })).text();
      assert.match(stream, /"error":/);
      assert.doesNotMatch(stream, /"saved":true/);
      assert.equal(attrs(await state(), 1).articlesummary_summary, '**Saved summary** 中文');
    }
    const errors = (await state()).errors;
    assert.ok(errors.some((message) => message.includes('[ArticleSummary] Summary API request failed')), JSON.stringify(errors));
    assert.ok(errors.every((message) => !message.includes('fixture-key')));
    mode = 'success';
  });
  await t.test('stale regeneration requests reuse the newer revision instead of repeating API usage', async () => {
    const before = requests;
    assert.match(await (await summarize(1, { regenerate: '1', revision: 'stale' })).text(), /"saved":true/);
    assert.equal(requests, before);
  });
  await t.test('daily automatic quota counts upstream failures but excludes manual and cache hits', async () => {
    await post(base + '/?a=feedSettings&id=1', { enabled: '1', min_characters: '0' });
    assert.match(await (await summarize(2, { automatic: '1' })).text(), /"saved":true/);
    mode = 'http-failure';
    assert.match(await (await summarize(3, { automatic: '1' })).text(), /"error":/);
    mode = 'success';
    const before = requests;
    assert.match(await (await summarize(4, { automatic: '1' })).text(), /daily_limit/);
    assert.equal(requests, before);
    assert.match(await (await summarize(2, { automatic: '1' })).text(), /"saved":true/);
    assert.equal(requests, before);
    assert.match(await (await summarize(4)).text(), /"saved":true/);
    assert.equal((await state()).usage.count, 2);
  });
  await t.test('two server processes cannot generate the same article concurrently', async () => {
    mode = 'slow';
    const started = new Promise((resolve) => { onRequest = resolve; });
    const first = summarize(10);
    await started;
    const before = requests;
    const second = await summarize(10, {}, secondBase);
    assert.equal(second.status, 409);
    assert.match((await second.json()).message, /busy/);
    assert.equal(requests, before);
    assert.match(await (await first).text(), /"saved":true/);
    mode = 'success';
  });
  await t.test('different articles that shared a former lock stripe generate independently', async () => {
    mode = 'slow';
    const started = new Promise((resolve) => { onRequest = resolve; });
    const first = summarize(7);
    await started;
    const second = await summarize(9, {}, secondBase);
    assert.equal(second.status, 200);
    assert.match(await second.text(), /"saved":true/);
    assert.match(await (await first).text(), /"saved":true/);
    mode = 'success';
    const locks = fs.readdirSync(path.join(directory, 'users/test-user')).filter((name) => name.startsWith('.articlesummary-request-'));
    assert.deepEqual(locks, []);
  });
  await t.test('deleted articles lose their summary and missing/CSRF-invalid requests never call the provider', async () => {
    await post(base + '/delete', { id: '1' });
    const before = requests;
    assert.equal((await summarize(1)).status, 404);
    assert.equal((await summarize(5, { _csrf: 'wrong' })).status, 403);
    assert.equal((await fetch(base + '/?a=summarize&id=5')).status, 405);
    assert.equal((await state()).entries.some((entry) => entry.id === '1'), false);
    assert.equal(requests, before);
  });
  await t.test('server-side connection test remains functional', async () => {
    const response = await post(base + '/?a=testConnection');
    assert.equal(response.status, 200);
    assert.equal((await response.json()).success, true);
  });
});
