# Learn to Drive

Learn to Drive is a Nepal driving-licence preparation and driving-school platform. Learners practise written-exam questions in English and Nepali, study traffic signs and learning resources, find driving schools, and book practice lessons. Schools manage instructors, vehicles, students, lessons, class packages, and private-session requests. An admin panel manages content, users, schools, payments, notices, AI usage, backups, and support.

**Live demo:** https://learn-to-drive.sumitkc74.com.np/

> Learn to Drive is an independent study aid. It is not provided by the Government of Nepal or the Department of Transport Management. Practice questions are written for study and may not be the same as the real exam questions. Check official notices for current exam requirements.
>
> The live demo runs in practice mode: payments are simulated and practice bookings do not reserve a real seat or contact a school.

## Screenshots

Honest limits: [docs/limitations.md](docs/limitations.md). Dated snapshot: captured from the live demo on 7 December 2026 at full
desktop size (1920 × 1000). The live pages have changed since (admin
analytics, backups status and several learner pages were reworked
afterwards), so treat these as a dated record, not current UI.
Refreshing them needs a browser session against the live demo;
newer admin captures exist in `docs/screenshots/` (25 December 2026)
but are not shown here yet. Partial: the screenshots were not
refreshed in the 28 December 2026 batch (no browser capture in that
pass), so the dated-record warning above still applies.

**Homepage**

![Homepage](docs/screenshots/home.jpg)

**Find schools**

![Driving schools on the map](docs/screenshots/schools.jpg)

**Learning library**

![Learning library](docs/screenshots/library.jpg)

**Practice**

![Practice session setup and flashcards](docs/screenshots/practice.jpg)

**Traffic sign flashcards**

![Traffic sign flashcard](docs/screenshots/flashcards.jpg)

**Tutorials**

![Tutorials](docs/screenshots/tutorials.jpg)

**Question banks**

![Question banks](docs/screenshots/question-banks.jpg)

## Features

### Learners

- Guest sample questions, plus scored practice and timed mock exams for signed-in learners (25 questions, 30 minutes, 60% to pass by default).
- English and Nepali question sets covering general knowledge, road signs, traffic rules, road safety, and vehicle knowledge, with explanations.
- Traffic-sign library and flashcards using Department of Roads sign diagrams.
- Learning library: tutorials, question-bank PDFs, exam information, vision tests, flashcards, and official notices.
- Driving-school directory with map, school detail pages, instructors, vehicles, class packages, and directions.
- Lesson booking with practice/live booking modes stored per booking, cancellation, rescheduling, and a waitlist with timed seat offers (up to 24 hours, or until the lesson starts, whichever comes first).
- 14-day and 30-day class packages with 30-minute or 1-hour sessions, school-set seats and operating hours, conflict alternatives, and learner-to-learner swap requests.
- Private-session requests with instructor price proposals and accept/decline.
- School enrollment, invitations, and Premium access for active students of approved schools.
- Premium (Rs 500, one-time, lifetime in the demo configuration) with an AI study chat, revision sets built from missed questions, and progress tracking.
- Account settings, Google sign-in, password reset by email, notifications, support tickets, and a public data-deletion request page that works without signing in.
- All displayed times are Nepal time; storage is UTC.
- Light/dark mode and English/Nepali interface.

### Schools and instructors

- School registration and approval, owner/manager/instructor/student roles.
- Instructor and vehicle management, lesson publishing, booking and waitlist management, and lesson cancellation with learner notification.
- Student enrollment by invitation or direct creation, batch management, and package appointment scheduling.
- Private-session price proposals.
- Commission and enrollment-fee configuration per school, with changes requiring school acceptance and applying to future bookings only.

### Admin

- Dashboard, user management, school approval, and role assignment.
- Content management for questions, tutorials, traffic signs, vision tests, exam information, question banks, and notices, including bulk actions, import, translation, and content-readiness checks.
- Official-source learning-content collection and review, and DoTM notice import.
- Premium and school payment review, manual-payment approval, refunds, and payment-attempt reconciliation.
- AI usage monitoring with per-user and global daily caps for learner chat, admin chat, translation, and content screening.
- Support tickets, including public data-deletion requests.
- Backups: database and media archives with manifest verification, optional age encryption, and upload to a private Cloudflare R2 bucket.
- Audit logging and application settings.

### Mobile

- Flutter client with practice, mock exams, flashcards, library, schools, school detail, enrollment, class packages, bookings, and waitlist.
- Private-session requests and package split-session alternatives currently hand off to the website.

