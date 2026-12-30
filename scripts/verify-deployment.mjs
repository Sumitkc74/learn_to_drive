#!/usr/bin/env node
// Read-only deployment verification for Learn to Drive (no sign-in,
// no writes, no dependencies). Answers three separate questions and
// never blends them:
//   1. Release branch: is the local checkout on the branch Northflank
//      auto-deploys (master), and is the tree clean? A dirty tree or
//      wrong branch means what you see locally is not what deployed.
//   2. Health: does GET /healthz return 200 {"status":"ok"} (app +
//      database) and does the home page serve its marker?
//   3. Version/hash: the demo page prints "Deployed commit: <sha>"
//      (or "not recorded") from APP_DEPLOYED_COMMIT; compare it with
//      --expected-commit. A /version JSON endpoint, if one ever
//      exists, is the fallback. While neither records a commit the
//      deployed hash is UNVERIFIED from outside — record it with
//      scripts/deployed-commit.mjs (owner step in docs/operations.md)
//      and confirm it in the Northflank dashboard deploy list.
//      --require-version turns "not recorded" into a failure.
//
// Usage:
//   node scripts/verify-deployment.mjs [--base <url>]
//     [--expected-branch master] [--expected-commit <sha>]
//     [--require-version] [--timeout-ms <n>] [--json]
// Exit: 0 = health ok (version may be UNVERIFIED, said plainly),
//       1 = a check failed, 2 = usage/config error.
// See docs/post-deploy-smoke.md.

import { execFile } from 'node:child_process';
import { dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

const exec = promisify(execFile);
export const DEFAULT_BASE = 'https://learn-to-drive.sumitkc74.com.np';
export const RELEASE_BRANCH = 'master';

export function parseArgs(argv) {
  const opts = {
    base: DEFAULT_BASE,
    expectedBranch: RELEASE_BRANCH,
    expectedCommit: null,
    requireVersion: false,
    timeoutMs: 15_000,
    json: false,
    help: false,
  };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    const next = () => {
      if (i + 1 >= argv.length) throw new Error(`${arg} needs a value`);
      return argv[++i];
    };
    switch (arg) {
      case '--help': case '-h': opts.help = true; break;
      case '--base': opts.base = next(); break;
      case '--expected-branch': opts.expectedBranch = next(); break;
      case '--expected-commit': opts.expectedCommit = next().toLowerCase(); break;
      case '--require-version': opts.requireVersion = true; break;
      case '--json': opts.json = true; break;
      case '--timeout-ms': {
        const n = Number(next());
        if (!Number.isInteger(n) || n < 1_000 || n > 60_000) {
          throw new Error(`--timeout-ms must be an integer between 1000 and 60000`);
        }
        opts.timeoutMs = n;
        break;
      }
      default: throw new Error(`Unknown option: ${arg} (see --help)`);
    }
  }
  const url = new URL(opts.base);
  if (!['http:', 'https:'].includes(url.protocol)) {
    throw new Error(`--base must be http(s), got: ${opts.base}`);
  }
  opts.base = url.toString().replace(/\/$/, '');
  if (opts.expectedCommit && !/^[0-9a-f]{7,40}$/.test(opts.expectedCommit)) {
    throw new Error('--expected-commit must be a 7-40 char hex commit hash');
  }
  return opts;
}

// Extract a commit hash from a version-endpoint JSON body, if present.
export function commitFromVersionBody(body) {
  try {
    const data = JSON.parse(body);
    for (const key of ['commit', 'sha', 'git_sha', 'commit_sha', 'hash', 'version']) {
      const value = data?.[key];
      if (typeof value === 'string' && /^[0-9a-f]{7,40}$/i.test(value.trim())) {
        return value.trim().toLowerCase();
      }
    }
  } catch { /* not JSON: no version endpoint */ }
  return null;
}

// Extract the deployed commit the demo page prints from
// APP_DEPLOYED_COMMIT: "Deployed commit: abc1234." or
// "Deployed commit: not recorded." Returns the SHA, 'not-recorded',
// or null when the page carries no such line.
export function deployedCommitFromDemoBody(body) {
  const match = /Deployed commit:\s*([0-9a-f]{7,40}|not recorded)\b/i.exec(body ?? '');
  if (!match) return null;
  return match[1].toLowerCase() === 'not recorded' ? 'not-recorded' : match[1].toLowerCase();
}

export function commitsMatch(live, expected) {
  if (!live || !expected) return false;
  return live.startsWith(expected) || expected.startsWith(live);
}

async function get(fetchImpl, url, timeoutMs) {
  const started = Date.now();
  try {
    const res = await fetchImpl(url, {
      signal: AbortSignal.timeout(timeoutMs),
      headers: { accept: 'application/json,text/html', 'user-agent': 'learn-to-drive-verify-deployment' },
      redirect: 'manual',
    });
    return { status: res.status, body: (await res.text()).slice(0, 20_000), latencyMs: Date.now() - started, error: null };
  } catch (err) {
    return { status: null, body: '', latencyMs: Date.now() - started, error: String(err?.cause?.message || err?.message || err).slice(0, 200) };
  }
}

