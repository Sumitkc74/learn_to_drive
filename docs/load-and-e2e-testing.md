# Load, stress and browser end-to-end testing

Added Dec 25, 2026 (Slice B). Nothing here has been run against the
live demo, and no throughput figure is quoted until a run is recorded
in [quality.md](quality.md) with its date, target and settings.

## Safety rules (read first)

- The live demo is a 0.2 vCPU / 512 MB free container. **Do not load
  test it** without explicit approval; the scripts default to
  `http://127.0.0.1:8000` and refuse remote targets unless
  `--allow-remote` (Node) / an explicit `BASE_URL` (k6) is given.
- Demo logins create one isolated private demo copy per visitor with five role accounts (pruned after 24 hours) and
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
- `e2e/tests/learner-flows.spec.ts` — sign-up (real account, gated
  behind `E2E_ALLOW_SIGNUP=1`, local/staging only, unique
  `example.test` address), mock exam via the demo student (start →
  answer all → graded Mock result pass/fail line), booking
  book → confirmed → cancel via the demo student (practice booking),
  and a last-seat race: two simultaneous booking POSTs from two
  demo-student sessions at the same lesson must produce exactly one
  winner (redirect to bookings) and one clean loser. The race is
  gated behind `E2E_ALLOW_BOOKING_RACE=1` for local/staging
  **PostgreSQL** only (see the 30 Dec 2026 run below for why).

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
  against a PostgreSQL 18 service (production is Aiven PostgreSQL
  18, and the job installs the 18 client so the backup drill's
  `pg_dump` matches; the main job stays on SQLite for
  speed/coverage). The job first asserts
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

## Concurrency benchmark — booking seat contention (procedure)

Purpose: prove many learners racing for the last seat produce one
booking and clean 409/422 contention responses, never a 500 or a
double-booking. Judge this on PostgreSQL (staging), where row
locking applies; local SQLite serialises writes and reports
"database is locked" instead (see the Dec 25, 2026 local run).

1. On staging, seed one bookable lesson with 1 seat (or note the
   seat count of the first bookable lesson — the scripts book the
   first course returned).
2. Run more virtual users than seats, booking enabled:

   ```powershell
   node scripts/load/load-local.mjs --base http://127.0.0.1:8000 --vus 10 --iterations 10 --book
   # or k6: $env:BOOK=1; $env:VUS=10; $env:ITERATIONS=10; k6 run scripts/load/k6-exam-booking-ai.js
   ```

   Point the base URL at staging only, never the live demo, and
   keep `--allow-remote` off for local runs.
3. Expected: `booking_create` successes no more than the seat count
   per round (each success cancels before the next iteration),
   contention counted separately as 409/422, error rate under the
   5% threshold, no 500s. A 500 or successes above the seat count
   is a failure to investigate, not a number to quote.
4. Record the run below with date, target, database, VUs,
   iterations, seats, successes/contention/errors and per-step
   p50/p95. No staging concurrency run has been recorded yet — the
   only recorded run is the local SQLite one above, which does not
   prove seat contention.

| Date | Target / DB | VUs × iterations | Seats | Booked / contention / errors | p95 booking_create | Notes |
| --- | --- | --- | --- | --- | --- | --- |
| — | not run yet | — | — | — | — | staging run pending |

## Local benchmark substitute — run 28 Dec 2026

Substitute, not staging/production capacity. Target: throwaway
local instance on the shared build VM (4 vCPU visible, memory
mostly used by other work), PHP 8.3.24 built-in server with
`PHP_CLI_SERVER_WORKERS=4`, scratch SQLite database migrated fresh
with 60 synthetic published questions, no schools/lessons seeded,
no booking writes, no AI. Numbers show the flows work under mild
concurrency on this VM; they say nothing about the 0.2 vCPU /
512 MB live container or a PostgreSQL staging instance.

`node scripts/load/load-local.mjs --base http://127.0.0.1:8123 --vus 3 --iterations 30`
(wall 26.4 s, exit 1 on the error-rate threshold):

| Step | n | Errors | p50 | p95 | max |
| --- | --- | --- | --- | --- | --- |
| demo_login | 3 | 0 | 398 ms | 461 ms | 461 ms |
| exam_start | 30 | 0 | 620 ms | 910 ms | 1,146 ms |
| exam_submit | 30 | 2 × 500 | 684 ms | 876 ms | 889 ms |
| courses_list | 30 | 0 | 682 ms | 800 ms | 804 ms |
| bookings_list | 30 | 0 | 595 ms | 875 ms | 1,111 ms |

Both 500s were SQLite `database is locked` on the exam-submit
update — the known local-SQLite write-serialisation artifact (same
as the Dec 25 run), not an application error path. Judge write
concurrency on PostgreSQL.

`node scripts/load-test.mjs http://127.0.0.1:8123 100 10` (guest
pages `/`, `/learn/schools`, `/learn/driving-lessons`,
`/learn/library`): 100 requests, concurrency 10, 0 errors,
p50 1,585 ms, p95 3,106 ms, max 5,327 ms. Guest pages render
against an almost-empty database here, so this is a floor for
render cost on a contended VM, not a capacity figure.

Concurrency tests, same day:
`phpunit --filter 'BookingConcurrencyTest|PostgresParallelConcurrencyTest'`
→ 5 passed (31 assertions), 4 skipped. The skipped four are the
true parallel races in `PostgresParallelConcurrencyTest` (last-seat,
overlapping lessons, instructor/vehicle double-booking, waitlist),
which need PostgreSQL + pcntl and run in the CI `backend-postgres`
job; they have not been executed on this VM. The staging
seat-contention run in the table above is still pending.

