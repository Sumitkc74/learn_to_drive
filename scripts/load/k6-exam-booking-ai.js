// k6 load/stress script: exam sessions, bookings, AI chat.
// Docs + safety rules: docs/load-and-e2e-testing.md
//
//   k6 run scripts/load/k6-exam-booking-ai.js
//   BASE_URL=http://127.0.0.1:8000 VUS=5 ITERATIONS=20 k6 run scripts/load/k6-exam-booking-ai.js
//   BOOK=1 k6 run ...   # also book + cancel a lesson (writes; local/staging only)
//   AI=1   k6 run ...   # also call the premium chat (spends Gemini quota; throttle 5/min/user)
//
// Defaults target localhost and never write bookings or spend AI quota.
// Do not point this at the live demo without explicit approval: it is a
// 0.2 vCPU / 512 MB free container and demo-login is throttled 10/min/IP.
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';

const BASE = (__ENV.BASE_URL || 'http://127.0.0.1:8000').replace(/\/$/, '');
const VUS = Number(__ENV.VUS || 3);
const ITERATIONS = Number(__ENV.ITERATIONS || 10);
const BOOK = __ENV.BOOK === '1';
const AI = __ENV.AI === '1';

export const options = {
  scenarios: {
    exam_booking: {
      executor: 'shared-iterations',
      vus: VUS,
      iterations: ITERATIONS,
      maxDuration: __ENV.MAX_DURATION || '5m',
    },
  },
  thresholds: {
    // A starting bar for a small local/staging instance, not a prod SLO.
    http_req_failed: ['rate<0.05'],
    'http_req_duration{step:exam_start}': ['p(95)<3000'],
    'http_req_duration{step:exam_submit}': ['p(95)<3000'],
    'http_req_duration{step:bookings_list}': ['p(95)<2000'],
    'http_req_duration{step:courses_list}': ['p(95)<2000'],
  },
};

const bookingContention = new Counter('booking_contention_409_422');
const aiNotConfigured = new Counter('ai_not_configured_503');

// One isolated demo student per VU, created once in setup (demo-login is
// throttled 10/min/IP, so creating one per iteration would self-throttle).
export function setup() {
  const tokens = [];
  for (let i = 0; i < VUS; i++) {
    const res = http.post(`${BASE}/api/learner/demo-login/student`, null, {
      headers: { Accept: 'application/json' },
    });
    if (res.status !== 200) throw new Error(`demo-login failed: ${res.status} ${res.body}`);
    tokens.push(res.json('data.token.access_token') || res.json('token.access_token'));
  }
  // First bookable lesson id, only needed for BOOK=1.
  let lessonId = null;
  if (BOOK) {
    const courses = http.get(`${BASE}/api/learner/courses`, { headers: { Accept: 'application/json' } });
    const list = courses.json('data.courses') || [];
    if (list.length) lessonId = list[0].id;
  }
  return { tokens, lessonId };
}

export default function (data) {
  const token = data.tokens[(__VU - 1) % data.tokens.length];
  const auth = { headers: { Accept: 'application/json', Authorization: `Bearer ${token}` } };
  const json = { headers: { ...auth.headers, 'Content-Type': 'application/json' } };

  // --- Exam session: start (5 questions) -> submit all "A" ---
  const start = http.post(`${BASE}/api/learner/practice`, JSON.stringify({ count: 5, language: 'en' }), {
    ...json, tags: { step: 'exam_start' },
  });
  check(start, { 'exam start 200': (r) => r.status === 200 });
  if (start.status === 200) {
    const attempt = start.json('data');
    const answers = {};
    (attempt.questions || []).forEach((q) => { answers[q.id] = 'A'; });
    const submit = http.post(`${BASE}/api/learner/practice/${attempt.id}`,
      JSON.stringify({ answers }), { ...json, tags: { step: 'exam_submit' } });
    check(submit, {
      'exam submit 200': (r) => r.status === 200,
      'exam graded': (r) => r.json('data.completed_at') !== null,
    });
  }

  // --- Bookings: list courses + my bookings; optionally book/cancel ---
  const courses = http.get(`${BASE}/api/learner/courses`, { ...auth, tags: { step: 'courses_list' } });
  check(courses, { 'courses 200': (r) => r.status === 200 });
  const bookings = http.get(`${BASE}/api/learner/bookings`, { ...auth, tags: { step: 'bookings_list' } });
  check(bookings, { 'bookings 200': (r) => r.status === 200 });

  if (BOOK && data.lessonId) {
    const book = http.post(`${BASE}/api/learner/courses/${data.lessonId}/book`, null,
      { ...auth, tags: { step: 'booking_create' } });
    // Seat contention (409/422) is an expected outcome under load, not
    // a server error; count it separately instead of failing the run.
    if (book.status === 409 || book.status === 422) bookingContention.add(1);
    check(book, { 'book 2xx or contention': (r) => r.status < 300 || r.status === 409 || r.status === 422 });
    // Clean up so repeated runs do not fill the lesson. Booking id
    // shape varies by response; fall back to listing bookings.
    let bookingId = null;
    try { bookingId = book.json('data.booking.id') || book.json('data.id'); } catch (e) { /* ignore */ }
    if (!bookingId && book.status < 300) {
      const mine = http.get(`${BASE}/api/learner/bookings`, auth);
      const list = mine.json('data.bookings') || [];
      if (list.length) bookingId = list[0].id;
    }
    if (bookingId) {
      http.del(`${BASE}/api/learner/bookings/${bookingId}`, null, { ...auth, tags: { step: 'booking_cancel' } });
    }
  }

  // --- AI chat (opt-in: spends Gemini quota, throttle 5/min/user) ---
  if (AI) {
    const chat = http.post(`${BASE}/api/learner/chat`,
      JSON.stringify({ message: 'What should I check before starting the car?' }),
      { ...json, tags: { step: 'ai_chat' }, timeout: '60s' });
    if (chat.status === 503) aiNotConfigured.add(1); // no Gemini key on this instance
    check(chat, { 'ai chat 200 or 503-unconfigured': (r) => r.status === 200 || r.status === 503 });
  }

  sleep(Number(__ENV.THINK_TIME || 1));
}