// Local checkout facts; nulls when git/repo is unavailable (the live
// checks still run — a missing local repo must not mask an outage).
export async function localGit(repoDir) {
  const git = async (...args) => (await exec('git', ['-C', repoDir, ...args])).stdout.trim();
  try {
    const [branch, head, porcelain] = await Promise.all([
      git('rev-parse', '--abbrev-ref', 'HEAD'),
      git('rev-parse', 'HEAD'),
      git('status', '--porcelain'),
    ]);
    return { branch, head: head.toLowerCase(), dirtyFiles: porcelain ? porcelain.split('\n').length : 0 };
  } catch {
    return null;
  }
}

export async function verify(opts, { fetchImpl = fetch, gitInfo } = {}) {
  const checks = [];
  const add = (name, state, detail) => checks.push({ name, state, detail });

  const local = gitInfo !== undefined ? gitInfo : await localGit(dirname(dirname(fileURLToPath(import.meta.url))));
  if (!local) {
    add('release-branch', 'warn', 'local git checkout not readable; branch not checked');
  } else if (local.branch !== opts.expectedBranch) {
    add('release-branch', 'fail', `local branch is ${local.branch}, release branch is ${opts.expectedBranch} (Northflank auto-deploys ${opts.expectedBranch} only)`);
  } else if (local.dirtyFiles > 0) {
    add('release-branch', 'warn', `on ${local.branch} at ${local.head.slice(0, 7)} but ${local.dirtyFiles} uncommitted file(s): local tree is NOT what is deployed`);
  } else {
    add('release-branch', 'pass', `on ${local.branch} at ${local.head.slice(0, 7)}, clean tree`);
  }

  const health = await get(fetchImpl, `${opts.base}/healthz`, opts.timeoutMs);
  let healthStatus = null;
  try { healthStatus = JSON.parse(health.body)?.status ?? null; } catch { /* not JSON */ }
  if (health.status === 200 && healthStatus === 'ok') {
    add('health', 'pass', `GET /healthz 200 {"status":"ok"} (${health.latencyMs} ms, app + database)`);
  } else {
    add('health', 'fail', `GET /healthz expected 200 {"status":"ok"}, got ${health.status ?? health.error} (${health.latencyMs} ms)`);
  }

  const home = await get(fetchImpl, `${opts.base}/`, opts.timeoutMs);
  if (home.status === 200 && home.body.includes('Learn to drive well')) {
    add('home', 'pass', `GET / 200 with home marker (${home.latencyMs} ms)`);
  } else {
    add('home', 'fail', `GET / expected 200 with home marker, got ${home.status ?? home.error} (${home.latencyMs} ms)`);
  }

  const demo = await get(fetchImpl, `${opts.base}/learn/demo`, opts.timeoutMs);
  const demoCommit = demo.status === 200 ? deployedCommitFromDemoBody(demo.body) : null;
  let liveCommit = demoCommit && demoCommit !== 'not-recorded' ? demoCommit : null;
  let versionStatus = null;
  if (!liveCommit) {
    const version = await get(fetchImpl, `${opts.base}/version`, opts.timeoutMs);
    versionStatus = version.status ?? version.error;
    liveCommit = version.status === 200 ? commitFromVersionBody(version.body) : null;
  }
  const expected = opts.expectedCommit || local?.head || null;
  if (!liveCommit) {
    add('version', opts.requireVersion ? 'fail' : 'warn',
      demoCommit === 'not-recorded'
        ? 'demo page says "Deployed commit: not recorded" (APP_DEPLOYED_COMMIT unset on the host); deployed commit UNVERIFIED — record it per docs/operations.md (scripts/deployed-commit.mjs)'
        : `no recorded deployed commit (GET /learn/demo -> ${demo.status ?? demo.error}, GET /version -> ${versionStatus}); deployed commit UNVERIFIED from outside, confirm in the Northflank dashboard`);
  } else if (expected && commitsMatch(liveCommit, expected)) {
    add('version', 'pass', `live commit ${liveCommit.slice(0, 7)} matches expected ${expected.slice(0, 7)}`);
  } else if (expected) {
    add('version', 'fail', `live commit ${liveCommit.slice(0, 7)} does NOT match expected ${expected.slice(0, 7)} (deploy may still be running)`);
  } else {
    add('version', 'warn', `live commit ${liveCommit.slice(0, 7)} reported, nothing to compare against`);
  }

  const failed = checks.filter((c) => c.state === 'fail');
  return { base: opts.base, checkedAt: new Date().toISOString(), local, checks, ok: failed.length === 0 };
}

const HELP = `Read-only deployment verification (no sign-in).
Usage: node scripts/verify-deployment.mjs [--base <url>]
  [--expected-branch master] [--expected-commit <sha>]
  [--require-version] [--timeout-ms <n>] [--json]
Exit: 0 health ok (version may be UNVERIFIED), 1 check failed, 2 usage.
See docs/post-deploy-smoke.md.`;

export async function main(argv = process.argv.slice(2)) {
  let opts;
  try {
    opts = parseArgs(argv);
  } catch (err) {
    console.error(`verify-deployment: ${err.message}`);
    return 2;
  }
  if (opts.help) { console.log(HELP); return 0; }
  const result = await verify(opts);
  if (opts.json) {
    console.log(JSON.stringify(result, null, 2));
  } else {
    for (const check of result.checks) {
      console.log(`${check.state.toUpperCase().padEnd(4)} ${check.name}: ${check.detail}`);
    }
    console.log(result.ok
      ? `Deployment at ${result.base} is healthy (see WARN lines for what is not proven).`
      : `Deployment verification FAILED for ${result.base}.`);
  }
  return result.ok ? 0 : 1;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  process.exitCode = await main();
}