Re-check 28 Dec 2026: `BookingConcurrencyTest|PostgresParallelConcurrencyTest`
→ 5 passed (31 assertions), 4 skipped (Postgres parallel races,
CI-only). No staging instance exists to run the seat-contention
benchmark against; that row stays pending, not substituted away.

## Learner-flows run — 30 Dec 2026 (local, throwaway SQLite)

Target: local PHP 8.3 built-in server (4 workers) against a scratch
SQLite database migrated fresh and seeded (1,118 questions, 46
lessons, 22 schools; `APP_URL` matching `E2E_BASE_URL`). Not
production-like; this proves the specs work, nothing about capacity.

- Desktop: sign-up, mock exam, booking **3 passed**, last-seat race
  skipped (gate off). Mobile (Pixel 7): mock exam and booking
  passed; sign-up failed once on the one-time "account is ready"
  flash assertion and passed on re-run — the spec now asserts the
  durable signed-in state instead of the flash.
- Last-seat race run once on this SQLite instance with the gate on:
  **302 (winner) + 500 (loser)** — the known SQLite "database is
  locked" artifact, not a clean validation response. So the
  exactly-one-winner invariant through real HTTP sessions/CSRF is
  **written but unproven**: it needs a local/staging PostgreSQL
  instance with a seeded 1-seat future lesson, run as
  `E2E_ALLOW_BOOKING_RACE=1 npx playwright test
  tests/learner-flows.spec.ts -g "last seat"`. Until that run is
  recorded here, the authoritative race proof remains
  `PostgresParallelConcurrencyTest::test_parallel_last_seat_exactly_one_winner`
  (8 forked racers on separate Postgres connections, exactly 1
  winner + 7 validation failures + 1 Booked row) in the CI
  `backend-postgres` job, plus the sequential
  `BookingConcurrencyTest` cases. The browser race adds HTTP/session
  coverage on top of that; it does not replace it.

## Local substitute smoke — 31 Dec 2026 (not staging)

No staging instance exists, so the staging seat-contention row
above stays "not run yet"; this is the labelled substitute.
`scripts/load/load-local.mjs` was hardened (argument bounds:
`--vus` 1–20, `--iterations` 1–500; `--ai` refused against remote
targets so quota cannot be spent by accident; 15 s fetch timeout)
and gained a no-network `--check` mode. Smoke run 31 Dec 2026:

- `node scripts/load/load-local.mjs --check` → `check ok:
  base=http://127.0.0.1:8000 vus=3 iterations=10 book=false
  ai=false local=true`, exit 0, no traffic sent.
- `--base https://learn-to-drive.sumitkc74.com.np --check` →
  refused (non-local without `--allow-remote`), exit 2.
- `--vus 99 --check` → refused, exit 2. Remote `--allow-remote
  --ai --check` → refused, exit 2.
- `--base http://127.0.0.1:9 --vus 1 --iterations 1` (nothing
  listening) → clean `demo-login failed (0)` message, exit 1, no
  writes.

This proves the script's safety rails and error path only. The
last recorded flow numbers remain the 28 Dec 2026 local substitute
above; capacity and seat contention still need a staging
PostgreSQL instance (procedure above) — see
[review-25-tracker.md](review-25-tracker.md) C4.

## Local PostgreSQL load run — 1 Jan 2027 (bounded, not staging)

Target: throwaway local instance (PHP 8.3.32 built-in server,
`PHP_CLI_SERVER_WORKERS=4`) against embedded PostgreSQL 18.4 on
the shared build VM, migrated fresh and seeded (1,118 questions,
demo scenarios on). Never the live demo. This is the first
recorded load run on PostgreSQL instead of SQLite.

`node scripts/load/load-local.mjs --base http://127.0.0.1:8124 --vus 3 --iterations 20 --book`
(wall 53.7 s, exit 1 on thresholds):

| Step | n | Errors | p50 | p95 | max |
| --- | --- | --- | --- | --- | --- |
| demo_login | 3 | 0 | 1,486 ms | 1,519 ms | 1,519 ms |
| courses_list | 21 | 0 | 2,288 ms | 3,799 ms | 4,592 ms |
| exam_start | 20 | 5 × 429 | 1,597 ms | 3,404 ms | 3,404 ms |
| exam_submit | 15 | 0 | 1,687 ms | 2,683 ms | 2,683 ms |
| bookings_list | 20 | 0 | 1,507 ms | 2,603 ms | 2,603 ms |
| booking_create | 20 | 5 × 429 (15 × 422 contention) | 1,016 ms | 2,589 ms | 2,589 ms |

Reading it honestly: **zero 500s and no "database is locked"** —
the SQLite write-serialisation artifact from the Dec 25/28 runs
does not occur on PostgreSQL, and booking contention answered
422. The threshold failures are the app's own rate limits (429 on
exam start / booking create at this iteration rate) and p95
latency on a contended shared VM with the PHP built-in server —
not a capacity figure for the live container or a staging
instance. Same cluster, clean env:
`PostgresParallelConcurrencyTest` 5/5 (21 assertions) and
`BookingConcurrencyTest` 5/5 (31 assertions). The staging
seat-contention row above remains "not run yet"; this local
PostgreSQL run does not replace it.
