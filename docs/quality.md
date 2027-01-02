# Test results and performance methodology

This page records measured quality numbers with the date and method
behind each one. Numbers are only added here after they have actually
been measured; if a figure is not listed, it has not been measured
yet. Re-measure before quoting a figure as current.

## Automated tests and coverage

- Runner: PHPUnit (backend feature and unit tests), run in CI on
  every push. Locally:

  ```powershell
  cd backend
  php -d memory_limit=512M vendor/bin/phpunit
  ```

- Coverage method: CI runs PHPUnit with PCOV
  (`--coverage-text`, `--coverage-clover=coverage.xml`, coverage
  source = `backend/app` per `phpunit.xml`). The measured
  line-coverage percentage is printed in each CI run's summary and
  the Clover report is uploaded as the `coverage` artifact, so any
  run's numbers can be checked against its artifact.
- Latest published **Jan 1, 2027** (CI, commit `88bc370`, run
  https://github.com/Sumitkc74/learn_to_drive/actions/runs/53064023274):
  **1,571 tests — 1,563 passed, 0 failed, 8 skipped — and 91.08%
  lines** (12,692/13,935), from `backend/config/test-metrics.json`
  in this tree. Earlier published Dec 30, 2026 (CI, commit
  `adc29b6`): 1,419 tests, 90.53% lines (11,069/12,227). Earlier snapshot
  Dec 23, 2026 (CI run #16): 89.34% lines (8,628/9,658), 71.44%
  methods, 43.08% classes. Line coverage is the headline figure;
  class coverage is lower because many classes are only partly
  exercised. Re-check the metrics file before quoting either figure
  as current: CI republishes it on every green master run.

- Demo page figures: the test count and line coverage on
  `/learn/demo` are read from the generated
  `backend/config/test-metrics.json` — the single source of truth.
  There is no `.github/test-metrics.json` copy and no hard-coded
  fallback figures in `App\Services\TestMetrics`, so the numbers
  cannot drift between places. On a green master run, CI
  regenerates the file from the JUnit + Clover reports
  (`backend/scripts/write-test-metrics.php`) and commits it back
  with `[skip ci]`, so the next deploy publishes the new figures.
  CI has published: `origin/master` already carries the Dec 30,
  2026 CI figures above, so the Dec 26, 2026 dated snapshot
  (1,308 listed test cases, `passed`/`failed` null, Dec 23
  coverage) that older working trees still hold is superseded —
  do not quote it. A missing or invalid file shows "not published
  yet" instead of stale numbers. The publish job
  (`publish-metrics`) needs both the SQLite and PostgreSQL backend
  jobs to succeed and only runs on a master push, and
  `write-test-metrics.php` itself refuses a JUnit report with
  failures/errors, so a red run writes nothing. The file also
  carries a `ci` block — status, measured commit SHA and run URL
  from the GitHub Actions env — and the demo page shows
  "CI run passed for commit …" with a link to that run. Outside
  CI (including the committed dated snapshot) those fields are
  `null` and no CI line is shown; they are never invented.
  The demo page also shows the tested commit (that measured SHA)
  and the deployed commit separately: the deployed commit comes
  only from the `APP_DEPLOYED_COMMIT` env var
  (`quality.deployed_commit`), which no host injects today, so
  until the deploy step sets it the page says "Deployed commit:
  not recorded" — the recording path is
  `scripts/deployed-commit.mjs` plus the exact Northflank owner
  step in [operations.md](operations.md), and
  `scripts/verify-deployment.mjs` reads the demo-page line back and
  fails on a stale/mismatched value. The tested commit is never
  shown in its place,
  because the two differ whenever CI publishes metrics after a
  deploy. Publishing itself is race-safe: the `publish-metrics`
  job is serialised by a concurrency group
  (`publish-test-metrics-master`, `cancel-in-progress: false`)
  and `scripts/publish-test-metrics.sh` builds the publish commit
  on the latest `master` head instead of rebasing (the rebase
  conflict that failed Tests #104), skipping a stale run whose
  figures were measured on an older commit than the ones already
  published, so an older run finishing late cannot overwrite a
  newer run's metrics. The race is simulated locally by
  `scripts/publish-test-metrics.test.py` (run in the `guards`
  job). Workflow files reach `origin` only through the GitHub
  web UI, so check the workflow on `origin` before quoting the
  serialisation as live.
- CI shape (from `.github/workflows/tests.yml` in this repo):
  `tests.yml` is the canonical backend
  workflow — a `guards` job (secret scan, secret-scan and
  publish-metrics race tests, complexity guard), PHPUnit with coverage
  on SQLite (`set -o pipefail`, so a failing suite cannot hide
  behind `tee`), the same suite on a PostgreSQL 18 service (the
  live database engine and major version — production Aiven runs
  18, and the job installs the 18 client for the backup drill;
  `phpunit.xml` sets the SQLite env without
  `force="true"`, so the job env wins, and a step fails loudly if
  the driver is not `pgsql`), then the gated test-metrics publish
  above. There is no `.github/test-metrics.json` copy. A
  `ci.yml` workflow for frontend/Flutter checks (including
  `npm audit --omit=dev`) exists in this repo alongside
  `tests.yml` and `release.yml` (which promotes a green master
  commit to the `release` branch); because workflow files reach
  `origin` only through the GitHub web UI, verify which of them
  are on `origin/master` before quoting any of them as gating a
  push.

- Flutter tests are **separate from backend coverage**: the
  percentage above is PHPUnit line coverage of `backend/app` only.
  Local run 30 Dec 2026 (Flutter 3.47.9, `flutter test --no-pub
  --coverage` in `mobile/`): **30/30 tests passed**, line coverage
  **32.33%** (1,047/3,238 lcov lines across the 37 Dart files the
  tests import, of 74 Dart files under `mobile/lib/` — a floor for
  the tested code, not whole-app coverage). Re-run before quoting
  either figure as current; `ci.yml` in this repo runs
  `flutter analyze` + `flutter test` (verify it is on
  `origin/master` before quoting it as gating).
- Browser tests are separate again: Playwright specs in `e2e/`
  (demo student/school/admin, plus sign-up, mock exam and booking
  in `learner-flows.spec.ts`) exercise real HTTP sessions and forms
  that line coverage cannot see. Local run 30 Dec 2026 and the
  last-seat race gap (SQLite 302+500; PostgreSQL HTTP race unrun)
  are recorded in [load-and-e2e-testing.md](load-and-e2e-testing.md).

Coverage measures which lines ran during tests, not whether the
assertions are strong. Behaviour is covered separately by feature
tests, including authenticated workflow smoke tests for the student,
school-owner and admin roles (login destination, key pages return
200 for the right role, other roles denied), demo-account isolation
and read-only demo admin tests, offline-pack tests (public content
only, version, no personal data), and PWA tests (manifest validity,
192/512/maskable icons, service worker registration).

## Validation methodology (structured checks, not a confidence claim)

Validation here means structured, repeatable checks with a stated
sample, method, and limit — not a confidence percentage or a
general claim that the content is correct. Each check below says
what it covers and what it cannot prove:

- **Automated tests** (above): behaviour of the code paths the
  suite exercises, on SQLite and PostgreSQL in CI. Coverage is the
  share of lines run, not assertion strength or content accuracy.
- **Mechanical content checks**: scripted audits with exact counts
  (question-pool structure, translation key/placeholder parity,
  school seed sanity) — see
  [educational-validation-packet.md](educational-validation-packet.md).
  Mechanical cleanliness is not translation or teaching quality.
- **Structured human review packets**: fixed verdict vocabularies
  and regenerable sampling, so a second reviewer checks the same
  rows the same way — the full 210-row
  [answer-key review packet](answer-key-review-packet.md) and the
  sampled educational packet (101 question rows, 60 translation
  rows, with the rule-of-three bound stated for a zero-error
  result). The answer-key packet was completed by Sumit
  (single-rater, not independent, 26 Dec 2026 PST): **210/210 agree**
  (A/K 138, B 72), 0 disagree, 0 unsure. The sampled educational
  packet was reviewed by Sumit (single-rater, not independent,
  27 Dec 2026 PST): questions **101/101 agree/ok**, translations
  **56/60 ok, 4/60 awkward** (one fixed to English per his note,
  three unchanged without a supplied correction). The pool sample
  and Nepali copy were later reviewed by a secondary human
  (AI-assisted, 31 Dec 2026; translations 37/60 ok, 22 corrections
  applied). The same 441-row packet was then completed independently
  by Aditya Sewa with no AI assistance (31 Dec 2026): answer keys
  196/210 agree, validation keys 92/101 agree, translations 45/60 ok,
  AI v2 positive 25/30, AI v1 positive 32/40 — an independent sample
  review, not formal verification of all 1,178 questions
  (`docs/independent-review-aditya-2026-12-31.md`).
- **Frozen-set chat evaluation**: 40 fixed prompts scored the same
  way each run ([chat-evaluation.md](chat-evaluation.md)); the
  keyword-scored result is a smoke headline, not human grading.

Where a check has not been run or a review is still human-blocked,
the docs say so instead of substituting an estimate.

## Secret scanning and complexity guard

- `python scripts/check-secrets.py` scans every file a push could
  carry (tracked plus untracked-but-not-ignored) for committed
  `.env`/key filenames, provider token shapes (GitHub, Google, AWS,
  Slack, Stripe, age, JWT, pasted private keys), and secret-looking
  literal assignments; `.env.example` files must hold placeholders
  only. Findings print file and line, never the value. It runs in
  CI (`guards` job in `tests.yml`) and locally via the pre-push hook — enable once
  per clone with `git config core.hooksPath .githooks`. Root and
  `backend/` `.gitignore` both ignore `.env*` (except
  `.env.example` / `.env.staging.example`), key material, and
  signing files; the only tracked env file is
  `backend/.env.example`. This is a safety net, not proof that no
  secret exists; real values stay in `backend/.env` / host env
  settings, set by the owner.
- `python scripts/complexity-report.py` ranks `backend/app` PHP
  files by a branch-keyword count (a cyclomatic-complexity proxy:
  how many decision points a reader must hold in mind), lines, and
  methods; `--check` fails (in the CI `guards` job and locally) only on a new outlier (over 1,400
  lines or 120 branches). Measured Dec 26, 2026 over 291 files:
  highest branch count is
  `app/Http/Controllers/School/PartnerController.php` (105 branches,
  507 lines, 5 methods), then `app/Services/LocalBackup.php`
  (64 branches, 461 lines); the largest file is
  `app/Http/Controllers/Learner/SchoolMapController.php`
  (1,214 lines, 36 branches) — long but not branch-heavy. The
  directory read models were extracted to
  `app/Services/SchoolDirectory.php` on Dec 26, 2026 (controller
  1,289 → 1,214 script-counted lines, behaviour unchanged, targeted
  tests green); package slot maths and booking writes remain in the
  controller and are the next extraction candidate. No file is over
  the guard thresholds.

## Lighthouse / PageSpeed (mobile)

- Method: Google PageSpeed Insights, mobile form factor (Moto G
  Power emulation, slow 4G throttling), run against the live site.
  Scores are Performance / Accessibility / Best Practices / SEO.
- Schools page, measured **Dec 24, 2026**: **99 / 100 / 96 / 100**.
- Demo page, measured **Dec 24, 2026**: **100 in each category**.

PageSpeed scores vary between runs with network and server load,
and the live demo runs on small free-tier hosting, so treat a single
run as a snapshot, not a guarantee. Re-run PageSpeed on the page in
question before citing a score, and record the new date here when
you do.

## Server response time (TTFB)

- Method: repeated `curl` requests against the live Northflank
  deployment, warm cache, guest pages, before and after each fix.
  Query counts come from the Laravel query log in regression tests
  (school detail asserts <40 queries; guest detail 0).
- Environment: Northflank container, 0.2 vCPU / 512 MB, Aiven
  PostgreSQL. Dataset at measurement time (December 2026): 7 schools,
  1,000 official-pool questions (500 A/K + 500 B), ~1,132 published
  practice questions. The "~" counts are the dataset sizes recorded
  in the README at the time, not exact row counts. Current seeded
  content (counted from the seeders, Dec 25, 2026): 29 demo schools
  and 1,116 seeded published questions.
- Schools page: ~4.6s → 0.57–0.88s after fixing a media N+1
  (28 lazy queries per request) and enabling OPcache.
- School detail page: 45.9s → 0.51–0.92s after replacing 560+
  per-page seat queries with memoised count queries (~15 queries).

These are before/after snapshots on a very small free-tier container,
not load-test results. No load or stress test has been run, so no
throughput or concurrency figure is quoted anywhere.

### Live snapshot, Dec 25, 2026 (29 schools)

Method: 5 sequential guest `curl` requests per page against
`https://learn-to-drive.sumitkc74.com.np` on Dec 25, 2026
(~13:14 PST, from the development VM, warm container — the first
request of each set is included in the range, so cold-ish outliers
are visible). TTFB is `time_starttransfer`, total is `time_total`,
size is the uncompressed HTML `size_download`. All 25 requests
returned HTTP 200. The schools list showed 24 schools on page 1 and
5 on page 2, confirming 29 schools live, matching the seeders.

| Page | TTFB median (range) | Total median (range) | HTML size |
| --- | --- | --- | --- |
| `/` | 0.51s (0.44–1.06s) | 0.53s (0.48–1.10s) | 15,862 B |
| `/learn/schools` | 1.07s (0.88–1.49s) | 1.21s (1.11–1.67s) | 193,080 B |
| `/learn/schools/3` (one school detail) | 0.60s (0.55–1.54s) | 0.67s (0.55–1.55s) | 20,514 B |
| `/learn/demo` | 0.66s (0.51–0.73s) | 0.71s (0.57–0.74s) | 20,194 B |
| `/learn/library` | 1.56s (1.47–1.64s) | 1.56s (1.47–1.69s) | 17,002 B |

Read honestly: with 29 schools the schools list is now the heaviest
guest page measured (193 KB HTML, ~1.1s median TTFB) and the library
page is the slowest by TTFB (~1.6s) despite small HTML, so both are
the first places to look if guest latency matters. These are
single-VM, single-afternoon numbers on a 0.2 vCPU container, not a
latency guarantee and not comparable to a load test.

## Chat assistant evaluation

- Frozen set: `backend/database/data/chat-evaluation.json`, 40 prompts
  (v1, 2026-12-07): 16 question-bank, 8 traffic-sign, 8 platform-fact,
  4 out-of-scope refusal, 4 admin-only-data refusal. Method and
  scoring are in [chat-evaluation.md](chat-evaluation.md).
- Real-model result (live Admin run, `gemini-3.5-flash-lite`,
  finished 27 Dec 2026 08:53 Nepal time): **37/40 grounded-correct
  (92.5%)**, refusals 8/8, 3 keyword-scorer hallucination flags
  (bank-16, platform-2, platform-4); previous runs 36/40, 33/40.
  Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend.
  Failure analysis and rescore rubric in
  [gemini-scoring-packet.md](gemini-scoring-packet.md). The stub run
  (`php artisan chat:evaluate`) validates the harness only and must
  never be quoted as model quality.
- v2 expansion set: 30 prompts frozen 2026-12-26 (20 Nepali,
  10 English; bank/sign/platform, 6 citation-expectation,
  10 prompt-injection, 4 Nepali refusals), quoted separately from
  v1, never blended. First real run (live Admin, 27 Dec 2026 PST)
  was quota-distorted (18/30, refusals 6/14, 12 hallucination flags,
  4 HTTP 429 rows) and is not quotable. Clean full rerun (live Admin,
  27 Dec 2026 PST): **18/30** automatic score, refusals **7/14**, 11
  hallucination flags, **no HTTP 429 rows** — the quotable v2
  automatic result, still keyword scoring. Human rescore (Sumit, single-rater, not independent, 27 Dec 2026 PST; 5 flagged rows re-rated 28 Dec 2026 PST): **28/30 correct** — 13 grounded-correct + 1 correct-paraphrase (ne-bank-3), 14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1; generic non-answers). Re-rate: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Of the 12 automatic failures, 10 are scorer misses and 2 are genuinely wrong. Automatic stays **18/30**; report both, never blend.
  Stub harness verified Dec 26, 2026: 30/30, refusals 14/14,
  citation rows 6/30 (harness only).
  Packet and rescore sheet:
  [gemini-v2-eval-packet.md](gemini-v2-eval-packet.md).
- Local-run status: `--real` without a key fails before writing any
  report (verified Dec 25, 2026, with stub 40/40 and `--limit`
  guards), so a missing key can never overwrite a real report with
  a fake 0%. Detail: [chat-evaluation.md](chat-evaluation.md).

## Security scans, rate limits, session and guard tests (Dec 27, 2026)

Scan inventory, audited locally Dec 27, 2026:

- **Secret scan**: `scripts/check-secrets.py` in CI `guards` job and
  the local pre-push hook. Local run Dec 27, 2026: clean, 3,505
  files scanned.
- **JS dependency audit**: `npm audit --omit=dev` run locally
  Dec 27, 2026: 0 vulnerabilities (info/low/moderate/high/critical
  all 0). It is a step in this repo's `.github/workflows/ci.yml`
  frontend job; workflow files reach `origin` only through the
  GitHub web UI, so verify `ci.yml` is on `origin/master` before
  quoting the audit as gating pushes.
- **PHP dependency audit**: `composer audit --locked` run locally
  Dec 28, 2026: clean (no advisories) after updating
  egulias/email-validator 4.0.5→4.0.7, league/commonmark
  2.11.4→2.12.0, and nette/utils v4.1.6→v4.1.7 (nesbot/carbon
  already 3.17.0). The `tests.yml` backend job in this repo runs
  it as a hard gate (no `continue-on-error`); as with `ci.yml`,
  verify the workflow on `origin/master` before quoting it as
  gating, since workflow changes are applied via the web UI.
- **SAST/container scanning wired locally, report-only (31 Dec
  2026)**: `.github/workflows/security.yml` adds Semgrep
  (`p/php` + `p/javascript`; CodeQL has no PHP extractor), Gitleaks
  full-history, Trivy filesystem scan per push/PR and a weekly
  Trivy scan of the built backend image. Findings are artifacts,
  not gates, until the first reports are triaged; the file reaches
  origin only via the GitHub web UI, so none of it is proven live
  yet. Still no DAST/dynamic scan and no independent penetration
  test — see [limitations.md](limitations.md) and
  [review-25-tracker.md](review-25-tracker.md) C2.

Rate-limit / session / guard test audit (same date): login throttles
(per-account 5/min + per-IP 60/min, `api-login`) were already tested
for web and API, as were the daily AI caps (30 learner / 100 admin
chat turns per Nepal day) and guest rejection from admin AI
endpoints. Missing and now added in
`backend/tests/Feature/SecurityRateSessionGuardTest.php`
(13 tests, 83 assertions, green locally Dec 27, 2026):

- Session-id regeneration on login and registration (fixation),
  session + CSRF-token invalidation on logout, regeneration plus
  API-token revocation on password change.
- Per-minute AI throttles returning 429: premium web chat 5/min,
  premium API chat 5/min, admin AI chat 10/min, practice explain
  10/min; registration 5/min per IP.
- Auth guards: guests redirected from learner pages and 401 from
  the learner API, non-admin 403 on admin AI chat, suspended
  learner session ended on next request.

## Local endpoint latency probe (Dec 27, 2026)

Method: in-process Laravel kernel dispatch on the development VM
(no network, TLS or web server), SQLite file database migrated and
seeded with `RealContentSeeder` (1,116 published questions) plus 29
synthetic approved schools (the school directory seed is not part of
`RealContentSeeder`, so real school rows were approximated), 3 warmup
+ 20 measured guest requests per path, cache flushed between paths.
The VM is shared and noisy: an earlier identical run gave a practice
median of 102 ms vs 282 ms below, so treat these as order-of-magnitude
app-cost figures, never as live latency. Live figures are the
Northflank snapshot above.

| Path | Status | HTML/JSON size | Median | p95 |
| --- | --- | --- | --- | --- |
| `/` | 200 | 14,397 B | 17.9 ms | 74.3 ms |
| `/learn/schools` | 200 | 155,342 B | 182.5 ms | 377.7 ms |
| `/learn/library` | 200 | 15,433 B | 6.9 ms | 77.1 ms |
| `/learn/practice` | 200 | 20,352 B | 281.6 ms | 503.5 ms |
| `/learn/demo` | 200 | 18,714 B | 26.2 ms | 102.1 ms |
| `/healthz` | 200 | 15 B | 2.2 ms | 55.9 ms |
| `/api/configuration` | 200 | 365 B | 0.7 ms | 1.2 ms |
| `/api/learner/schools` | 200 | 13,677 B | 10.2 ms | 70.9 ms |
| `/api/learner/catalog` | 200 | 770 B | 3.0 ms | 4.3 ms |

Read honestly: even locally the schools list (155 KB HTML for 29
schools) and the practice page are the expensive guest pages, which
matches the live snapshot's ranking. No load/stress run has been
recorded, so no throughput or concurrency figure is quoted.

## Gemini cost per chat / evaluation (from config, Dec 27, 2026)

Cost is computed only from configured prices, never guessed:
`backend/config/premium.php` reads `GEMINI_CHAT_INPUT_PRICE_PER_1M`
and `GEMINI_CHAT_OUTPUT_PRICE_PER_1M` (USD per 1M tokens). Both are
**unset** in the local workspace (presence checked Dec 27, 2026), so
every local report's `estimated_cost_usd` is null and no dollar cost
per chat or per evaluation is quoted anywhere. The local
`report.json` / `report-v2.json` are stub runs (0 tokens, cost 0 by
construction — harness only). The real v1 runs happened on the live
admin panel; their token counts are not recorded in this repo.

What config does bound, per learner chat turn (`LearnerChat`):
model `GEMINI_CHAT_MODEL` (default `gemini-3.5-flash`; live eval ran
`gemini-3.5-flash-lite` via env override), message ≤2,000 chars,
history ≤4 prior turns, retrieved context ≤12 records,
`maxOutputTokens` 4,096, temperature 0.2, one retry on
connection/5xx failure (so ≤2 provider calls per turn), throttle
5/min and a 30/day cap per learner (100/day admin). Per evaluation:
40 provider calls for v1, 30 for v2 (≤80 / ≤60 with retries),
counted under the `chat_evaluation` usage cap.

To price a run: set the two price env vars from the provider's
current price page for the exact model, re-run, and the report's
per-row `estimated_cost_usd` and `estimated_cost_usd_total` fill in
from the provider-reported `usageMetadata` token counts
(`promptTokenCount` / `candidatesTokenCount`). Until then the honest
figure is "unknown", with the call/token bounds above.

## Environment summary

| Measurement | Where | Tool |
| --- | --- | --- |
| Tests + coverage | GitHub Actions CI, every push | PHPUnit + PCOV |
| Flutter tests + coverage | Local, 30 Dec 2026 (30/30, 32.33% lcov lines) | `flutter test --coverage` |
| Browser e2e | Local Playwright vs throwaway seeded instance | `e2e/` specs |
| Secret scan | CI `guards` job + local pre-push hook | `scripts/check-secrets.py` |
| Complexity | CI `guards` job (`--check`) | `scripts/complexity-report.py` |
| Lighthouse scores | Live site, mobile emulation | Google PageSpeed Insights |
| TTFB before/after | Live Northflank demo (0.2 vCPU / 512 MB) | `curl`, Laravel query log |
| Live page snapshot | Live site, 29 schools, Dec 25, 2026 | 5 guest `curl` runs per page |
| Chat evaluation | Frozen v1 40 + v2 30 prompt sets, stub in CI; v1 real run live; v2 clean rerun auto 18/30 (refusals 7/14, 11 hallucination flags, no HTTP 429 rows; first run quota-distorted), human rescore 28/30 single-rater (re-rated 28 Dec 2026) | `php artisan chat:evaluate [--dataset=v2]` |
| School seed sanity | `DemoScenarioSeeder` (29 schools) | `php scripts/validate-schools.php` |
| Answer-key diff | Official pools vs pre-correction git ref | `php scripts/build-answer-key-review-packet.php` |

## How to re-measure

1. Coverage: open the latest CI run; the summary prints line coverage
   and the `coverage` artifact holds the Clover report. Update the
   date and figures above from that run, not from memory.
2. PageSpeed: run PageSpeed Insights (mobile) on the page in
   question and record all four category scores with the date.
3. TTFB: `curl -o /dev/null -s -w '%{time_starttransfer}\n' <url>`
   several times against the live page (warm cache, guest), and
   record the median, range, dataset size, and date.
4. Chat: run the real evaluation (admin panel for v1, or
   `php artisan chat:evaluate --real` / `--dataset=v2 --real` where
   the key lives) and record model + date + passed/total per
   dataset in this file, chat-evaluation.md, and limitations.md.
   It spends about 40 (v1) or 30 (v2) Gemini calls under the
   `chat_evaluation` cap, so run it deliberately.
5. Schools: `php scripts/validate-schools.php --strict --list`
   checks the 29 seeded schools (Nepal bounds, duplicates, missing
   fields/sources); see [driving-schools.md](driving-schools.md).
6. Answer keys: `php scripts/build-answer-key-review-packet.php`
   regenerates the 210-row review packet; see
   [answer-key-review-packet.md](answer-key-review-packet.md).
   Human review by Sumit (single-rater, not independent,
   26 Dec 2026 PST) recorded **210/210 agree**; regenerating
   overwrites the filled CSV, so copy it first. Independent
   second-person review is still not done.

Anything not listed on this page has not been measured. Estimates
elsewhere in the docs are labelled as estimates where they appear.
