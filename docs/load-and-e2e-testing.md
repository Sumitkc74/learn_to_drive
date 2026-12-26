# Load, stress and browser end-to-end testing

Added Dec 25, 2026 (Slice B). Nothing here has been run against the
live demo, and no throughput figure is quoted until a run is recorded
in [quality.md](quality.md) with its date, target and settings.

## Safety rules (read first)

- The live demo is a 0.2 vCPU / 512 MB free container. **Do not load
  test it** without explicit approval; the scripts default to
  `http://127.0.0.1:8000` and refuse remote targets unless
  `--allow-remote` (Node) / an explicit `BASE_URL` (k6) is given.
- Demo logins create isolated demo accounts (pruned after 7 days) and
  are throttled to 10/min/IP, so each virtual user reuses one demo
  student instead of logging in per iteration.
- Booking writes are opt-in (`--book` / `BOOK=1`) and cancel what they
  book. Seat contention (409/422) is counted separately, not as an
  error.
- AI chat is opt-in (`--ai` / `AI=1`): it spends Gemini quota and is
  throttled to 5/min/user. A 503 means the instance has no Gemini key
  configured and is reported as "not configured", not a failure.

## Load / stress

Flows per iteration: start a 5-question exam session and submit it
(graded), list courses, list my bookings, optionally book + cancel a
lesson, optionally send one AI chat message. Thresholds (a starting
bar for a small local/staging instance, not a production SLO): error
rate under 5%, p95 under 3 s for exam start/submit, under 2 s for
course/booking lists.

k6 (preferred for real stress runs, staged VUs, cloud output):

```powershell
k6 run scripts/load/k6-exam-booking-ai.js
$env:VUS=5; $env:ITERATIONS=50; k6 run scripts/load/k6-exam-booking-ai.js
$env:BOOK=1; k6 run scripts/load/k6-exam-booking-ai.js   # booking writes
$env:AI=1;   k6 run scripts/load/k6-exam-booking-ai.js   # spends AI quota
```

No-dependency Node runner (same flows, small local runs):

```powershell
node scripts/load/load-local.mjs --vus 3 --iterations 10
node scripts/load/load-local.mjs --vus 3 --iterations 10 --book
```

The older `scripts/load-test.mjs` remains the guest-page GET check.

Local target: `php artisan serve` in `backend/` against a seeded
local database (demo student needs published questions; booking needs
a seeded lesson). Record any quoted result in quality.md with date,
target hardware, VUs, iterations and the per-step p50/p95/errors.

## Browser end-to-end

Playwright specs live in `e2e/` (own `package.json`, desktop +
mobile projects):

- `e2e/tests/student.spec.ts` — demo student: account, bookings,
  full practice session (start → answer → graded), admin denied.
- `e2e/tests/school.spec.ts` — guest school browse/detail (including
  the Partner/Listed label and listing source on cards and detail),
  compare, lessons, school centre sign-in gate; staff tests run only
  when `E2E_SCHOOL_EMAIL` / `E2E_SCHOOL_PASSWORD` name a real
  school-staff account (the demo data has no such login) and skip
  cleanly otherwise. Staff tests are read-only (sign in once, reuse
  the session — login is rate-limited — and open pages; no form is
  ever submitted): school centre → partner page, students and report
  pages (needs `E2E_SCHOOL_ID`), instructor lessons page (skips for
  Owner/Manager-only accounts, which get 403 there), and session
  persistence across centre/instructor pages. Write flows stay in
  PHPUnit so e2e cannot create real-looking school data.
- `e2e/tests/admin.spec.ts` — read-only demo admin: dashboard,
  schools, lesson bookings, and a mutating POST refused with 403.

```powershell
cd e2e
npm install
npx playwright install chromium
$env:E2E_BASE_URL="http://127.0.0.1:8000"; npm test
```

Without a browser binary, `scripts/e2e-workflows.mjs` runs the same
student/school/admin workflows over real HTTP with cookies and CSRF
(the exact forms a user clicks):

```powershell
node scripts/e2e-workflows.mjs http://127.0.0.1:8000
node scripts/e2e-smoke.mjs http://127.0.0.1:8000   # guest page smoke
```

## CI notes

- `.github/workflows/tests.yml` runs PHPUnit with `set -o pipefail`
  before `| tee`, so a failing suite cannot be masked by tee's exit
  code, and adds a `backend-postgres` job running the same suite
  against a PostgreSQL 16 service (production is Aiven PostgreSQL;
  the main job stays on SQLite for speed/coverage). The exact Aiven
  major version is not recorded in the repo — check the Aiven console
  and align the service image if it differs. The job first asserts
  the app really connected via pgsql, so it cannot silently fall back
  to SQLite.
- CI PHP is 8.3 in both workflows, matching the deployed image
  (`backend/Dockerfile`: `php:8.3-apache`); bump both together.
- Workflow files are not pushed by the GitHub connector (no
  Workflows permission): edit them through the GitHub web UI.

## First local run (Dec 25, 2026, verification only)

Against a throwaway local instance (PHP 8.3 built-in server, 4
workers, SQLite scratch DB seeded with 10 questions / 1 school /
5 lessons — not production-like, numbers prove the scripts work,
nothing more):

- `load-local.mjs --vus 2 --iterations 6 --book`: exam start/submit,
  courses, bookings and booking cancel all 200 (p95 roughly
  0.9–1.6 s on this shared VM); 2 of 6 booking creates returned 500
  with SQLite "database is locked" under concurrent writes. That is
  a local-SQLite artifact: judge booking concurrency on PostgreSQL
  (staging), where row locking applies, not on SQLite.
- `load-local.mjs --vus 1 --iterations 2 --ai`: AI chat returned 503
  (no Gemini key locally) and was reported as not-configured.
- `scripts/e2e-workflows.mjs`: 18/18 checks passed (guest school
  browsing, demo student exam start → submit → graded, bookings,
  admin denied for student, demo admin dashboard/schools, demo-admin
  mutation refused 403).
- Playwright (`e2e/`, Chromium): desktop 8 passed / 1 skipped,
  mobile (Pixel 7) 8 passed / 1 skipped. The skip is the
  school-staff test, which needs `E2E_SCHOOL_EMAIL` /
  `E2E_SCHOOL_PASSWORD` for a real staff account.

- Slice B local run (Dec 25, 2026): `school.spec.ts` against a
  throwaway local instance (scratch SQLite, 1 partner school, Owner
  + Instructor fixture accounts): **14 passed, 2 skipped** across
  desktop + mobile (the skips are the instructor-lessons test under
  the Owner fixture; run under the Instructor fixture it passed
  2/2). Without `E2E_SCHOOL_EMAIL` the staff tests skip cleanly.
  Note: the local server's `APP_URL` must match `E2E_BASE_URL`
  (host and port) or in-page links leave the test instance.
