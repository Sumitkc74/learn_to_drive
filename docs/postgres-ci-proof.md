# PostgreSQL proof — CI job verification (26 Dec 2026)

**Substitute label:** no PostgreSQL ran on the dev VM. There is no
Docker/Podman, no `postgres`/`psql`/`initdb` binary, and the static
PHP 8.3.24 has `pdo_sqlite` but **no `pdo_pgsql`**, so even a local
server could not be reached from Laravel. The proof available
locally is that the CI job is correctly wired to run the full
suite on real PostgreSQL; a green `backend-postgres` run on GitHub
Actions is still the actual evidence and must be checked there
after the next push. This doc does not claim that run is green.

## Verified in `.github/workflows/tests.yml` (parsed as YAML)

Jobs: `guards`, `backend` (SQLite), `backend-postgres`.

`backend-postgres`:

- Service `postgres:16` with `pg_isready` health check
  (5s interval, 10 retries), database/user created by the service.
- PHP 8.3 with `pdo_pgsql, pgsql` extensions; `DB_CONNECTION: pgsql`
  and host/port/database/user/password env set for the job.
- **Confirm PostgreSQL connection** step prints the driver and
  `grep -qx pgsql` fails the job if it is not PostgreSQL — the job
  cannot silently fall back to SQLite.
- `set -o pipefail` before PHPUnit, so a failing suite fails the
  step (not masked by `tee`).
- Runs the **full** suite (`vendor/bin/phpunit
  --log-junit=junit-postgres.xml`, no `--filter`, no exclusions),
  so `BookingConcurrencyTest` and every other Feature test run on
  PostgreSQL. No `continue-on-error` anywhere in the job.
- JUnit artifact `test-results-postgres` uploaded `if: always()`.

`backend/phpunit.xml` includes `./tests/Feature` wholesale and sets
`DB_CONNECTION=sqlite` **without** `force="true"`, so the CI
environment wins.

## Verified locally (26 Dec 2026)

- Env-override mechanism: running one `BookingConcurrencyTest`
  with `DB_CONNECTION=pgsql` locally errored with
  `could not find driver (Connection: pgsql, ...)` from
  RefreshDatabase — it did **not** fall back to SQLite. This proves
  the same env path CI uses selects PostgreSQL.
- `BookingConcurrencyTest` on SQLite: passes as part of the
  20-test slice (persona + concurrency + device + Slice C).
  SQLite has no row locks, so those tests exercise racing order
  sequentially and pin lock order in source; true parallel
  row-lock behaviour is only proven by the CI PostgreSQL job.
- `PostgresProofA11yTest` pins the workflow wiring above so it
  cannot silently regress (service image, health check, driver
  guard, pipefail, full-suite command, no continue-on-error,
  non-forced DB env).

## Still blocked / not proven

- A green `backend-postgres` CI run for the current head — check
  GitHub Actions after push; earlier runs were red for the four
  seed/metrics tests fixed in the P0/P1 batch.
- PostgreSQL major version alignment with Aiven: workflow uses
  16, production Aiven runs 18 (`backend/Dockerfile` ships the 18
  client because `pg_dump` refuses newer servers). Aligning CI to
  18 also needs an 18 client on the runner, or the backup drill's
  `pg_dump` would refuse the 18 service.
- PostgreSQL backup restore into a scratch PostgreSQL — wired
  27 Dec 2026 into `BackupRestoreDrillTest` (creates a scratch
  database on the CI service, `psql -v ON_ERROR_STOP=1` restores
  the extracted `database.sql`, counts/content verified, scratch
  dropped; pinned by `PostgresProofA11yTest`). It becomes proof
  only when a `backend-postgres` run containing it is green; the
  build VM cannot execute that branch (no PostgreSQL, no
  `pdo_pgsql`). The age-encrypted archive path is still covered
  separately, not in the same drill. See
  `backup-restore-drill.md`.
- True parallel booking races under concurrent connections
  (current tests are sequential-order invariants + lock-order
  source pins, run on PostgreSQL in CI).
