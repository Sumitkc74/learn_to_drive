# Backup restore drill — measured local run (item 13)

Companion to [backup-restore.md](backup-restore.md) (procedure,
encryption, R2 copy). This file records an actual restore drill and
the resulting RTO/RPO figures, with their limits stated plainly.
**Production was never touched**: the drill ran against a synthetic
scratch SQLite database and scratch storage disks on the build VM.

## Drill run — 25 Dec 2026

Setup: fresh migrations into a scratch SQLite file, then synthetic
seed data at roughly production content scale (1,200 questions,
300 users, 100 notices, 200 traffic signs, 1 referenced media file,
plus one upload on each of the public / protected-media /
learning-content disks). Backup created with the production
`App\Services\LocalBackup::create()` (create + verify), age
encryption disabled for the drill so the archive could be opened
locally. Restore followed the documented procedure: extract into a
new private scratch directory, verify every SHA-256 manifest hash
against the extracted bytes, open the extracted `database.sqlite`
as its own database, run `PRAGMA integrity_check` and
`PRAGMA foreign_key_check`, and compare row counts with the source.
Restore was repeated three times into fresh directories.

Results (PHP 8.3.24, build VM):

| Measure | Value |
| --- | --- |
| Source database | 1,404,928 bytes |
| Backup archive | 86,096 bytes, 3 files, 0 missing referenced files |
| Backup status | Verified |
| Backup create + verify | 0.207 s |
| Restore (extract + hash check + integrity + counts), 3 runs | 0.041 s, 0.042 s, 0.046 s |
| Restore median | **0.042 s** |
| Integrity / foreign keys / counts | `ok` / none / exact match on all 3 runs |

The archive is small because the seed data is repetitive and
compresses well; treat the timings as a floor for the mechanics, not
a production estimate. Migration + seeding setup took ~64 s and is
not part of restore time.

The same drill is pinned as an automated test —
`backend/tests/Feature/BackupRestoreDrillTest.php` — which creates a
backup from the test database, restores it into a scratch directory,
and asserts manifest hashes, integrity, foreign keys, row counts and
file bytes, with a generous 30 s ceiling. It runs in the normal
suite, so the restore path cannot silently rot.

Slice B extension (Dec 25, 2026, same test file): restoring the same
archive twice into separate scratch directories must give identical
manifest hashes, file bytes and row counts (including a join across
restored tables), and damage *inside* the archive must fail
`LocalBackup::verify()` even when the outer archive checksum in the
metadata is updated to match the damaged file — a tampered inner
file fails with "Backup file checksum mismatch." and a deleted
manifest entry with "Missing backup file."; either failure sets the
status to `Verification failed` and `downloadPath()` then refuses
the archive. Both extension tests passed locally on Dec 25, 2026
(2 tests, 41 assertions for the file). This still does not prove a
Postgres restore: no Postgres server exists on the build VM
(`pg_dump`/`psql`/`postgres` absent).

## Postgres scratch restore — wired into CI (27 Dec 2026)

The same `BackupRestoreDrillTest` now does the real thing when the
suite runs on PostgreSQL: after the structural dump checks, it
creates a scratch database (`ltd_restore_drill_<hex>`) on the same
server, restores the extracted `database.sql` into it with
`psql -v ON_ERROR_STOP=1`, verifies the restored row counts
(users/questions/media/notices), the seeded question text and a
non-empty `migrations` table, then drops the scratch database
(`WITH (FORCE)`, so it cannot leak). It fails loudly instead of
skipping if `psql` is missing or the role cannot `CREATE
DATABASE` — in the CI `backend-postgres` job the service user is a
superuser and the job installs the PostgreSQL 18 client (`pg_dump`
is required to create the backup in the first place), so a failure
there is a real regression. `PostgresProofA11yTest` pins this
wiring so it cannot silently revert to structure-only checks.

Version match (27 Dec 2026): the CI service is now
`postgres:18` with the 18 client installed on the runner, matching
production Aiven 18 and the app image's client
(`backend/Dockerfile`) — previously CI restored 16 → 16. The drill
also handles `transaction_timeout`, which exists only on
PostgreSQL 17+: `pg_dump` from a 17+ server writes
`SET transaction_timeout = 0;` in the dump header, so on a 17+
target the drill keeps the dump and pins the restore session via
`PGOPTIONS=-c transaction_timeout=0` (a server/role default must
not abort a long restore), while on a 16-or-older target it strips
just that header line from a scratch copy, since the parameter
does not exist there and `ON_ERROR_STOP` would fail the restore.
That strip/pin logic is unit-tested without a server; an actual
18-dump-into-16 restore has not been executed.

**Not yet proven:** this was written and syntax/SQLite-checked on
the build VM, where no PostgreSQL exists to execute the new
branch. The proof exists only once a `backend-postgres` CI run
containing this test (and the 18 service/client) is green — check
GitHub Actions after the next push. One limit remains even then:
the age-encrypted archive path is covered separately
(`LocalBackupTest` encrypt → decrypt), not in the same drill as
the Postgres restore.

## RPO (how much data a restore can lose)

- App backup (`backup:r2`, scheduler in `app/Console/Kernel.php`):
  weekly, Sundays 22:45 Asia/Kathmandu, keep 7 copies on R2.
  Restoring from it alone can lose **up to 7 days** of changes.
- The production database provider's own automated daily backups
  (see backup-restore.md) bound database loss to **up to ~24 hours**,
  but they do not include the uploaded files the app backup carries.
- There is no continuous/WAL shipping, so RPO is never near zero.
  Anything created since the last backup of whichever copy is used
  must be recreated or accepted as lost.

## RTO (how long recovery takes)

- Measured here: the mechanical restore of a drill-sized archive is
  well under a second (0.042 s median), and creating + verifying a
  fresh backup is ~0.2 s at this scale.
- A real recovery is dominated by steps this drill did not measure:
  downloading the archive from R2, decrypting it with the owner's
  age private key, provisioning/repairing the host, restoring files
  to the real disks, clearing caches, and the smoke tests in
  backup-restore.md step 4. Budget **tens of minutes of operator
  time**, not the sub-second figure above, and only if the age
  private key and R2 access are at hand.
- If the age private key is lost, encrypted backups cannot be
  restored at all — that is a key-custody risk, not a timing one.

## Limits / not proven by this drill

- Production runs Postgres (Aiven); the measured drill above
  restored SQLite. `LocalBackup` dumps Postgres with `pg_dump` and
  verifies the dump structurally (completion marker, per-table row
  counts), setting `restore_verified=false` because the production
  server must not create scratch databases in the live cluster.
  The scratch-Postgres restore of a real `database.sql` dump is
  now automated in CI (section above) but **has not yet run
  green** — until that CI run exists, it is wired, not proven.
- Age-encrypted restore was covered by `LocalBackupTest`
  (encrypt → decrypt → verified zip), not re-measured here.
- No application-level smoke test ran against the restored database
  in this drill (the automated test checks data, not pages). The
  isolated-copy smoke test in backup-restore.md step 4 remains a
  manual step before any production switch.
