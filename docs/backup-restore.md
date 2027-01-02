> **Folder layout:** Run Laravel commands from `backend/`; application-relative paths below refer to that folder.

# Local backup and recovery

**Recorded state (updated Jan 1, 2027):** missed-run catch-up is
implemented in code (daily overdue check runs the missed
`backup:r2`, throttled; unit-tested with fakes) but no catch-up run
against production has been recorded yet. The exact cause of the
earlier ~20.6-day retained gap is unproven without production
logs / an R2 listing. Age key rotation (Dec 31, 2026): the old
private key was lost, so backups encrypted to the old key —
including the shared-key EcoVate/MealMate copies — are
undecryptable and must be treated as gone. A new key pair was
generated, Northflank's `BACKUP_AGE_PUBLIC_KEY` was rotated to the
new public key, a fresh backup (`e10e0637`) was taken, and the
owner decrypted it successfully with the new private key on
Dec 31, 2026. That proves decrypt with the current key; a full
restore of a real R2 copy into a scratch database has still not
been done (partial) — see
[backup-restore-drill.md](backup-restore-drill.md).

The current deployment uses Aiven PostgreSQL 18; SQLite is the local/test
engine. Backups support both (a `pg_dump` plain-format `database.sql` on
Postgres, a snapshotted `database.sqlite` on SQLite) plus the public,
protected-media, and learning-content storage. The Postgres dump needs a
`pg_dump` client at least as new as the server — the app image ships the
18 client for exactly this reason (see `backend/Dockerfile`).

Use Backups → Create and verify backup, or:

    php artisan backup:local
    php artisan backup:local --verify=BACKUP-UUID

PHP ZIP must be enabled. Run during a quiet period: SQLite is snapshotted using
VACUUM INTO, and detected database changes during collection fail the backup rather
than label it verified. Stop workers and web writes for a deliberately quiescent backup.

Private archives are stored in storage/app/private/backups. Each archive contains
database.sqlite, managed uploads under files/{disk}/, and a SHA-256 manifest.
Generated PDF previews and translation build folders are excluded. Application code,
dependencies, .env secrets and external services are not included. Keep the matching
code revision and environment configuration separately and securely.

Verification checks the archive hash, every bundled file hash, database
integrity (SQLite integrity in a separate restored copy; on Postgres the
dump's completion marker and per-table row counts — the production server
must not create scratch databases in the live cluster, so a real Postgres
restore is proven by the CI drill in backup-restore-drill.md, not here),
and the presence of referenced original media
and review files. It does not overwrite the running database or application files.
Keep an off-device protected copy: a local backup alone cannot survive disk loss.
Archives contain personal data and password hashes; never place them in public storage.

## Automatic weekly copy to R2

The scheduler runs `php artisan backup:r2` weekly on Sundays at 22:45 Nepal time (Sunday 09:00 Pacific, before the
10:00-24:00 Pacific keep-alive window) (see
app/Console/Kernel.php; the scheduler itself runs in the web container via
`schedule:work`, see backend/docker/entrypoint.sh). It creates and verifies a
local backup exactly as above, then stores a copy in the private R2
learning-content bucket under backups/BACKUP-UUID.zip (or .zip.age when
encrypted) with its metadata at backups/BACKUP-UUID.json, keeping the 7 most
recent copies and deleting older ones. The local archive stays in place, so
the admin Download button keeps working, and the Backups page shows when
each backup was stored on R2. Archives already in R2 are excluded from
later local backups, so copies never nest inside each other.

## Schedule status on the Backups page

The page summarises the schedule from the merged local + R2 copies
(de-duplicated by backup ID; the scheduler and the page share the
day/time/timezone constants in `App\Services\BackupSchedule`, so they
cannot drift apart): schedule, last successful backup and its age,
previous/next scheduled slot (Nepal time), largest gap between
retained successful backups, last verified time, and restore status.
Definitions: only Created/Verified/Stored copies count as successful
— a Failed attempt never resets the clock; **overdue** means the last
successful backup is older than the 7-day interval plus a 6-hour
grace period (a manual backup resets the clock too); the gap is
measured over retained copies only (newest 7 in R2), so it cannot see
missed runs older than that window; if R2 is configured but cannot be
listed, the page says overdue is unconfirmable instead of guessing
from local copies a deploy may have wiped. Restore status is per
backup: "Test-restored" only for an isolated SQLite test-restore,
"Dump checked only" for a Postgres/MySQL dump verified by completion
marker and row counts (a real Postgres restore is proven by the CI
drill, not on the production server), and "Not recorded" for older
metadata that never stored the flag.

