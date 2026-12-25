// Browser-workflow checks without a browser binary: real HTTP, cookies
// and CSRF, following the same forms a user clicks (demo student,
// demo admin, guest school browsing). For true browser tests see
// e2e/ (Playwright). Docs: docs/load-and-e2e-testing.md
//
//   node scripts/e2e-workflows.mjs [base-url] [--allow-remote]
//
// Default base is local. Demo logins create isolated demo accounts, so
// pointing this at a remote instance writes demo data there.
const base = (process.argv[2] && !process.argv[2].startsWith('--')
  ? process.argv[2] : 'http://127.0.0.1:8000').replace(/\/$/, '');
const host = new URL(base).hostname;
if (!['127.0.0.1', 'localhost', '::1'].includes(host) && !process.argv.includes('--allow-remote')) {
  console.error(`Refusing non-local base ${base} without --allow-remote.`);
  process.exit(2);
}

let passed = 0, failed = 0;
function check(name, ok, detail = '') {
  console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${detail ? ` (${detail})` : ''}`);
  ok ? passed++ : failed++;
}

// Minimal cookie jar + form poster, one per persona.
function persona() {
  const jar = new Map();
  async function req(method, path, form) {
    const res = await fetch(base + path, {
      method, redirect: 'manual',
      headers: {
        Cookie: [...jar].map(([k, v]) => `${k}=${v}`).join('; '),
        ...(form ? { 'Content-Type': 'application/x-www-form-urlencoded' } : {}),
      },
      body: form ? new URLSearchParams(form).toString() : undefined,
    });
    for (const c of res.headers.getSetCookie?.() ?? []) {
      const [pair] = c.split(';');
      const i = pair.indexOf('=');
      if (i > 0) jar.set(pair.slice(0, i).trim(), pair.slice(i + 1).trim());
    }
    return { status: res.status, location: res.headers.get('location') ?? '', body: await res.text() };
  }
  const csrf = (html) => html.match(/name="_token" value="([^"]+)"/)?.[1] ?? '';
  return { req, csrf };
}

// ---------- Guest / school browsing ----------
{
  const g = persona();
  const schools = await g.req('GET', '/learn/schools');
  check('guest: schools page', schools.status === 200 && schools.body.includes('Find your driving school'), `${schools.status}`);
  const detailPath = schools.body.match(/href="[^"]*(\/learn\/schools\/\d+)"/)?.[1];
  if (detailPath) {
    const detail = await g.req('GET', detailPath);
    check('guest: school detail', detail.status === 200, `${detailPath} ${detail.status}`);
  } else check('guest: school detail', false, 'no school link found (seeded schools?)');
  const compare = await g.req('GET', '/learn/schools-compare');
  check('guest: schools compare', compare.status === 200, `${compare.status}`);
  const centre = await g.req('GET', '/learn/school-centre');
  check('guest: school centre requires sign-in', centre.status >= 300 && centre.status < 400, `${centre.status} -> ${centre.location}`);
  const lessons = await g.req('GET', '/learn/driving-lessons');
  check('guest: driving lessons', lessons.status === 200, `${lessons.status}`);
}

// ---------- Student workflow (one-click demo student) ----------
{
  const s = persona();
  const demo = await s.req('GET', '/learn/demo');
  check('student: demo page', demo.status === 200 && demo.body.includes('Open demo student'), `${demo.status}`);
  const login = await s.req('POST', '/learn/demo-login/student', { _token: s.csrf(demo.body) });
  check('student: demo login redirects to account', login.status >= 300 && login.location.includes('/learn/account'), `${login.status} -> ${login.location}`);
  const account = await s.req('GET', '/learn/account');
  check('student: account page', account.status === 200, `${account.status}`);
  const practice = await s.req('GET', '/learn/practice');
  check('student: practice page with start form', practice.status === 200 && practice.body.includes('Start practising'), `${practice.status}`);
  const started = await s.req('POST', '/learn/practice/start', { _token: s.csrf(practice.body), count: '5', language: 'en' });
  const attemptPath = started.location.match(/(\/learn\/practice\/\d+)/)?.[1];
  check('student: exam session starts', !!attemptPath, `${started.status} -> ${started.location}`);
  if (attemptPath) {
    const attempt = await s.req('GET', attemptPath);
    const qids = [...attempt.body.matchAll(/name="answers\[(\d+)\]"/g)].map((m) => m[1]);
    check('student: exam questions render', attempt.status === 200 && qids.length > 0, `${new Set(qids).size} questions`);
    const form = { _token: s.csrf(attempt.body) };
    for (const id of [...new Set(qids)]) form[`answers[${id}]`] = 'A';
    const submitted = await s.req('POST', attemptPath, form);
    const result = await s.req('GET', attemptPath);
    check('student: exam submit grades', submitted.status >= 300 && result.body.includes('correctly'), `${submitted.status}`);
  }
  const bookings = await s.req('GET', '/learn/driving-lessons/bookings');
  check('student: my bookings page', bookings.status === 200, `${bookings.status}`);
  const adminArea = await s.req('GET', '/admin');
  check('student: admin area denied', adminArea.status !== 200, `${adminArea.status}`);
}

// ---------- Admin workflow (read-only demo admin) ----------
{
  const a = persona();
  const demo = await a.req('GET', '/learn/demo');
  const login = await a.req('POST', '/learn/demo-login/admin', { _token: a.csrf(demo.body) });
  check('admin: demo login redirects to dashboard', login.status >= 300 && login.location.includes('/admin'), `${login.status} -> ${login.location}`);
  const dash = await a.req('GET', '/admin');
  check('admin: dashboard', dash.status === 200, `${dash.status}`);
  const schools = await a.req('GET', '/admin/schools');
  check('admin: schools management page', schools.status === 200, `${schools.status}`);
  // Read-only guarantee: a mutating POST must be refused (403), even
  // with a valid CSRF token taken from a real admin page.
  const token = a.csrf(dash.body) || a.csrf(schools.body);
  const mutate = await a.req('POST', '/admin/backups', { _token: token });
  check('admin: demo admin cannot mutate (403)', mutate.status === 403, `${mutate.status}`);
}

console.log(`\n${passed} passed, ${failed} failed (base ${base})`);
process.exit(failed ? 1 : 0);
