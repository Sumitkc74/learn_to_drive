# Architecture

Learn to Drive is a Laravel 12 monolith (PHP 8.2+, Blade
server-rendered learner/admin/school areas) with a Flutter mobile
client sharing the same JSON API. The live demo runs on Northflank;
local development and tests use the same codebase with local disks
and SQLite/MySQL fallbacks.

```mermaid
flowchart TB
    subgraph Clients
        Web[Learner / school / admin browser]
        Mobile[Flutter app]
    end
    subgraph Northflank["Northflank container (demo hosting)"]
        Laravel[Laravel 12 app<br/>Blade web + JSON API]
        Scheduler[Laravel scheduler<br/>artisan schedule:run]
        Cache[(File cache + file sessions)]
        Laravel --- Cache
        Scheduler --> Laravel
    end
    DB[(Aiven PostgreSQL)]
    R2[Cloudflare R2<br/>media, learning content, backups]
    Gemini[Google Gemini<br/>study/admin chat, translation, screening]
    Resend[Resend<br/>email HTTP API]
    Google[Google sign-in<br/>OAuth]
    Pay[eSewa / Khalti<br/>gated off in demo]
    Push[Web push<br/>VAPID, browser push services]
    Tiles[Map tiles<br/>OSM Germany, Esri fallback]

    Web --> Laravel
    Mobile -->|Sanctum token API| Laravel
    Laravel --> DB
    Laravel --> R2
    Laravel -->|per-user + global daily caps| Gemini
    Laravel --> Resend
    Web --> Google
    Google --> Laravel
    Laravel -.->|only when merchant keys configured| Pay
    Laravel --> Push
    Web --> Tiles
```

## Request handling

- Web routes live in `backend/routes/learner.php` (public learner
  pages, auth, booking, payments) and `backend/routes/web.php`
  (admin/school areas); the mobile API is `backend/routes/api.php`.
- Business rules sit in service classes under `backend/app/Services`
  (availability, waitlist, enrollment, notifications, backups, AI
  usage, payments). Booking writes run in database transactions with
  row locks so seats cannot be double-sold.
- All displayed times are Nepal time (`Asia/Kathmandu`); storage is
  UTC.

## Authentication and authorization

- Web: Laravel session guard (`config/auth.php`, file sessions by
  default), email/password plus Google OAuth sign-in
  (`Learner/GoogleLoginController`), password reset by email, and
  account MFA (`App\Services\AccountMfa`,
  `RequireAccountMfa` middleware).
- Mobile/API: Laravel Sanctum tokens (`auth:sanctum` in
  `routes/api.php`), with `MobileLearner` and `DemoReadOnly`
  middleware.
- Roles: learner, Premium learner, school owner/manager/instructor/
  student (via `school_memberships`), and admin. Demo accounts are
  isolated: the demo admin is read-only and demo/simulated activity
  is excluded from dashboard counts and revenue.
- Sensitive routes are throttled (login, registration, payments,
  data-deletion, demo login).

## Caching and queues

- Cache default is the file driver (`config/cache.php`,
  `CACHE_DRIVER=file`); there is no Redis on the free demo hosting.
  App settings are cached per key and invalidated on save
  (`App\Models\AppSetting`); the admin dashboard performance block
  is cached for 5 minutes.
- Queue default is `sync` (`QUEUE_CONNECTION=sync`), so queued work
  such as media conversions runs inline; the config also supports
  database/Redis/SQS if hosting grows.
- OPcache is enabled in the Docker image; frontend assets are built
  with Vite. A service worker + web app manifest provide the PWA
  shell, and the offline pack is a downloadable public-content file
  (no personal data) the service worker may cache.

## Background jobs (scheduler)

Defined in `backend/app/Console/Kernel.php`, mostly pinned to
`Asia/Kathmandu` and staggered so jobs do not hit the small database
together:

- Hourly: school reminders, waitlist hold expiry, pending-payment
  expiry.
- Every 15 minutes (staggered): content-screening recovery, expired
  mock-exam finalisation, due notice notifications.
- Daily (early morning Nepal time): recurring-lesson generation,
  notice archiving, lesson/package completion marking, enrollment
  expiry, demo-session pruning (after 24 hours), source-revision
  checks, and enabled official-content/notice imports.
- Weekly: external-link check, and the R2 backup (Sunday 22:45
  Nepal time) — database/media archive with manifest verification
  and optional age encryption, uploaded to the private R2 bucket.
  A daily overdue check (03:10 Nepal time) emails the owner and,
  since Dec 28, 2026, runs a missed backup as catch-up (throttled;
  implemented and unit-tested, no production catch-up run recorded
  yet — see [backup-restore.md](backup-restore.md)).

## External integrations

| Integration | Use | Notes |
| --- | --- | --- |
| Northflank | Demo hosting | Always-on container, auto-deploys on push |
| Aiven PostgreSQL | Primary database | MySQL also supported by config; live demo is PostgreSQL |
| Cloudflare R2 | Media, protected learning content, private backups | S3-driver disks in `config/filesystems.php`; local disk is dev/test fallback only |
| Google Gemini | Study/admin chat, PDF translation, content screening | Behind per-user and global daily caps (`App\Services\AiUsage`) |
| Resend | Transactional email | HTTP API transport (`MAIL_MAILER=resend`); standard Laravel mailers also supported |
| Google OAuth | Learner sign-in | Callback on the demo subdomain |
| eSewa / Khalti | Premium and lesson checkout | Gateway code exists but checkout is gated off until merchant credentials are configured; demo uses simulated/manual payments with demo receiving details |
| Web push | Browser notifications | Hand-rolled VAPID sender (`App\Services\WebPushSender`, PHP openssl, no extra dependency); fail-closed no-op without VAPID keys |
| Map tiles | School directory map (Leaflet) | OpenStreetMap Germany tiles first, Esri World Street Map fallback; see [case-study.md](case-study.md) for why CARTO/main OSM host are not used |

## Data notes

Core tables: `users`, `driving_schools`, `school_memberships`,
`lesson_vehicles`, `driving_lessons`, `lesson_bookings`,
`class_packages`, `questions`, `learner_practice_attempts`,
`notices`. Money is stored in paisa; every payment/booking carries a
practice-vs-live flag so simulated demo activity never mixes with
real revenue (see [case-study.md](case-study.md)).

See also: [quality.md](quality.md) for measured performance,
[CHANGELOG.md](CHANGELOG.md) for dated changes, and
[backup-restore.md](backup-restore.md) for the backup procedure.