Restore from R2: download the zip from the Cloudflare dashboard (or `aws s3
cp` against the R2 endpoint with the same credentials), then follow the
restore procedure above. Aiven also takes its own automated daily backups of
the live Postgres database; the R2 copy is the off-device second copy of the
application backup (database + uploads).

## Backup encryption

When BACKUP_AGE_PUBLIC_KEY is set (host environment settings; rotated
Dec 31, 2026 after the old private key was lost — backups encrypted
to the old key, including shared-key EcoVate/MealMate copies, are
undecryptable), every backup is encrypted with age after it is
created and verified, and only the encrypted `.zip.age` file is stored,
downloaded or uploaded to R2 — the plaintext zip is deleted. The matching
private key stays with the owner and is never on the server. Decrypt a copy
with:

    age -d -i <private-key-file> learn-to-drive-backup-<id>.zip.age > backup.zip

then follow the restore procedure above on the decrypted zip. The server
cannot re-verify the contents of an encrypted backup (it has no private
key): the Verify button only proves the file is intact and unchanged, while
the full content check already ran at creation, before encryption. When the
key is not set, backups are stored unencrypted, as before, and the Backups
page shows "No" in the Encrypted column.

## Restore procedure

1. Choose a verified backup and record the matching application revision. Stop the
   web application, scheduler and queue workers. Preserve the current database and
   storage as a separate recovery copy; do not overwrite the only remaining copy.
2. Verify the archive with the command above. Extract the trusted archive into a
   new private staging directory, not directly over the running application.
3. In an isolated copy of the application, restore the database: on SQLite,
   configure DB_DATABASE to the extracted database.sqlite; on Postgres, create
   a fresh database and load the extracted database.sql with
   `psql -v ON_ERROR_STOP=1 --dbname=<new-db> --file=database.sql`, using a
   client at least as new as the server. The dump is taken with
   `--schema=public`, so it contains `CREATE SCHEMA public;` — a fresh
   database already has that schema and the load fails under
   ON_ERROR_STOP with `schema "public" already exists`; change that one
   line to `CREATE SCHEMA IF NOT EXISTS public;` first (the CI restore
   drill does this automatically). Version note: a dump taken from
   PostgreSQL 17+ (production is 18) contains `SET transaction_timeout = 0;`
   in its header — restoring into PostgreSQL 16 or older fails on that line
   under ON_ERROR_STOP, so delete just that line first (the parameter does
   not exist there); on 17+ keep it, and optionally pin the session with
   `PGOPTIONS='-c transaction_timeout=0'` so a server default cannot abort a
   long restore. Restore files/public, files/protected-media and
   files/learning-content into the corresponding disk roots from
   config/filesystems.php. Retain private visibility.
4. Run integrity checks (SQLite `PRAGMA integrity_check`, or row counts
   against the archive manifest on Postgres), `php artisan media:check-storage`, and smoke tests:
   admin login, public PDF/image access, private draft access denial, content lists,
   and pending review records. Do not run live scraping or AI jobs in the staging copy.
5. After reviewing the restored application, switch the stopped production application
   to the verified database and storage directories. Clear Laravel configuration/view
   caches, recreate the public storage link if needed, then start web, workers and scheduler.
6. Check logs and critical workflows again. Keep the pre-restore recovery copy until
   the restored deployment has been accepted.

The automated restore check tests the database and bundled bytes; it does not replace
the isolated application smoke test or a deliberate production restore decision.

## Overdue alert + missed-run catch-up (Dec 27–28, 2026)

Until Dec 27, 2026 the only overdue signal was the banner on the
admin Backups page plus a log line — nobody was told. Now:

