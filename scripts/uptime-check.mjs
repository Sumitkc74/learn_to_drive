#!/usr/bin/env node
// Free, self-hosted uptime check for Learn to Drive (no dependencies, no
// external monitor account). Pings GET /healthz, which returns
// 200 {"status":"ok"} only when the app booted and can reach its database.
//
// Run it from a machine you control that is NOT the production container
// (a checker inside the thing it checks cannot report that thing being
// down): cron / Task Scheduler every 5 minutes, or --watch on an
// always-on home machine. See docs/monitoring.md.
//
// Usage:
//   node scripts/uptime-check.mjs [base-or-healthz-url] [options]
//   node scripts/uptime-check.mjs --test-alert   # verify the webhook only
//
// Options:
//   --timeout-ms <n>     Per-request timeout (default 10000, 1000-60000)
//   --threshold <n>      Consecutive failures before a "down" alert
//                        (default 2; needs --state-file to count across
//                        runs — without one, a failure alerts at once)
//   --attempts <n>       Probe up to n times in this run, stopping at
//                        the first success (default 1). With 2, one
//                        transient failure (e.g. a deploy restart)
//                        never alerts: only two consecutive failures
//                        in the same run count as down. This is the
//                        confirmation the scheduled workflow uses,
//                        where no state file survives between runs.
//   --retry-delay-ms <n> Pause between attempts (default 60000)
//   --state-file <path>  Persist failure count so alerts fire once on
//                        down and once on recovery, not every run
//   --webhook <url>      POST a JSON alert here on down/recovery
//                        (or env UPTIME_ALERT_WEBHOOK_URL; optional bearer
//                        token via env UPTIME_ALERT_WEBHOOK_TOKEN)
//   --watch <seconds>    Repeat forever (minimum 30s; /healthz is
//                        throttled to 60 requests/minute per IP)
//   --json               Print one JSON object instead of a text line
//   --help               Show this help
//
// Environment: UPTIME_URL (HEALTH_URL accepted as a legacy alias),
// UPTIME_FAILURE_THRESHOLD,
// UPTIME_ALERT_WEBHOOK_URL, UPTIME_ALERT_WEBHOOK_TOKEN. Keep the webhook
// URL/token in the environment or scheduler config, never in git — a
// webhook URL is itself a secret for most chat services.
//
// Exit codes: 0 = up, 1 = down, 2 = usage/config error,
// 3 = alert webhook delivery failed (health result is still printed).

import { readFile, rename, writeFile } from 'node:fs/promises';
import { pathToFileURL } from 'node:url';

export const DEFAULT_URL = 'https://learn-to-drive.sumitkc74.com.np/healthz';

export function normalizeHealthUrl(input) {
  const url = new URL(input);
  if (!['http:', 'https:'].includes(url.protocol)) {
    throw new Error(`URL must be http(s), got: ${input}`);
  }
  if (url.pathname === '/' || url.pathname === '') {
    url.pathname = '/healthz';
  }
  url.hash = '';
  return url.toString();
}

function intOption(name, value, min, max) {
  const n = Number(value);
  if (!Number.isInteger(n) || n < min || n > max) {
    throw new Error(`${name} must be an integer between ${min} and ${max}, got: ${value}`);
  }
  return n;
}

export function parseArgs(argv, env = process.env) {
  const opts = {
    url: env.UPTIME_URL || env.HEALTH_URL || DEFAULT_URL,
    timeoutMs: 10_000,
    threshold: env.UPTIME_FAILURE_THRESHOLD
      ? intOption('UPTIME_FAILURE_THRESHOLD', env.UPTIME_FAILURE_THRESHOLD, 1, 10)
      : 2,
    stateFile: null,
    webhook: env.UPTIME_ALERT_WEBHOOK_URL || null,
    webhookToken: env.UPTIME_ALERT_WEBHOOK_TOKEN || null,
    watchSeconds: 0,
    attempts: 1,
    retryDelayMs: 60_000,
    json: false,
    testAlert: false,
    help: false,
  };
  const positional = [];
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    const next = () => {
      if (i + 1 >= argv.length) throw new Error(`${arg} needs a value`);
      return argv[++i];
    };
    switch (arg) {
      case '--help': case '-h': opts.help = true; break;
      case '--json': opts.json = true; break;
      case '--test-alert': opts.testAlert = true; break;
      case '--timeout-ms': opts.timeoutMs = intOption(arg, next(), 1_000, 60_000); break;
      case '--threshold': opts.threshold = intOption(arg, next(), 1, 10); break;
      case '--state-file': opts.stateFile = next(); break;
      case '--webhook': opts.webhook = next(); break;
      case '--watch': opts.watchSeconds = intOption(arg, next(), 30, 86_400); break;
      case '--attempts': opts.attempts = intOption(arg, next(), 1, 5); break;
      case '--retry-delay-ms': opts.retryDelayMs = intOption(arg, next(), 0, 600_000); break;
      default:
        if (arg.startsWith('-')) throw new Error(`Unknown option: ${arg} (see --help)`);
        positional.push(arg);
    }
  }
  if (positional.length > 1) throw new Error(`Expected at most one URL, got: ${positional.join(' ')}`);
  if (positional.length === 1) opts.url = positional[0];
  opts.url = normalizeHealthUrl(opts.url);
  if (opts.webhook) {
    const hook = new URL(opts.webhook);
    if (!['http:', 'https:'].includes(hook.protocol)) {
      throw new Error('Webhook URL must be http(s)');
    }
  }
  if (opts.testAlert && !opts.webhook) {
    throw new Error('--test-alert needs a webhook (--webhook or UPTIME_ALERT_WEBHOOK_URL)');
  }
  return opts;
}

