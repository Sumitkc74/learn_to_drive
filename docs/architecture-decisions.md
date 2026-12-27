# Architecture decisions

Short records of decisions already in force, so a future change does
not silently undo one. Newest last. Each entry: decision, why, and
what would make us revisit it.

## ADR-1: Laravel monolith + Flutter client on one API
Blade learner/admin/school areas and the Sanctum JSON API live in one
Laravel 12 app (`backend/`); Flutter (`mobile/`) consumes the same API
and authorization rules (school-centre routes reuse web controllers).
Why: one deploy, one auth model, no duplicated booking/payment rules.
Revisit if: a second team or a public third-party API appears.

## ADR-2: PostgreSQL in production, SQLite only for tests/local
Live data is Aiven PostgreSQL; PHPUnit defaults to SQLite `:memory:`
with a second CI job running the same suite on PostgreSQL 18
(the Aiven production major, with the 18 client installed)
(`.github/workflows/tests.yml`), because pgsql-only failures
(unquoted camelCase columns, type strictness) previously reached
production. MySQL config remains but is not the live database.
Revisit if: hosting moves to a MySQL-only free tier.

## ADR-3: No Redis; file cache/sessions, sync queue by default
Free Northflank Sandbox (0.2 vCPU / 512 MB) has no Redis. Cache and
sessions use files (sessions table also exists), queue defaults to
`sync`; PDF/content jobs run on the separate `pdf-extraction`
connection/worker. Every queued job defines tries/backoff and a
`failed()` handler that leaves a plain-English status on its record.
Revisit if: paid hosting with Redis, or job volume makes inline
execution visible to learners.

## ADR-4: Practice vs live is a data flag, never a separate app
Demo/practice bookings and payments carry `booking_mode`/practice
flags and are excluded from revenue and user counts; demo accounts
are isolated (read-only demo admin, 7-day pruning) and can never hold
a real seat. Why: one codebase proves the real flows without mixing
simulated money into real totals. Revisit if: a real school pilot
needs a hard tenant boundary (then staging, ADR-7).

## ADR-5: Money in paisa, times stored UTC, shown in Nepal time
All amounts are integer paisa; timestamps are UTC in the database and
rendered `Asia/Kathmandu`. Payment verification uses the payment's
stored live/test flag, never current config, so flipping config
cannot strand a paid learner. Gateways stay gated off until merchant
keys exist; manual payments are admin-approved, never gateway-verified.

## ADR-6: AI behind caps, fail-closed, plain-English failures
Gemini calls go through per-user + global daily caps (`AiUsage`);
quota/provider failures return a plain message and never grant
Premium, publish content, or save simulated results. External
failures are logged to the `external` monitoring channel with
credential-shaped context stripped (docs/monitoring.md).

## ADR-7: Staging is a separate service + database + buckets
Staging must never share the production database or R2 buckets
(seeders run on boot). Recipe and guards: docs/staging.md;
`APP_ENV=staging` forces payments out of live mode and shows a
staging banner even if production values are copied by mistake.

## ADR-8: Backups are app-level archives plus provider backups
Weekly `backup:r2` archive (DB + media, SHA-256 manifest, optional
age encryption, keep 7) plus Aiven's daily database backups. Restore
is drilled in tests (`BackupRestoreDrillTest`, docs/backup-restore-drill.md);
RPO is up to ~24 h (database) / 7 days (files), stated plainly there.

## ADR-9: Retention pruning never touches money or audit rows
`privacy:prune-retention` deletes only expired tokens/sessions and
old operational logs per `backend/config/retention.php`
(docs/privacy-and-retention.md). Payments, bookings and audit logs
are kept; account/data deletion is the learner-facing route.