- `php artisan backup:check-overdue` runs daily at 03:10 Nepal time
  (scheduler in `app/Console/Kernel.php`). It uses the same merged
  local + R2 status as the Backups page
  (`BackupSchedule::mergedStatus()`), and when the state is overdue,
  no-backup, or unconfirmable (R2 unlistable) it emails the active
  seed-admin account(s) via `App\Services\BackupAlert` and exits
  non-zero. On-track runs send nothing.
- **Catch-up (Dec 28, 2026):** when the state proves a backup is
  overdue or missing, the daily check now runs the missed
  `backup:r2` immediately (`App\Services\BackupCatchUp`) instead of
  only alerting, at most once per
  `BACKUP_CATCH_UP_MIN_INTERVAL_HOURS` (default 20) so a
  persistently failing backup is not retried in a loop. It never
  runs when R2 is merely unlistable ("unknown" — a durable copy may
  exist unseen and the upload would fail against the same broken
  access). A successful catch-up emails "Backup catch-up completed"
  and exits 0; a failed one sends one combined alert (the catch-up
  run passes `backup:r2 --no-failure-alert` to avoid a duplicate
  email) and exits non-zero. Set `BACKUP_CATCH_UP=0` (or pass
  `--no-catch-up`) for alert-only behaviour. Decision and command
  paths are unit-tested with fakes in `BackupScheduleStatusTest`;
  no catch-up has run against production yet.
- A failed scheduled `backup:r2` run emails the seed admin
  immediately instead of waiting for the next daily check.
- Alert email needs working mail (Resend transport) and a seed-admin
  account with a real email address; if no recipient exists the
  alert is log-only and says so in the log. Demo/test accounts never
  receive it.

## The 20.6-day gap — investigation (Dec 27, 2026)

The Backups page showed a largest retained gap of about 20.6 days,
i.e. roughly two missed weekly slots plus a manual/late backup. The
exact live cause cannot be proven from the repository alone (no live
logs or R2 listing were available), but the code/schedule explains
how such a gap happens silently, and each mechanism below was real
before the alert above:

1. **No catch-up (before Dec 28, 2026).** `backup:r2` is `weeklyOn(Sunday, 22:45
   Asia/Kathmandu)`. Laravel's scheduler only runs a job when
   `schedule:work` is alive at that minute; a missed slot is not
   retried later — the next chance is 7 days later. Two consecutive
   missed/failed Sundays plus a backup ~0.4 days before the third
   slot gives a ~20.6-day gap.
2. **Scheduler lives in the web container.** `schedule:work` runs
   from `backend/docker/entrypoint.sh` in the same container as the
   web server. Any period where the container was down, restarting,
   redeploying, or (on the old Render free tier) asleep at Sunday
   22:45 Nepal time (09:00 Pacific, before the old 10:00–24:00
   Pacific keep-alive window) silently skips that week's backup.
3. **Failures were silent.** A failed `backup:r2` (R2 credentials,
   age binary/key, `pg_dump` version, disk) only wrote a log line
   and a Failed metadata row; Failed rows never reset the overdue
   clock, and nobody was notified, so a persistent failure repeats
   weekly until someone opens the Backups page.
4. **Local copies vanish on deploy**, so the retained-gap figure is
   measured over the newest 7 R2 copies; gaps older than that
   window are invisible, and a manual backup resets the clock
   without fixing the scheduled job.

Fixes implemented in code: the daily overdue email, immediate
failure email, and missed-run catch-up above (no production
catch-up run recorded yet, so live self-healing is unverified) —
once deployed and running, a missed Sunday slot self-heals
at the next daily 03:10 check (if the container and R2 access are
back), bounding a scheduler outage to roughly a day past the
7-day-plus-6-hour overdue threshold instead of whole weeks. Still
manual: after any alert, check the server log for why the Sunday
slot was missed or the backup failed; catch-up does not fix a
persistent cause (bad R2 credentials, missing age key), it only
retries once per interval and keeps alerting.

Still unproven without live evidence: which mechanism actually
caused the 20.6-day gap. That needs the production server log
around the missed Sunday slots and an R2 listing with timestamps
(`backups/*.json` `created_at` values) — neither is available from
the repository, and no production access was used for this
investigation.