export async function checkOnce({ url, timeoutMs = 10_000, fetchImpl = fetch }) {
  const started = Date.now();
  const base = { url, checkedAt: new Date().toISOString() };
  try {
    const res = await fetchImpl(url, {
      signal: AbortSignal.timeout(timeoutMs),
      headers: { accept: 'application/json', 'user-agent': 'learn-to-drive-uptime-check' },
      redirect: 'manual',
    });
    const body = (await res.text()).slice(0, 500);
    let status = null;
    try { status = JSON.parse(body)?.status ?? null; } catch { /* not JSON */ }
    const ok = res.status === 200 && status === 'ok';
    return {
      ...base,
      ok,
      httpStatus: res.status,
      latencyMs: Date.now() - started,
      error: ok ? null : `expected 200 {"status":"ok"}, got ${res.status} ${body.slice(0, 120)}`.trim(),
    };
  } catch (err) {
    return {
      ...base,
      ok: false,
      httpStatus: null,
      latencyMs: Date.now() - started,
      error: String(err?.cause?.message || err?.message || err).slice(0, 200),
    };
  }
}

// Pure state transition: given the previous persisted state (or null) and
// one check result, decide the next state and whether to alert. A "down"
// alert fires once when consecutive failures reach the threshold; a
// "recovery" alert fires once when a previously-alerted outage ends.
export function decideAlert(prev, result, threshold) {
  const sameTarget = prev && prev.url === result.url;
  const wasAlerted = Boolean(sameTarget && prev.alerted);
  if (result.ok) {
    return {
      alert: wasAlerted ? 'recovery' : null,
      state: {
        url: result.url, status: 'up', consecutiveFailures: 0, alerted: false,
        lastCheckedAt: result.checkedAt,
        lastChangeAt: wasAlerted || !sameTarget || prev.status !== 'up'
          ? result.checkedAt : prev.lastChangeAt,
      },
    };
  }
  const failures = (sameTarget ? prev.consecutiveFailures || 0 : 0) + 1;
  const alertNow = !wasAlerted && failures >= threshold;
  return {
    alert: alertNow ? 'down' : null,
    state: {
      url: result.url, status: 'down', consecutiveFailures: failures,
      alerted: wasAlerted || alertNow,
      lastCheckedAt: result.checkedAt,
      lastChangeAt: sameTarget && prev.status === 'down' ? prev.lastChangeAt : result.checkedAt,
    },
  };
}

export function buildAlertPayload(kind, result, state) {
  const label = { down: 'DOWN', recovery: 'RECOVERED', test: 'TEST' }[kind];
  const text = kind === 'test'
    ? `Learn to Drive uptime check: test alert for ${result.url} (no outage).`
    : `Learn to Drive is ${label}: ${result.url} `
      + (kind === 'down'
        ? `failed ${state.consecutiveFailures} check(s) in a row (${result.error}).`
        : `is answering /healthz again (${result.latencyMs} ms).`);
  // `text`/`content` make the same payload readable by Slack/Discord-style
  // webhooks; the structured fields suit a self-hosted receiver (e.g. ntfy
  // bridge, home server). No secrets are ever included.
  return {
    event: `uptime.${kind}`,
    service: 'learn-to-drive',
    url: result.url,
    checked_at: result.checkedAt,
    http_status: result.httpStatus,
    latency_ms: result.latencyMs,
    consecutive_failures: state?.consecutiveFailures ?? 0,
    error: result.error,
    text,
    content: text,
  };
}

export async function sendAlert({ webhook, webhookToken, payload, timeoutMs = 10_000, fetchImpl = fetch }) {
  const res = await fetchImpl(webhook, {
    method: 'POST',
    signal: AbortSignal.timeout(timeoutMs),
    headers: {
      'content-type': 'application/json',
      ...(webhookToken ? { authorization: `Bearer ${webhookToken}` } : {}),
    },
    body: JSON.stringify(payload),
  });
  await res.text().catch(() => '');
  if (!res.ok) throw new Error(`webhook answered HTTP ${res.status}`);
}

async function readState(stateFile) {
  if (!stateFile) return null;
  try {
    return JSON.parse(await readFile(stateFile, 'utf8'));
  } catch {
    return null; // missing/corrupt state starts fresh; never blocks a check
  }
}

async function writeState(stateFile, state) {
  if (!stateFile) return;
  const tmp = `${stateFile}.tmp`;
  await writeFile(tmp, `${JSON.stringify(state, null, 2)}\n`);
  await rename(tmp, stateFile);
}

