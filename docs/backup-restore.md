> **Folder layout:** Run Laravel commands from `backend/`; application-relative paths below refer to that folder.

# Local backup and recovery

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

When BACKUP_AGE_PUBLIC_KEY is set (Render dashboard, same age1 key as the
EcoVate/MealMate backups), every backup is encrypted with age after it is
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
