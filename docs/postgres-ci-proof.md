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

- Service `postgres:18` with `pg_isready` health check
  (5s interval, 10 retries), database/user created by the service —
  the same major as production Aiven (18) and the app image's
  client (`backend/Dockerfile`). An **Install PostgreSQL 18
  client** step adds the PGDG apt repo and installs
  `postgresql-client-18`, failing if `pg_dump`/`psql` are not
  18.x: the runner's stock client is older, and `pg_dump` refuses
  a server newer than itself, which would break the backup
  restore drill against the 18 service.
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
- PostgreSQL major version alignment with Aiven: done locally
  27 Dec 2026 — workflow service `postgres:18` plus the PGDG
  `postgresql-client-18` install step above, matching production
  Aiven 18 and the app image's 18 client. Not yet proven: no CI
  run containing the 18 service/client has been seen green (and
  workflow files may need the GitHub web UI to push — see
  quality.md), so this is wired, not verified, until that run
  exists. `PostgresProofA11yTest` pins image + client install.
- `transaction_timeout` across versions: the parameter exists
  only on PostgreSQL 17+, and `pg_dump` from a 17+ server writes
  `SET transaction_timeout = 0;` into the dump header, which a
  16-or-older restore target rejects under `ON_ERROR_STOP`. The
  drill handles both directions: on 17+ it keeps the dump and
  pins the restore session with
  `PGOPTIONS=-c transaction_timeout=0`; below 17 it strips just
  that header line from a scratch copy. The strip/pin logic is
  unit-tested on SQLite (`BackupRestoreDrillTest`); an actual
  18-dump-into-16 restore has not been executed anywhere.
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