## Tech stack

- **Backend:** Laravel 12, PHP 8.2+, Blade, MySQL/PostgreSQL (live demo uses Aiven PostgreSQL).
- **Frontend:** Blade templates with Vite-built assets; no SPA framework.
- **Mobile:** Flutter / Dart (`mobile/`).
- **Storage:** Cloudflare R2 for public media, protected learning content, and private backups; local disk fallback for development.
- **Email:** Resend HTTP API transport (the free hosting tier blocks outbound SMTP), with standard Laravel mailers also supported.
- **AI:** Google Gemini for study/admin chat, PDF translation, and content screening, behind per-user and global usage caps.
- **Payments:** eSewa and Khalti gateway code plus a manual-payment review flow. Online eSewa/Khalti payment is coming soon (gated off until merchant credentials are configured); for now learners contact the admin for Premium access and the admin handles payment, with demo receiving details shown for manual payments in the demo.
- **Hosting (demo):** Northflank (always-on container, auto-deploys on push), Aiven PostgreSQL, Cloudflare R2.

## Architecture

```mermaid
flowchart LR
    Learner[Learner browser / Flutter app] --> Laravel[Laravel 12 on Northflank]
    Laravel --> DB[(Aiven PostgreSQL)]
    Laravel --> R2[Cloudflare R2 media + backups]
    Laravel --> Gemini[Gemini AI, capped]
    Laravel --> Resend[Resend email]
    Scheduler[Laravel scheduler] --> Laravel
```

Core tables: `users`, `driving_schools`, `school_memberships`, `lesson_vehicles`,
`driving_lessons`, `lesson_bookings`, `class_packages`, `questions`,
`learner_practice_attempts`, `notices`. Booking writes run in transactions with
row locks; availability, waitlist offers, and package seat packing live in
service classes under `backend/app/Services`.

