#!/usr/bin/env node
// Record which commit a deployment was built from, without guessing.
//
// The demo page reads APP_DEPLOYED_COMMIT (config/quality.php) and
// says "Deployed commit: not recorded" while it is unset. Northflank
// does not inject the built commit into the container, so the value
// can only be recorded by the owner after a deploy succeeds. This
// script validates the SHA and prints the exact value + owner steps;
// with --write-env it stamps APP_DEPLOYED_COMMIT into a local/staging
// env file. It never reads the tested-commit metrics, never contacts
// Northflank, and refuses to stamp a committed template (.example),
// so a recorded value can never be a guess or a stale committed copy.
//
// Usage:
//   node scripts/deployed-commit.mjs <sha>            # print env line + steps
//   node scripts/deployed-commit.mjs --from-git       # use HEAD (clean tree only)
//   node scripts/deployed-commit.mjs <sha> --write-env <path-to-.env>
// Exit: 0 ok, 2 usage/validation error. See docs/operations.md.

import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

export function normalizeSha(value) {
  const sha = String(value ?? '').trim().toLowerCase();
  if (!/^[0-9a-f]{7,40}$/.test(sha)) {
    throw new Error(`not a git commit SHA (7-40 hex chars): ${value}`);
  }
  return sha;
}

export function envLine(sha) {
  return `APP_DEPLOYED_COMMIT=${normalizeSha(sha)}`;
}

// Return env-file contents with APP_DEPLOYED_COMMIT set exactly once.
// Other lines (including secrets) are preserved byte-for-byte.
export function stampEnvContents(contents, sha) {
  const line = envLine(sha);
  const lines = contents.split('\n');
  let replaced = false;
  const out = [];
  for (const existing of lines) {
    if (/^\s*(export\s+)?APP_DEPLOYED_COMMIT\s*=/.test(existing)) {
      if (!replaced) { out.push(line); replaced = true; }
      // Drop duplicate definitions: the last one would win in most
      // parsers and could silently resurrect a stale value.
    } else {
      out.push(existing);
    }
  }
  if (!replaced) {
    // A trailing '' is just the final newline; drop it before appending
    // so the stamped line does not gain a blank line above it.
    while (out.length && out[out.length - 1] === '') out.pop();
    out.push(line, '');
  }
  return out.join('\n');
}

export function ownerSteps(sha) {
  return [
    `Record deployed commit ${normalizeSha(sha)} (owner step, after the deploy of this commit succeeds):`,
    '  1. Northflank dashboard -> the Learn to Drive service -> Environment.',
    `  2. Set ${envLine(sha)} (replace any previous value; it is not a secret).`,
    '  3. Save and restart/redeploy the service so the container picks it up.',
    '  4. Verify: node scripts/verify-deployment.mjs --expected-commit ' + normalizeSha(sha),
    '     (reads "Deployed commit:" on /learn/demo and compares it).',
    'Repeat after every deploy: until then the previous value is stale,',
    'and the demo page would name the older commit. Never set it before',
    'the deploy succeeds, and never copy the tested commit instead.',
  ].join('\n');
}

export function parseArgs(argv) {
  const opts = { sha: null, fromGit: false, allowDirty: false, writeEnv: null, help: false };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    switch (arg) {
      case '--help': case '-h': opts.help = true; break;
      case '--from-git': opts.fromGit = true; break;
      case '--allow-dirty': opts.allowDirty = true; break;
      case '--write-env':
        if (i + 1 >= argv.length) throw new Error('--write-env needs a path');
        opts.writeEnv = argv[++i];
        break;
      default:
        if (arg.startsWith('-')) throw new Error(`Unknown option: ${arg} (see --help)`);
        if (opts.sha) throw new Error('give exactly one commit SHA');
        opts.sha = normalizeSha(arg);
    }
  }
  if (opts.sha && opts.fromGit) throw new Error('give a SHA or --from-git, not both');
  if (!opts.help && !opts.sha && !opts.fromGit) {
    throw new Error('give the deployed commit SHA, or --from-git if HEAD is the deployed commit');
  }
  if (opts.writeEnv && /\.example$/.test(opts.writeEnv)) {
    throw new Error('--write-env refuses a committed template (.example): a stamped value there would go stale and ship to every checkout');
  }
  return opts;
}

function gitHeadSha(allowDirty) {
  const repo = dirname(dirname(fileURLToPath(import.meta.url)));
  const git = (...args) => execFileSync('git', ['-C', repo, ...args], { encoding: 'utf8' }).trim();
  const dirty = git('status', '--porcelain');
  if (dirty && !allowDirty) {
    throw new Error(
      'working tree is dirty, so HEAD may not be what is deployed. ' +
      'Pass the deployed SHA explicitly (from the Northflank deploy list), ' +
      'or re-run with --allow-dirty only if HEAD is exactly the deployed commit.');
  }
  return normalizeSha(git('rev-parse', 'HEAD'));
}

const HELP = `Record the deployed commit without guessing.
Usage: node scripts/deployed-commit.mjs <sha> [--write-env <path>]
       node scripts/deployed-commit.mjs --from-git [--allow-dirty] [--write-env <path>]
Prints the APP_DEPLOYED_COMMIT line and the exact Northflank owner steps.
--write-env stamps a local/staging env file (never a .example template).
See docs/operations.md.`;

export function main(argv = process.argv.slice(2)) {
  let opts;
  try {
    opts = parseArgs(argv);
    if (opts.help) { console.log(HELP); return 0; }
    const sha = opts.sha ?? gitHeadSha(opts.allowDirty);
    if (opts.writeEnv) {
      const before = existsSync(opts.writeEnv) ? readFileSync(opts.writeEnv, 'utf8') : '';
      const tmp = `${opts.writeEnv}.tmp-${process.pid}`;
      writeFileSync(tmp, stampEnvContents(before, sha));
      renameSync(tmp, opts.writeEnv);
      console.log(`Stamped ${envLine(sha)} into ${opts.writeEnv} (restart the app to pick it up).`);
    }
    console.log(envLine(sha));
    console.log(ownerSteps(sha));
    return 0;
  } catch (err) {
    console.error(`deployed-commit: ${err.message}`);
    return 2;
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  process.exitCode = main();
}
