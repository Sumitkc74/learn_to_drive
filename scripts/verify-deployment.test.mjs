// Tests for scripts/verify-deployment.mjs — local servers only, no sign-in.
// Run: node --test scripts/verify-deployment.test.mjs
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { test } from 'node:test';

import { commitFromVersionBody, commitsMatch, deployedCommitFromDemoBody, parseArgs, verify } from './verify-deployment.mjs';

async function serve(handler) {
  const server = createServer(handler);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  return { server, url: `http://127.0.0.1:${server.address().port}` };
}

const cleanMaster = { branch: 'master', head: 'a'.repeat(40), dirtyFiles: 0 };

test('parseArgs defaults to production master and validates input', () => {
  const opts = parseArgs([]);
  assert.equal(opts.base, 'https://learn-to-drive.sumitkc74.com.np');
  assert.equal(opts.expectedBranch, 'master');
  assert.equal(parseArgs(['--expected-commit', 'ABC1234']).expectedCommit, 'abc1234');
  assert.throws(() => parseArgs(['--expected-commit', 'nope!']), /hex commit/);
  assert.throws(() => parseArgs(['--base', 'ftp://example.com']), /http\(s\)/);
  assert.throws(() => parseArgs(['--wat']), /Unknown option/);
});

test('commit extraction and prefix matching', () => {
  assert.equal(commitFromVersionBody('{"commit":"ABC1234def"}'), 'abc1234def');
  assert.equal(commitFromVersionBody('{"status":"ok"}'), null);
  assert.equal(commitFromVersionBody('<html>Not Found</html>'), null);
  assert.ok(commitsMatch('abc1234def', 'abc1234'));
  assert.ok(!commitsMatch('abc1234def', 'fff1234'));
});

test('healthy site without version endpoint: ok, version UNVERIFIED warn', async () => {
  const { server, url } = await serve((req, res) => {
    if (req.url === '/healthz') { res.end('{"status":"ok"}'); }
    else if (req.url === '/') { res.end('<h1>Learn to drive well</h1>'); }
    else { res.statusCode = 404; res.end('Not Found'); }
  });
  try {
    const result = await verify(parseArgs(['--base', url]), { gitInfo: cleanMaster });
    assert.equal(result.ok, true);
    const version = result.checks.find((c) => c.name === 'version');
    assert.equal(version.state, 'warn');
    assert.match(version.detail, /UNVERIFIED/);
    // Same site fails when a version endpoint is required.
    const strict = await verify(parseArgs(['--base', url, '--require-version']), { gitInfo: cleanMaster });
    assert.equal(strict.ok, false);
  } finally { server.close(); }
});

test('version endpoint matching and mismatching the expected commit', async () => {
  const { server, url } = await serve((req, res) => {
    if (req.url === '/healthz') { res.end('{"status":"ok"}'); }
    else if (req.url === '/') { res.end('Learn to drive well'); }
    else if (req.url === '/version') { res.end(JSON.stringify({ commit: 'b'.repeat(40) })); }
    else { res.statusCode = 404; res.end(); }
  });
  try {
    const match = await verify(
      parseArgs(['--base', url, '--expected-commit', 'bbbbbbb']), { gitInfo: cleanMaster });
    assert.equal(match.checks.find((c) => c.name === 'version').state, 'pass');
    const mismatch = await verify(parseArgs(['--base', url]), { gitInfo: cleanMaster });
    assert.equal(mismatch.ok, false);
    assert.match(mismatch.checks.find((c) => c.name === 'version').detail, /does NOT match/);
  } finally { server.close(); }
});

test('wrong branch fails, dirty tree and dead health are reported', async () => {
  const { server, url } = await serve((req, res) => {
    res.statusCode = 503;
    res.end('{"status":"error"}');
  });
  try {
    const wrong = await verify(parseArgs(['--base', url]),
      { gitInfo: { branch: 'feature', head: 'a'.repeat(40), dirtyFiles: 0 } });
    assert.equal(wrong.ok, false);
    assert.equal(wrong.checks.find((c) => c.name === 'release-branch').state, 'fail');
    assert.equal(wrong.checks.find((c) => c.name === 'health').state, 'fail');

    const dirty = await verify(parseArgs(['--base', url]),
      { gitInfo: { branch: 'master', head: 'a'.repeat(40), dirtyFiles: 3 } });
    assert.equal(dirty.checks.find((c) => c.name === 'release-branch').state, 'warn');
    assert.match(dirty.checks.find((c) => c.name === 'release-branch').detail, /NOT what is deployed/);
  } finally { server.close(); }
});

test('demo page deployed-commit line is parsed, not-recorded included', () => {
  assert.equal(deployedCommitFromDemoBody('<p>Tested commit: aaaaaaa. Deployed commit: bbbbbbb.</p>'), 'bbbbbbb');
  assert.equal(deployedCommitFromDemoBody('<p>Deployed commit: not recorded.</p>'), 'not-recorded');
  assert.equal(deployedCommitFromDemoBody('<p>nothing here</p>'), null);
});

test('recorded deployed commit on demo page: match passes, mismatch and not-recorded do not', async () => {
  const demoBody = (line) => async (req, res) => {
    if (req.url === '/healthz') { res.end('{"status":"ok"}'); }
    else if (req.url === '/learn/demo') { res.end(`<p>${line}</p>`); }
    else if (req.url === '/') { res.end('Learn to drive well'); }
    else { res.statusCode = 404; res.end('Not Found'); }
  };
  const match = await serve(demoBody('Deployed commit: aaaaaaa.'));
  try {
    const result = await verify(parseArgs(['--base', match.url]), { gitInfo: cleanMaster });
    assert.equal(result.checks.find((c) => c.name === 'version').state, 'pass');
  } finally { match.server.close(); }

  const stale = await serve(demoBody('Deployed commit: bbbbbbb.'));
  try {
    const result = await verify(parseArgs(['--base', stale.url]), { gitInfo: cleanMaster });
    assert.equal(result.ok, false);
    assert.match(result.checks.find((c) => c.name === 'version').detail, /does NOT match/);
  } finally { stale.server.close(); }

  const unset = await serve(demoBody('Deployed commit: not recorded.'));
  try {
    const warn = await verify(parseArgs(['--base', unset.url]), { gitInfo: cleanMaster });
    assert.equal(warn.ok, true);
    assert.match(warn.checks.find((c) => c.name === 'version').detail, /not recorded/);
    const strict = await verify(parseArgs(['--base', unset.url, '--require-version']), { gitInfo: cleanMaster });
    assert.equal(strict.ok, false);
  } finally { unset.server.close(); }
});