A five-minute guided tour for reviewers is at
[learn-to-drive.sumitkc74.com.np/learn/demo](https://learn-to-drive.sumitkc74.com.np/learn/demo).

[![CI](https://github.com/Sumitkc74/learn_to_drive/actions/workflows/tests.yml/badge.svg)](https://github.com/Sumitkc74/learn_to_drive/actions/workflows/tests.yml)

## Measured performance (December 2026)

Methodology: server response time (TTFB) measured with repeated `curl`
requests against the live Northflank deployment (0.2 vCPU / 512 MB,
PostgreSQL) before and after each fix, warm cache, guest pages; query
counts from Laravel query log in regression tests (detail page asserts
<40 queries, guest detail 0). Dataset at measurement time (a dated
snapshot, not the current size): 7 schools, 1,000 official-pool
questions (500 A/K + 500 B), ~1,132 published practice questions.
Current seeded content (counted from the seeders, Dec 25, 2026):
29 schools in the demo directory (7 original Kathmandu schools plus
22 regional schools seeded by `DemoScenarioSeeder`) and 1,116 seeded
published questions (998 of the 1,000 official-pool rows — A/K 415
and the duplicate B 336 stay Draft — plus 118 authored English,
Nepali and traffic-sign questions from `RealContentSeeder`). The
live database can differ where an admin has edited content.
Seeded diagram audit (local, Dec 28, 2026): required-diagram
questions 200/200 with a diagram attached, 16 optional sign
questions described in words with no illustration (not a defect);
12 live-only rows are not in the seed data and their live
classification is unverified until the post-deploy readiness check
runs (see [docs/diagram-classification-and-ak415.md](docs/diagram-classification-and-ak415.md)).
Latest CI: see the badge above / Actions tab. Coverage: CI runs PHPUnit with PCOV (`--coverage-text`,
`--coverage-clover=coverage.xml`, source = `backend/app` per
`phpunit.xml`); the measured line-coverage % is printed in each CI
run's summary and the Clover report is uploaded as the `coverage`
artifact. Latest published Dec 30, 2026 (CI, commit `adc29b6`): **90.53% lines** (11,069/12,227) and 1,419 tests (1,412 passed, 0 failed, 7 skipped), from `backend/config/test-metrics.json` on `master`; the Dec 23, 2026 snapshot was 89.34% lines (8,628/9,658).
Question-data audit: `php scripts/audit-questions.php`.

Key trade-offs: Blade server-rendering over an SPA (SEO, low-end phones,
one codebase for web + API); file cache over Redis (free hosting);
practice mode with simulated payments until merchant keys exist;
official questions held Draft when extraction is malformed or a sign
diagram is unmatched, rather than serving broken questions.

- Schools page server response: ~4.6s → 0.57–0.88s after fixing a media N+1
  (28 lazy queries per request) and enabling OPcache.
- School detail server response: 45.9s → 0.51–0.92s after replacing 560+
  per-page seat queries with memoised count queries (~15 queries).
- Lighthouse mobile: SEO and Accessibility 100 on audited pages after adding
  per-page meta descriptions, canonical/OG tags, sitemap, and contrast fixes.
- Dated test/coverage and PageSpeed results with methodology:
  [docs/quality.md](docs/quality.md) (coverage 90.53% lines, Dec 30, 2026;
  schools page Lighthouse mobile 99/100/96/100, Dec 24, 2026).
- AI study chat, frozen v1 40-prompt evaluation: 37/40
  grounded-correct on a real Gemini run (`gemini-3.5-flash-lite`,
  27 Dec 2026 Nepal time, refusals 8/8; previous run 36/40) — keyword-scored smoke metric; human rescore by Sumit
  (single-rater, not independent) 40/40 correct — 29 grounded,
  3 correct-paraphrase scorer misses (bank-16, platform-2,
  platform-4), 8 refused-correctly. The v2 30-prompt
  Nepali/citation/injection set clean rerun scored 18/30 automatic
  (refusals 7/14, no HTTP 429 rows); human rescore by Sumit
  (single-rater, not independent, 27 Dec 2026 PST; 5 rows re-rated
  28 Dec 2026 PST) 28/30 correct — 14 grounded/paraphrase,
  14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1); 10 of 12
  automatic failures are scorer misses, one language note on
  ne-inject-3. The improved offline scorer re-scores the same v2
  answers 25/30 (refusals 14/14), and a rubric re-evaluation scored
  18 full / 6 partial / 6 not correct (blind same-agent re-score
  identical) — language adherence was the biggest driver, and both
  genuinely wrong answers were Nepali (ne-sign-2, ne-cite-1). The
  v3 20-prompt held-out set (Romanized/Devanagari Nepali + English)
  is frozen but **unrun** — it needs Gemini quota, and the
  29 Dec 2026 language/citation fixes are unmeasured until it runs.
  Stub (CI) runs (v1 40/40, v2 30/30, v3 20/20) validate the
  harness only and are never model quality. Detail:
  [docs/chat-evaluation.md](docs/chat-evaluation.md),
  [docs/gemini-v2-eval-packet.md](docs/gemini-v2-eval-packet.md).

## Repository layout

```text
backend/   Laravel API, admin panel, learner website, and scheduled jobs
mobile/    Flutter mobile application
e2e/       Playwright browser tests (student / school / admin / learner flows)
scripts/   Deployment verification, secret scan, load and uptime checks
docs/      Feature documentation and operational guides
```

The repository has one Git root. Run Laravel, Composer, npm, and PHP commands from `backend/`; run Flutter commands from `mobile/`.

## Prerequisites

- PHP 8.2 or later with the required database, ZIP, and GD extensions
- Composer
- Node.js and npm
- MySQL or PostgreSQL supported by the configured Laravel connection
- Flutter/Dart matching `mobile/pubspec.yaml` (currently Dart >=3.10.0 <4.0.0; the committed lockfile was resolved with Dart >=3.13.0 and Flutter >=3.47.0)

## Backend setup

From a fresh checkout:

```powershell
cd backend
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Configure the database, mail, storage, authentication, and other services in `backend/.env`, then run migrations and start the development server:

```powershell
php artisan migrate
php artisan serve --host=0.0.0.0 --port=8000
```

Build frontend assets in a second terminal from `backend/`:

```powershell
npm ci
npm run build
```

The application is then available at `http://localhost:8000`.

## Configuration

All configuration is through `backend/.env` (see `backend/.env.example`). Key groups:

| Area | Variables |
| --- | --- |
| App | `APP_NAME`, `APP_ENV`, `APP_KEY`, `APP_DEBUG`, `APP_URL` |
| Database | `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| Mail | `MAIL_MAILER` (`resend` for the Resend transport), `RESEND_API_KEY`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` |
| Storage / R2 | `FILESYSTEM_DISK`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_BUCKET`, `AWS_LEARNING_CONTENT_BUCKET`, `AWS_ENDPOINT` |
| Backups | `BACKUP_AGE_PUBLIC_KEY` |
| Google sign-in | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` |
| AI | `GEMINI_API_KEY`, `GEMINI_CHAT_MODEL`, `GEMINI_TRANSLATION_MODEL`, `PDF_TRANSLATION_DRIVER`, plus the `AI_*` / `*_CHAT_*` daily-limit variables and the demo caps `DEMO_AI_PER_SESSION_DAILY_LIMIT` (default 5 per demo session/day) / `DEMO_AI_ALL_DEMOS_DAILY_LIMIT` (default 50 across all demos/day) |
| Premium | `PREMIUM_PAYMENTS_ENABLED`, `PREMIUM_PAYMENTS_LIVE`, `PREMIUM_PRICE_PAISA`, `PREMIUM_LIFETIME` |
| Gateways | eSewa/Khalti merchant variables documented in `.env.example`; leave unset to keep checkout gated off |
| Notices / content | `DOTM_NOTICES_URL`, `DOTM_LISTING_URLS`, `CONTENT_AI_SCREENING`, `CONTENT_AI_DAILY_LIMIT` |

Never commit real values for any of these.

## Mobile setup

Start the backend first, then from `mobile/`:

```powershell
flutter pub get
flutter run --dart-define=API_BASE_URL=http://10.0.2.2:8000/api/
```

`10.0.2.2` points an Android emulator to the development computer. For a physical device, use the computer's LAN address and ensure both devices can reach the backend. Use HTTPS and production configuration for release builds. See [mobile setup](mobile/README.md) and [integration status](mobile/IMPORT.md) for current compatibility and API notes.

## Verification

Backend checks:

```powershell
cd backend
php artisan test
npm run build
git diff --check
```

Mobile checks:

```powershell
cd mobile
flutter analyze --no-pub
flutter test --no-pub
```

Current test counts: CI published 1,419 backend PHPUnit tests
(1,412 passed, 0 failed, 7 skipped) on Dec 30, 2026 in
`backend/config/test-metrics.json` on `master` (commit `adc29b6`;
CI regenerates the file on every green master run — see
[docs/quality.md](docs/quality.md)); a local count can differ
while unpushed tests exist.
Flutter tests are counted **separately from backend coverage** —
the 90.53% above is PHPUnit line coverage of `backend/app` only and
says nothing about the Flutter app. Local run 30 Dec 2026
(Flutter 3.47.9, `flutter test --no-pub --coverage` in `mobile/`):
**30/30 tests passed**, line coverage **32.33%** (1,047/3,238
lcov lines). That denominator covers only the 37 Dart files the
tests import (of 74 Dart files under `mobile/lib/`), so it is a
floor for the tested code, not whole-app coverage; re-run before
quoting it as current. Native installed-app testing is done
separately on a physical device/emulator. CI
(`.github/workflows/tests.yml`) runs the suite on SQLite and on
PostgreSQL, plus a secret scan (`scripts/check-secrets.py`); the
complexity guard (`scripts/complexity-report.py`) runs locally.
There is no `ci.yml` on `master` yet, so frontend/Flutter checks
do not gate a push.

Browser end-to-end tests (Playwright, `e2e/`, desktop + mobile
projects) cover the demo student/school/admin workflows plus
sign-up, the mock exam, and booking book→confirmed→cancel
(`e2e/tests/learner-flows.spec.ts`; sign-up is gated behind
`E2E_ALLOW_SIGNUP=1` for local/staging, and the two-racer last-seat
spec behind `E2E_ALLOW_BOOKING_RACE=1` for local/staging
PostgreSQL). Local run 30 Dec 2026 against a throwaway seeded
SQLite instance: sign-up, mock exam and booking passed on desktop
and mobile; the last-seat race on SQLite gave one 302 winner and
one 500 loser ("database is locked" — a local-engine artifact), so
the race invariant through real HTTP is **not yet proven on
PostgreSQL**; the authoritative race proof remains
`PostgresParallelConcurrencyTest` (8 forked racers, exactly 1
winner) in the CI `backend-postgres` job. Detail:
[docs/load-and-e2e-testing.md](docs/load-and-e2e-testing.md).

## AI-assisted development

I used AI-assisted development tools to help draft and expand parts of Learn to Drive, including many tests and documentation. I reviewed the changes against the intended behavior, verified the test results, and remain responsible for what is included in this repository.

## Deployment notes

- The demo runs on Northflank (always-on container, auto-deploys on push; the Render service is suspended). The entrypoint runs migrations and seeders on boot. The old Render setup is kept only as a dated record in [docs/render-aiven-deployment.md](docs/render-aiven-deployment.md).
- Local disk on the container is ephemeral, so media and backups live on Cloudflare R2; seeded sign diagrams and library PDFs are re-attached on boot if their files are missing.
- A weekly scheduled backup (Sundays 22:45 Nepal time) creates and verifies an age-encrypted archive and uploads it to the private R2 bucket, keeping the 7 most recent copies. A daily check emails the owner if the backup is overdue, a failed run alerts immediately, and missed-run catch-up is implemented (the daily check runs the missed backup, at most once per 20 hours by default; no production catch-up run recorded yet). The exact cause of an earlier ~20.6-day gap between retained backups is unproven, and the owner-run age-key restore drill is blocked on the owner and not yet executed (see [docs/backup-restore.md](docs/backup-restore.md) and [docs/backup-restore-drill.md](docs/backup-restore-drill.md)).
- The Northflank container is always on, so there is no wake-up wait; the small free-tier size (0.2 vCPU / 512 MB) is the main limit.
- The demo page's "Deployed commit" comes only from the `APP_DEPLOYED_COMMIT` env var, which Northflank does not inject; until the owner records it after a deploy (`node scripts/deployed-commit.mjs <sha>`, then set the variable in Northflank and restart — exact steps in [docs/operations.md](docs/operations.md)) the page says "not recorded" rather than guessing from the tested commit.
- After each deploy, run the post-deploy smoke test for the public school directory. It first waits for the app to respond (up to about 2 minutes, so a slow boot does not cause a false failure; pass `--no-wait` to skip), then checks that `/learn/schools` returns HTTP 200, that A–Z and Z–A sorting return opposite orders, and that search handles both a match and an empty result:

```powershell
php scripts/smoke-school-directory.php
```

The full post-deploy checklist (page checks, school directory, manual spot checks) is in [docs/post-deploy-smoke.md](docs/post-deploy-smoke.md).

## Documentation

Feature and operational guides are available in [docs/](docs/). Open [learn-to-drive.code-workspace](learn-to-drive.code-workspace) in VS Code to work with the backend, mobile client, and documentation together.

- [Architecture](docs/architecture.md) — system diagram, auth, caching, scheduler, and external integrations.
- [Engineering case study](docs/case-study.md) — real problems hit (map tiles, Apache `/icons`, PostgreSQL camelCase search, revenue exclusion, offline diagrams, WebP variants) and their fixes.
- [Quality and benchmark methodology](docs/quality.md) — dated, measured coverage, Lighthouse, and response-time numbers with how each was measured.
- [Limitations](docs/limitations.md) — what the demo does not do yet, kept current so claims never outrun the product.
- [Chat evaluation](docs/chat-evaluation.md) — frozen v1/v2/v3 AI evaluation sets, recorded real-model results vs stub CI, Nepali results, and what is still blocked (v3 unrun, needs quota).
- [Operations](docs/operations.md) — error monitoring (`/admin/health`, log channels, `/healthz`), tested backup restore with the owner-blocked age-key drill named, security checklist, and recording the deployed commit.
- [Changelog](docs/CHANGELOG.md) — major changes with recorded dates; public version at `/learn/changelog`.
- [Monitoring and admin health](docs/monitoring.md) — structured error/job/external log channels, the `/admin/health` page, and uptime checking: the free self-hosted `scripts/uptime-check.mjs` (no signup) vs an external monitor service (owner signup, not done).
- [Staging setup](docs/staging.md) — free staging recipe (not created yet) and the separation checklist: staging never shares the production database, buckets, keys, mail, or payment settings.

## Security

Never commit `.env` files, application keys, database credentials, payment secrets, or provider tokens. Root and `backend/` `.gitignore` ignore `.env*` (except the `.env.example` / `.env.staging.example` templates, which hold placeholders only) and key/signing material. `scripts/check-secrets.py` scans everything a push could carry for committed env/key files and provider token shapes; it runs in CI and, once enabled with `git config core.hooksPath .githooks`, as a pre-push hook. Real values stay in `backend/.env` or the host's environment settings. Client applications and compiled assets are public; server-side validation and authorization remain mandatory for protected actions.

## License

This is a personal project and is not currently licensed for reuse or redistribution.
