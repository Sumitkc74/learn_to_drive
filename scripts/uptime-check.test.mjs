// Tests for scripts/uptime-check.mjs — no dependencies, local servers only.
// Run: node --test scripts/uptime-check.test.mjs
import assert from 'node:assert/strict';
import { execFile } from 'node:child_process';
import { mkdtemp, readFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';
import { promisify } from 'node:util';

import {
  buildAlertPayload, checkOnce, decideAlert, normalizeHealthUrl, parseArgs, runCheck,
} from './uptime-check.mjs';

const exec = promisify(execFile);
const script = new URL('./uptime-check.mjs', import.meta.url).pathname;

async function serve(handler) {
  const server = createServer(handler);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  return { server, url: `http://127.0.0.1:${server.address().port}` };
}

test('normalizeHealthUrl appends /healthz to a base URL, keeps a probe URL', () => {
  assert.equal(normalizeHealthUrl('https://example.com'), 'https://example.com/healthz');
  assert.equal(normalizeHealthUrl('https://example.com/'), 'https://example.com/healthz');
  assert.equal(normalizeHealthUrl('https://example.com/healthz'), 'https://example.com/healthz');
  assert.throws(() => normalizeHealthUrl('ftp://example.com'), /http\(s\)/);
});

test('parseArgs reads env, validates ranges and unknown options', () => {
  const opts = parseArgs([], { UPTIME_URL: 'https://example.com', UPTIME_FAILURE_THRESHOLD: '3' });
  assert.equal(opts.url, 'https://example.com/healthz');
  assert.equal(opts.threshold, 3);
  assert.throws(() => parseArgs(['--threshold', '0'], {}), /between 1 and 10/);
  assert.throws(() => parseArgs(['--watch', '5'], {}), /between 30 and/);
  assert.throws(() => parseArgs(['--nope'], {}), /Unknown option/);
  assert.throws(() => parseArgs(['--test-alert'], {}), /needs a webhook/);
  // HEALTH_URL is a legacy alias; UPTIME_URL wins when both are set.
  assert.equal(parseArgs([], { HEALTH_URL: 'https://legacy.example' }).url,
    'https://legacy.example/healthz');
  assert.equal(parseArgs([], {
    UPTIME_URL: 'https://new.example', HEALTH_URL: 'https://legacy.example',
  }).url, 'https://new.example/healthz');
  const confirmed = parseArgs(['--attempts', '2', '--retry-delay-ms', '60000'], {});
  assert.equal(confirmed.attempts, 2);
  assert.equal(confirmed.retryDelayMs, 60_000);
  assert.throws(() => parseArgs(['--attempts', '0'], {}), /between 1 and 5/);
});

test('checkOnce: ok only on 200 with {"status":"ok"}', async (t) => {
  let mode = 'ok';
  const { server, url } = await serve((req, res) => {
    if (mode === 'ok') { res.writeHead(200, { 'content-type': 'application/json' }); res.end('{"status":"ok"}'); }
    else if (mode === 'error') { res.writeHead(503); res.end('{"status":"error"}'); }
    else { res.writeHead(200); res.end('<html>maintenance</html>'); }
  });
  t.after(() => server.close());
  assert.equal((await checkOnce({ url: `${url}/healthz` })).ok, true);
  mode = 'error';
  const down = await checkOnce({ url: `${url}/healthz` });
  assert.equal(down.ok, false);
  assert.equal(down.httpStatus, 503);
  mode = 'html';
  assert.equal((await checkOnce({ url: `${url}/healthz` })).ok, false);
});

test('checkOnce: timeout and unreachable host are down, not exceptions', async (t) => {
  const { server, url } = await serve(() => { /* never answers */ });
  t.after(() => server.close());
  const slow = await checkOnce({ url: `${url}/healthz`, timeoutMs: 150 });
  assert.equal(slow.ok, false);
  assert.equal(slow.httpStatus, null);
  const refused = await checkOnce({ url: 'http://127.0.0.1:1/healthz', timeoutMs: 1_000 });
  assert.equal(refused.ok, false);
});

test('decideAlert: alerts once at threshold, once on recovery', () => {
  const url = 'https://example.com/healthz';
  const down = { url, ok: false, checkedAt: 't1', error: 'x' };
  const up = { url, ok: true, checkedAt: 't2', error: null };
  let r = decideAlert(null, down, 2);
  assert.equal(r.alert, null);
  r = decideAlert(r.state, down, 2);
  assert.equal(r.alert, 'down');
  r = decideAlert(r.state, down, 2);
  assert.equal(r.alert, null, 'no repeat down alert');
  assert.equal(r.state.consecutiveFailures, 3);
  r = decideAlert(r.state, up, 2);
  assert.equal(r.alert, 'recovery');
  r = decideAlert(r.state, up, 2);
  assert.equal(r.alert, null);
  // A state file from a different target never carries failures over.
  r = decideAlert({ url: 'https://other.example/healthz', status: 'down', consecutiveFailures: 9, alerted: true }, down, 2);
  assert.equal(r.state.consecutiveFailures, 1);
  assert.equal(r.alert, null);
});

test('runCheck with state file: threshold, webhook payload, recovery, no secret leak', async (t) => {
  let healthy = false;
  const site = await serve((req, res) => {
    res.writeHead(healthy ? 200 : 503, { 'content-type': 'application/json' });
    res.end(healthy ? '{"status":"ok"}' : '{"status":"error"}');
  });
  const received = [];
  const hook = await serve(async (req, res) => {
    let body = '';
    for await (const chunk of req) body += chunk;
    received.push({ auth: req.headers.authorization, payload: JSON.parse(body) });
    res.writeHead(204); res.end();
  });
  t.after(() => { site.server.close(); hook.server.close(); });

  const dir = await mkdtemp(join(tmpdir(), 'uptime-check-'));
  const opts = {
    url: `${site.url}/healthz`, timeoutMs: 2_000, threshold: 2,
    stateFile: join(dir, 'state.json'),
    webhook: `${hook.url}/secret-hook-path`, webhookToken: 'test-token-value',
  };

  let run = await runCheck(opts);
  assert.equal(run.exitCode, 1);
  assert.equal(run.alert, null, 'first failure is below threshold');
  run = await runCheck(opts);
  assert.equal(run.alert, 'down');
  assert.equal(run.alertDelivered, true);
  run = await runCheck(opts);
  assert.equal(run.alert, null, 'still down: no second alert');
  healthy = true;
  run = await runCheck(opts);
  assert.equal(run.exitCode, 0);
  assert.equal(run.alert, 'recovery');

  assert.equal(received.length, 2);
  assert.equal(received[0].auth, 'Bearer test-token-value');
  assert.equal(received[0].payload.event, 'uptime.down');
  assert.equal(received[0].payload.consecutive_failures, 2);
  assert.equal(received[1].payload.event, 'uptime.recovery');
  const everything = JSON.stringify(received.map((r) => r.payload))
    + await readFile(opts.stateFile, 'utf8');
  assert.ok(!everything.includes('test-token-value'), 'token never in payload/state');
  assert.ok(!everything.includes('secret-hook-path'), 'webhook URL never in payload/state');
});

test('runCheck: failed webhook delivery is retried on the next run', async (t) => {
  const site = await serve((req, res) => { res.writeHead(503); res.end('{"status":"error"}'); });
  let hookOk = false;
  const hook = await serve((req, res) => { res.writeHead(hookOk ? 200 : 500); res.end(); });
  t.after(() => { site.server.close(); hook.server.close(); });
  const dir = await mkdtemp(join(tmpdir(), 'uptime-check-'));
  const opts = {
    url: `${site.url}/healthz`, timeoutMs: 2_000, threshold: 1,
    stateFile: join(dir, 'state.json'), webhook: hook.url, webhookToken: null,
  };
  let run = await runCheck(opts);
  assert.equal(run.alert, 'down');
  assert.equal(run.alertDelivered, false);
  assert.match(run.alertError, /HTTP 500/);
  hookOk = true;
  run = await runCheck(opts);
  assert.equal(run.alert, 'down', 'retried because the owner was never told');
  assert.equal(run.alertDelivered, true);
});

test('buildAlertPayload is chat-readable and structured', () => {
  const payload = buildAlertPayload('down',
    { url: 'https://example.com/healthz', checkedAt: 't', httpStatus: 503, latencyMs: 12, error: 'boom' },
    { consecutiveFailures: 2 });
  assert.match(payload.text, /DOWN/);
  assert.equal(payload.content, payload.text);
  assert.equal(payload.event, 'uptime.down');
});

test('runCheck --attempts 2: one transient failure never alerts, two do', async (t) => {
  let failuresLeft = 1;
  const site = await serve((req, res) => {
    const fail = failuresLeft > 0;
    if (fail) failuresLeft--;
    res.writeHead(fail ? 503 : 200, { 'content-type': 'application/json' });
    res.end(fail ? '{"status":"error"}' : '{"status":"ok"}');
  });
  t.after(() => site.server.close());
  const sleeps = [];
  const opts = {
    url: `${site.url}/healthz`, timeoutMs: 2_000, threshold: 2,
    stateFile: null, webhook: null, webhookToken: null,
    attempts: 2, retryDelayMs: 60_000,
  };
  // First probe fails, confirmation probe succeeds: up, no alert,
  // and the retry delay was honoured (injected, not really slept).
  let run = await runCheck(opts, { sleepImpl: async (ms) => sleeps.push(ms) });
  assert.equal(run.exitCode, 0);
  assert.equal(run.alert, null);
  assert.equal(run.result.attemptsUsed, 2);
  assert.deepEqual(sleeps, [60_000]);
  // Both probes fail: down (stateless run alerts at once).
  failuresLeft = 5;
  run = await runCheck(opts, { sleepImpl: async () => {} });
  assert.equal(run.exitCode, 1);
  assert.equal(run.alert, 'down');
  assert.equal(run.result.attemptsUsed, 2);
  // First probe succeeds: no confirmation probe, no sleep.
  failuresLeft = 0;
  sleeps.length = 0;
  run = await runCheck(opts, { sleepImpl: async (ms) => sleeps.push(ms) });
  assert.equal(run.exitCode, 0);
  assert.equal(run.result.attemptsUsed, 1);
  assert.deepEqual(sleeps, []);
});

test('CLI: exit 0 when up, 1 when down, 2 on bad usage, --test-alert posts', async (t) => {
  let healthy = true;
  const site = await serve((req, res) => {
    res.writeHead(healthy ? 200 : 503, { 'content-type': 'application/json' });
    res.end(healthy ? '{"status":"ok"}' : '{"status":"error"}');
  });
  const posts = [];
  const hook = await serve(async (req, res) => {
    let body = '';
    for await (const chunk of req) body += chunk;
    posts.push(JSON.parse(body));
    res.writeHead(200); res.end();
  });
  t.after(() => { site.server.close(); hook.server.close(); });

  const up = await exec('node', [script, site.url, '--json']);
  assert.equal(JSON.parse(up.stdout).ok, true);
  healthy = false;
  await assert.rejects(exec('node', [script, site.url]), (err) => err.code === 1 && /DOWN/.test(err.stdout));
  await assert.rejects(exec('node', [script, '--threshold', '99']), (err) => err.code === 2);
  const testAlert = await exec('node', [script, site.url, '--test-alert', '--webhook', hook.url]);
  assert.match(testAlert.stdout, /Test alert sent/);
  assert.equal(posts[0].event, 'uptime.test');
});