// One full run: check, update state, alert on transition.
// Returns { result, state, alert, alertError, exitCode }.
export async function runCheck(opts, { fetchImpl = fetch, prevState, sleepImpl } = {}) {
  // Confirmation probing: with attempts > 1 a failure is re-probed
  // after the retry delay and only the final result counts, so a
  // single transient failure neither alerts nor increments the
  // persisted consecutive-failure count. A success on any attempt
  // is an up result for the whole run.
  const attempts = opts.attempts ?? 1;
  const sleep = sleepImpl ?? ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
  let result = await checkOnce({ url: opts.url, timeoutMs: opts.timeoutMs, fetchImpl });
  let attemptsUsed = 1;
  while (!result.ok && attemptsUsed < attempts) {
    if ((opts.retryDelayMs ?? 0) > 0) await sleep(opts.retryDelayMs);
    result = await checkOnce({ url: opts.url, timeoutMs: opts.timeoutMs, fetchImpl });
    attemptsUsed++;
  }
  result = { ...result, attemptsUsed };
  const prev = prevState !== undefined ? prevState : await readState(opts.stateFile);
  // Without persisted state there is no "consecutive" to count, so a
  // single failure must alert immediately or it would never alert.
  const threshold = opts.stateFile || prevState !== undefined ? opts.threshold : 1;
  const { alert, state } = decideAlert(prev, result, threshold);
  let alertError = null;
  if (alert && opts.webhook) {
    try {
      await sendAlert({
        webhook: opts.webhook, webhookToken: opts.webhookToken,
        payload: buildAlertPayload(alert, result, state),
        timeoutMs: opts.timeoutMs, fetchImpl,
      });
    } catch (err) {
      alertError = String(err?.message || err).slice(0, 200);
      // Delivery failed: undo the transition so the next run retries
      // instead of believing the owner was told.
      state.alerted = alert === 'recovery';
    }
  }
  await writeState(opts.stateFile, state);
  const exitCode = !result.ok ? 1 : alertError ? 3 : 0;
  return { result, state, alert, alertError, alertDelivered: Boolean(alert && opts.webhook && !alertError), exitCode };
}

function printRun({ result, state, alert, alertError, alertDelivered }, json) {
  if (json) {
    console.log(JSON.stringify({ ...result, consecutiveFailures: state.consecutiveFailures, alert, alertDelivered, alertError }));
    return;
  }
  const line = result.ok
    ? `UP   ${result.url} (${result.httpStatus}, ${result.latencyMs} ms)`
    : `DOWN ${result.url} (${result.httpStatus ?? 'no response'}, ${result.latencyMs} ms) `
      + `failure ${state.consecutiveFailures}: ${result.error}`;
  console.log(line);
  if (alert && alertDelivered) console.log(`Alert sent: ${alert}`);
  else if (alert && alertError) console.log(`Alert FAILED: ${alert} (${alertError})`);
  else if (alert) console.log(`Alert due: ${alert} (no webhook configured, nothing sent)`);
}

const HELP = `Free self-hosted uptime check for Learn to Drive /healthz.
Usage: node scripts/uptime-check.mjs [base-or-healthz-url] [options]
Options: --timeout-ms <n> --threshold <n> --state-file <path>
         --attempts <n> --retry-delay-ms <n> --webhook <url>
         --watch <seconds> --json --test-alert --help
Env: UPTIME_URL (HEALTH_URL alias), UPTIME_FAILURE_THRESHOLD,
     UPTIME_ALERT_WEBHOOK_URL,
     UPTIME_ALERT_WEBHOOK_TOKEN
Exit: 0 up, 1 down, 2 usage/config, 3 alert delivery failed.
See docs/monitoring.md.`;

export async function main(argv = process.argv.slice(2), env = process.env) {
  let opts;
  try {
    opts = parseArgs(argv, env);
  } catch (err) {
    console.error(`uptime-check: ${err.message}`);
    return 2;
  }
  if (opts.help) { console.log(HELP); return 0; }
  if (opts.testAlert) {
    const result = { url: opts.url, checkedAt: new Date().toISOString(), ok: true, httpStatus: null, latencyMs: 0, error: null };
    try {
      await sendAlert({
        webhook: opts.webhook, webhookToken: opts.webhookToken,
        payload: buildAlertPayload('test', result, null), timeoutMs: opts.timeoutMs,
      });
      console.log('Test alert sent.');
      return 0;
    } catch (err) {
      console.error(`Test alert failed: ${String(err?.message || err).slice(0, 200)}`);
      return 3;
    }
  }
  if (!opts.watchSeconds) {
    const run = await runCheck(opts);
    printRun(run, opts.json);
    return run.exitCode;
  }
  // Watch mode keeps state in memory when no state file is given, so the
  // threshold and once-per-outage alerting still work.
  let prevState = await readState(opts.stateFile);
  for (;;) {
    const run = await runCheck(opts, { prevState });
    prevState = run.state;
    printRun(run, opts.json);
    await new Promise((resolve) => setTimeout(resolve, opts.watchSeconds * 1000));
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  process.exitCode = await main();
}
