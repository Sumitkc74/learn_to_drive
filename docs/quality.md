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
- Measured **Dec 23, 2026** (CI run #16): **89.34% lines**
  (8,628/9,658), 71.44% methods, 43.08% classes. Line coverage is
  the headline figure; class coverage is lower because many classes
  are only partly exercised.

- Demo page figures: the test count and line coverage on
  `/learn/demo` are read from the generated
  `backend/config/test-metrics.json` — the single source of truth.
  There is no `.github/test-metrics.json` copy and no hard-coded
  fallback figures in `App\Services\TestMetrics`, so the numbers
  cannot drift between places. On a green master run, CI
  regenerates the file from the JUnit + Clover reports
  (`backend/scripts/write-test-metrics.php`) and commits it back
  with `[skip ci]`, so the next deploy publishes the new figures.
  Until CI has published, the committed file is a dated snapshot
  (test count listed locally Dec 26, 2026 with
  `phpunit --list-tests`: 1,308 — a count of test cases, not a
  passing claim, so `passed`/`failed` stay `null` in the snapshot;
  coverage from the Dec 23 CI run above) and the demo page labels
  it as one; a missing or invalid file shows "not published yet"
  instead of stale numbers. Both CI steps are gated on
  `success()` (publish also requires a master push), and
  `write-test-metrics.php` itself refuses a JUnit report with
  failures/errors, so a red run writes nothing.
- CI shape: `.github/workflows/tests.yml` is the canonical backend
  workflow — secret scan + complexity guard, PHPUnit with coverage
  on SQLite (`set -o pipefail`, so a failing suite cannot hide
  behind `tee`), the same suite on a PostgreSQL 16 service (the
  live database engine; `phpunit.xml` sets the SQLite env without
  `force="true"`, so the job env wins, and a step fails loudly if
  the driver is not `pgsql`), then the test-metrics publish.
  `.github/workflows/ci.yml` only builds frontend assets and runs
  the Flutter checks; the PHP suite no longer runs twice per push.
  Note: workflow files are edited through the GitHub web UI when
  the automation token lacks the Workflows permission, so the
  `guards` job and the success-gated metrics publish in the local
  `tests.yml` only take effect once that file is pushed through
  the web UI. The old workflow wrote `.github/test-metrics.json`
  on `always()` — including red runs. That file is already absent
  locally; its copy on `master` must be deleted through the
  GitHub web UI **after** the new `tests.yml` lands (deleting it
  first would let the old workflow recreate it on the next master
  push), then verified absent after the following CI run.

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
  and Nepali copy are still **not** independently validated, and no
  confidence figure is claimed for them.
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
  CI (`guards` job) and locally via the pre-push hook — enable once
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
  methods; `--check` fails CI only on a new outlier (over 1,400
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
  v1, never blended. **No real-model v2 result yet.** Stub harness
  verified Dec 26, 2026: 30/30, refusals 14/14, citation rows 6/30
  (harness only). The real run is blocked: the local workspace has
  no Gemini key (`GEMINI_API_KEY` absent or empty in `backend/.env`,
  presence checked only). Admin → Chat Evaluation now has a v1/v2
  selector (local, stub-tested 27 Dec 2026, not yet pushed); the v2
  real run (~30 calls) follows push/deploy on the live Admin page.
  Packet and rescore sheet:
  [gemini-v2-eval-packet.md](gemini-v2-eval-packet.md).
- Local-run status: `--real` without a key fails before writing any
  report (verified Dec 25, 2026, with stub 40/40 and `--limit`
  guards), so a missing key can never overwrite a real report with
  a fake 0%. Detail: [chat-evaluation.md](chat-evaluation.md).

## Environment summary

| Measurement | Where | Tool |
| --- | --- | --- |
| Tests + coverage | GitHub Actions CI, every push | PHPUnit + PCOV |
| Secret scan | CI `guards` job + local pre-push hook | `scripts/check-secrets.py` |
| Complexity | CI `guards` job (`--check`) | `scripts/complexity-report.py` |
| Lighthouse scores | Live site, mobile emulation | Google PageSpeed Insights |
| TTFB before/after | Live Northflank demo (0.2 vCPU / 512 MB) | `curl`, Laravel query log |
| Live page snapshot | Live site, 29 schools, Dec 25, 2026 | 5 guest `curl` runs per page |
| Chat evaluation | Frozen v1 40 + v2 30 prompt sets, stub in CI; v1 real run live, v2 real run blocked on a local key | `php artisan chat:evaluate [--dataset=v2]` |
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
