// No-dependency load runner (Node 18+ fetch): exam sessions, bookings,
// optional AI chat. Same flows as k6-exam-booking-ai.js for machines
// without k6. Docs + safety rules: docs/load-and-e2e-testing.md
//
//   node scripts/load/load-local.mjs [--base http://127.0.0.1:8000]
//        [--vus 3] [--iterations 10] [--book] [--ai] [--allow-remote]
//        [--check]
//
// --check validates arguments and the target-safety rules and exits
// without any network traffic (the repeatable smoke for this script
// itself; it proves nothing about the app or capacity).
// Defaults: localhost only, no booking writes, no AI quota spend.
// Each VU reuses one isolated demo student (demo-login throttles
// 10/min/IP). Exit 1 if any step's error rate exceeds 5% or a
// threshold p95 is breached.
const args = process.argv.slice(2);
const opt = (name, dflt) => {
  const i = args.indexOf(`--${name}`);
  return i >= 0 ? args[i + 1] : dflt;
};
const base = (opt('base', 'http://127.0.0.1:8000')).replace(/\/$/, '');
const vus = Number(opt('vus', 3));
const iterations = Number(opt('iterations', 10));
const book = args.includes('--book');
const ai = args.includes('--ai');
let host;
try { host = new URL(base).hostname; } catch {
  console.error(`Invalid --base URL: ${base}`);
  process.exit(2);
}
if (!Number.isInteger(vus) || vus < 1 || vus > 20) {
  console.error(`--vus must be an integer 1-20 (got ${vus}); this is a small-instance check, not a stress tool.`);
  process.exit(2);
}
if (!Number.isInteger(iterations) || iterations < 1 || iterations > 500) {
  console.error(`--iterations must be an integer 1-500 (got ${iterations}).`);
  process.exit(2);
}
const local = ['127.0.0.1', 'localhost', '::1'].includes(host);
if (!local && !args.includes('--allow-remote')) {
  console.error(`Refusing non-local base ${base} without --allow-remote (live demo is a tiny free container).`);
  process.exit(2);
}
if (!local && ai) {
  console.error('Refusing --ai against a remote target: it spends real AI quota. Run AI load locally only.');
  process.exit(2);
}
if (args.includes('--check')) {
  console.log(`check ok: base=${base} vus=${vus} iterations=${iterations} book=${book} ai=${ai} local=${local} (no network traffic sent)`);
  process.exit(0);
}

const steps = new Map(); // step -> {times:[], errors, statuses:Map}
function record(step, ms, status) {
  if (!steps.has(step)) steps.set(step, { times: [], errors: 0, statuses: new Map() });
  const s = steps.get(step);
  s.times.push(ms);
  s.statuses.set(status, (s.statuses.get(status) || 0) + 1);
  const contention = step === 'booking_create' && (status === 409 || status === 422);
  const aiUnconfigured = step === 'ai_chat' && status === 503;
  if (status >= 400 && !contention && !aiUnconfigured) s.errors++;
}
async function call(step, token, method, path, body) {
  const start = performance.now();
  let status = 0, json = null;
  try {
    const res = await fetch(base + path, {
      signal: AbortSignal.timeout(15_000),
      method,
      headers: {
        Accept: 'application/json',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(body ? { 'Content-Type': 'application/json' } : {}),
      },
      body: body ? JSON.stringify(body) : undefined,
    });
    status = res.status;
    const text = await res.text();
    try { json = JSON.parse(text); } catch { /* non-JSON body */ }
  } catch { status = 0; }
  record(step, performance.now() - start, status);
  return { status, json };
}

const tokens = [];
for (let i = 0; i < vus; i++) {
  const { status, json } = await call('demo_login', null, 'POST', '/api/learner/demo-login/student');
  const token = json?.data?.token?.access_token ?? json?.token?.access_token;
  if (status !== 200 || !token) { console.error(`demo-login failed (${status}); is the server seeded and running at ${base}?`); process.exit(1); }
  tokens.push(token);
}
let lessonId = null;
if (book) {
  const { json } = await call('courses_list', tokens[0], 'GET', '/api/learner/courses');
  lessonId = json?.data?.courses?.[0]?.id ?? null;
  if (!lessonId) console.log('NOTE --book set but no courses returned; booking writes skipped.');
}

let next = 0;
async function worker(vu) {
  const token = tokens[vu % tokens.length];
  while (next < iterations) {
    next++;
    const start = await call('exam_start', token, 'POST', '/api/learner/practice', { count: 5, language: 'en' });
    if (start.status === 200 && start.json?.data?.id) {
      const answers = {};
      for (const q of start.json.data.questions ?? []) answers[q.id] = 'A';
      await call('exam_submit', token, 'POST', `/api/learner/practice/${start.json.data.id}`, { answers });
    }
    await call('courses_list', token, 'GET', '/api/learner/courses');
    await call('bookings_list', token, 'GET', '/api/learner/bookings');
    if (book && lessonId) {
      const booked = await call('booking_create', token, 'POST', `/api/learner/courses/${lessonId}/book`);
      let bookingId = booked.json?.data?.booking?.id ?? booked.json?.data?.id ?? null;
      if (!bookingId && booked.status < 300) {
        const mine = await call('bookings_list', token, 'GET', '/api/learner/bookings');
        bookingId = mine.json?.data?.bookings?.[0]?.id ?? null;
      }
      if (bookingId) await call('booking_cancel', token, 'DELETE', `/api/learner/bookings/${bookingId}`);
    }
    if (ai) await call('ai_chat', token, 'POST', '/api/learner/chat', { message: 'What should I check before starting the car?' });
  }
}
const t0 = performance.now();
await Promise.all(Array.from({ length: vus }, (_, i) => worker(i)));
const wallS = (performance.now() - t0) / 1000;

const pct = (sorted, p) => Math.round(sorted[Math.min(sorted.length - 1, Math.floor(p * sorted.length))]);
const p95Limits = { exam_start: 3000, exam_submit: 3000, courses_list: 2000, bookings_list: 2000 };
let failed = false;
console.log(`base=${base} vus=${vus} iterations=${iterations} book=${book} ai=${ai} wall=${wallS.toFixed(1)}s`);
for (const [step, s] of steps) {
  const sorted = [...s.times].sort((a, b) => a - b);
  const errRate = s.errors / s.times.length;
  const statuses = [...s.statuses].map(([k, v]) => `${k}x${v}`).join(' ');
  console.log(`${step}: n=${s.times.length} errors=${s.errors} (${statuses}) p50=${pct(sorted, 0.5)}ms p95=${pct(sorted, 0.95)}ms max=${Math.round(sorted.at(-1))}ms`);
  if (errRate > 0.05) { console.log(`  FAIL error rate ${(errRate * 100).toFixed(1)}% > 5%`); failed = true; }
  if (p95Limits[step] && pct(sorted, 0.95) > p95Limits[step]) { console.log(`  FAIL p95 > ${p95Limits[step]}ms`); failed = true; }
}
process.exit(failed ? 1 : 0);
