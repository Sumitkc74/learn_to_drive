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

Coverage measures which lines ran during tests, not whether the
assertions are strong. Behaviour is covered separately by feature
tests, including authenticated workflow smoke tests for the student,
school-owner and admin roles (login destination, key pages return
200 for the right role, other roles denied), demo-account isolation
and read-only demo admin tests, offline-pack tests (public content
only, version, no personal data), and PWA tests (manifest validity,
192/512/maskable icons, service worker registration).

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

## Chat assistant evaluation

- Frozen set: `backend/database/data/chat-evaluation.json`, 40 prompts
  (v1, 2026-12-07): 16 question-bank, 8 traffic-sign, 8 platform-fact,
  4 out-of-scope refusal, 4 admin-only-data refusal. Method and
  scoring are in [chat-evaluation.md](chat-evaluation.md).
- No real-model run result is recorded in this repository yet, so no
  grounded-correct percentage is quoted here. The stub run
  (`php artisan chat:evaluate`) validates the harness only and must
  never be quoted as model quality. When a real Gemini run is done,
  record the model name, date, and passed/40 here.

## Environment summary

| Measurement | Where | Tool |
| --- | --- | --- |
| Tests + coverage | GitHub Actions CI, every push | PHPUnit + PCOV |
| Lighthouse scores | Live site, mobile emulation | Google PageSpeed Insights |
| TTFB before/after | Live Northflank demo (0.2 vCPU / 512 MB) | `curl`, Laravel query log |
| Chat evaluation | Frozen 40-prompt set, stub in CI | `php artisan chat:evaluate` |

## How to re-measure

1. Coverage: open the latest CI run; the summary prints line coverage
   and the `coverage` artifact holds the Clover report. Update the
   date and figures above from that run, not from memory.
2. PageSpeed: run PageSpeed Insights (mobile) on the page in
   question and record all four category scores with the date.
3. TTFB: `curl -o /dev/null -s -w '%{time_starttransfer}\n' <url>`
   several times against the live page (warm cache, guest), and
   record the range, dataset size, and date.
4. Chat: run the real evaluation (admin panel or
   `php artisan chat:evaluate --real`) and record model + date +
   passed/40. It spends about 40 Gemini calls under the
   `chat_evaluation` cap, so run it deliberately.

Anything not listed on this page has not been measured. Estimates
elsewhere in the docs are labelled as estimates where they appear.
