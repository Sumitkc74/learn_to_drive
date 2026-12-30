// Tests for scripts/deployed-commit.mjs — no network, temp files only.
// Run: node --test scripts/deployed-commit.test.mjs
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { test } from 'node:test';

import { envLine, main, normalizeSha, ownerSteps, parseArgs, stampEnvContents } from './deployed-commit.mjs';

test('SHA validation accepts short/full hex, rejects anything else', () => {
  assert.equal(normalizeSha('ABC1234'), 'abc1234');
  assert.equal(normalizeSha('a'.repeat(40)), 'a'.repeat(40));
  assert.throws(() => normalizeSha('not recorded'), /not a git commit SHA/);
  assert.throws(() => normalizeSha('abc123'), /not a git commit SHA/);
  assert.throws(() => normalizeSha('g'.repeat(40)), /not a git commit SHA/);
  assert.equal(envLine('ABC1234'), 'APP_DEPLOYED_COMMIT=abc1234');
});

test('stamping replaces once, drops duplicates, preserves other lines', () => {
  const before = 'APP_NAME=X\nAPP_DEPLOYED_COMMIT=oldold1\nSECRET=keep-me\nAPP_DEPLOYED_COMMIT=older22\n';
  const after = stampEnvContents(before, 'abc1234');
  assert.equal(after, 'APP_NAME=X\nAPP_DEPLOYED_COMMIT=abc1234\nSECRET=keep-me\n');
  assert.equal(stampEnvContents('', 'abc1234'), 'APP_DEPLOYED_COMMIT=abc1234\n');
  assert.equal(stampEnvContents('A=1\n', 'abc1234'), 'A=1\nAPP_DEPLOYED_COMMIT=abc1234\n');
});

test('parseArgs refuses templates and ambiguous input', () => {
  assert.throws(() => parseArgs(['abc1234', '--write-env', 'backend/.env.example']), /committed template/);
  assert.throws(() => parseArgs(['abc1234', '--from-git']), /not both/);
  assert.throws(() => parseArgs([]), /give the deployed commit SHA/);
  assert.equal(parseArgs(['abc1234']).sha, 'abc1234');
});

test('owner steps name the exact Northflank action and the stale risk', () => {
  const steps = ownerSteps('abc1234');
  assert.match(steps, /Northflank dashboard/);
  assert.match(steps, /APP_DEPLOYED_COMMIT=abc1234/);
  assert.match(steps, /verify-deployment\.mjs --expected-commit abc1234/);
  assert.match(steps, /stale/);
});

test('main stamps a real env file and rejects a bad SHA', () => {
  const dir = mkdtempSync(join(tmpdir(), 'ltd-deployed-'));
  const envPath = join(dir, '.env');
  writeFileSync(envPath, 'APP_NAME=X\n');
  assert.equal(main(['abc1234', '--write-env', envPath]), 0);
  assert.equal(readFileSync(envPath, 'utf8'), 'APP_NAME=X\nAPP_DEPLOYED_COMMIT=abc1234\n');
  assert.equal(main(['nope!']), 2);
});
