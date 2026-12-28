#!/usr/bin/env bash
# Local substitute for the encrypted R2 restore drill.
# See docs/backup-restore-drill.md ("Local encrypted-restore substitute").
#
# What it does, entirely inside a fresh scratch directory under /tmp:
#   1. builds a synthetic SQLite database (deterministic rows),
#   2. dumps it, writes a SHA-256 manifest, tars dump + manifest,
#   3. encrypts the tar with a throwaway random passphrase
#      (openssl AES-256-CBC + PBKDF2; age is used in production and
#      is not required here — this proves the encrypt -> decrypt ->
#      verify -> restore mechanics, not the age/R2 path),
#   4. proves a wrong passphrase fails,
#   5. decrypts, verifies manifest hashes, restores into a new
#      scratch database, checks integrity / foreign keys / row
#      counts / content checksum against the source,
#   6. deletes the passphrase and (unless --keep) the scratch dir.
#
# Safeguards: refuses to run outside a fresh /tmp scratch dir, never
# reads .env, never touches the network, never writes into the repo.
set -euo pipefail

KEEP=0
[ "${1:-}" = "--keep" ] && KEEP=1

for bin in sqlite3 openssl tar sha256sum; do
  command -v "$bin" >/dev/null || { echo "missing required tool: $bin" >&2; exit 2; }
done

SCRATCH="$(mktemp -d /tmp/ltd-restore-drill.XXXXXX)"
case "$SCRATCH" in
  /tmp/ltd-restore-drill.*) ;;
  *) echo "refusing unexpected scratch path: $SCRATCH" >&2; exit 2 ;;
esac
cleanup() {
  rm -f "$SCRATCH/passphrase" "$SCRATCH/wrong-passphrase"
  if [ "$KEEP" -eq 0 ]; then rm -rf "$SCRATCH"; else echo "kept scratch: $SCRATCH"; fi
}
trap cleanup EXIT
echo "scratch=$SCRATCH"

now_ms() { date +%s%3N; }
phase() { echo "phase=$1 ms=$(( $(now_ms) - $2 ))"; }

# --- 1. synthetic source database -----------------------------------
T0=$(now_ms)
sqlite3 "$SCRATCH/source.sqlite" <<'SQL'
PRAGMA journal_mode=DELETE;
CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, role TEXT NOT NULL);
CREATE TABLE questions (id INTEGER PRIMARY KEY, category TEXT NOT NULL, text_en TEXT NOT NULL, answer TEXT NOT NULL);
CREATE TABLE notices (id INTEGER PRIMARY KEY, title TEXT NOT NULL, published_at TEXT NOT NULL);
CREATE TABLE attempts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id),
                       question_id INTEGER NOT NULL REFERENCES questions(id), correct INTEGER NOT NULL);
WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x < 300)
INSERT INTO users SELECT x, 'user' || x || '@example.test', CASE WHEN x % 50 = 0 THEN 'Admin' ELSE 'Learner' END FROM n;
WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x < 1200)
INSERT INTO questions SELECT x, 'cat' || (x % 5), 'Synthetic question ' || x || ' about road rule ' || (x % 37), char(65 + (x % 4)) FROM n;
WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x < 100)
INSERT INTO notices SELECT x, 'Synthetic notice ' || x, '2026-12-' || printf('%02d', (x % 28) + 1) FROM n;
WITH RECURSIVE n(x) AS (SELECT 1 UNION ALL SELECT x+1 FROM n WHERE x < 5000)
INSERT INTO attempts SELECT x, (x % 300) + 1, (x % 1200) + 1, x % 2 FROM n;
SQL
phase seed "$T0"

counts() { # db -> "users questions notices attempts"
  sqlite3 "$1" "SELECT (SELECT count(*) FROM users)||' '||(SELECT count(*) FROM questions)||' '||(SELECT count(*) FROM notices)||' '||(SELECT count(*) FROM attempts);"
}
content_checksum() { # order-stable hash of all rows, both sides
  sqlite3 "$1" ".mode list" \
    "SELECT * FROM users ORDER BY id;" "SELECT * FROM questions ORDER BY id;" \
    "SELECT * FROM notices ORDER BY id;" "SELECT * FROM attempts ORDER BY id;" | sha256sum | cut -d' ' -f1
}
SRC_COUNTS="$(counts "$SCRATCH/source.sqlite")"
SRC_SUM="$(content_checksum "$SCRATCH/source.sqlite")"
echo "source_counts=$SRC_COUNTS"
echo "source_content_sha256=$SRC_SUM"
echo "source_bytes=$(stat -c%s "$SCRATCH/source.sqlite")"

# --- 2. dump + manifest + archive -----------------------------------
T0=$(now_ms)
mkdir "$SCRATCH/payload"
sqlite3 "$SCRATCH/source.sqlite" ".dump" > "$SCRATCH/payload/database.sql"
printf 'synthetic referenced upload\n' > "$SCRATCH/payload/upload.txt"
(cd "$SCRATCH/payload" && sha256sum database.sql upload.txt > manifest.sha256)
tar -cf "$SCRATCH/backup.tar" -C "$SCRATCH/payload" database.sql upload.txt manifest.sha256
phase dump_archive "$T0"
echo "archive_bytes=$(stat -c%s "$SCRATCH/backup.tar")"

# --- 3. encrypt with throwaway passphrase ---------------------------
T0=$(now_ms)
openssl rand -base64 48 > "$SCRATCH/passphrase"
chmod 600 "$SCRATCH/passphrase"
openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt \
  -in "$SCRATCH/backup.tar" -out "$SCRATCH/backup.tar.enc" \
  -pass "file:$SCRATCH/passphrase"
phase encrypt "$T0"
echo "encrypted_bytes=$(stat -c%s "$SCRATCH/backup.tar.enc")"
echo "encrypted_sha256=$(sha256sum "$SCRATCH/backup.tar.enc" | cut -d' ' -f1)"

# --- 4. wrong passphrase must fail ----------------------------------
openssl rand -base64 48 > "$SCRATCH/wrong-passphrase"
if openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 \
     -in "$SCRATCH/backup.tar.enc" -out "$SCRATCH/should-not-exist.tar" \
     -pass "file:$SCRATCH/wrong-passphrase" 2>/dev/null; then
  echo "FAIL: wrong passphrase decrypted the archive" >&2; exit 1
fi
rm -f "$SCRATCH/should-not-exist.tar"
echo "wrong_passphrase=rejected"

# Simulate losing the plaintext: only the encrypted copy survives.
rm -rf "$SCRATCH/payload" "$SCRATCH/backup.tar"

# --- 5. decrypt + verify + restore (timed, 3 runs) ------------------
for run in 1 2 3; do
  T0=$(now_ms)
  mkdir "$SCRATCH/restore$run"
  openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 \
    -in "$SCRATCH/backup.tar.enc" -out "$SCRATCH/restore$run/backup.tar" \
    -pass "file:$SCRATCH/passphrase"
  tar -xf "$SCRATCH/restore$run/backup.tar" -C "$SCRATCH/restore$run"
  (cd "$SCRATCH/restore$run" && sha256sum -c manifest.sha256 >/dev/null)
  sqlite3 "$SCRATCH/restore$run/restored.sqlite" < "$SCRATCH/restore$run/database.sql"
  INTEGRITY="$(sqlite3 "$SCRATCH/restore$run/restored.sqlite" 'PRAGMA integrity_check;')"
  FK="$(sqlite3 "$SCRATCH/restore$run/restored.sqlite" 'PRAGMA foreign_key_check;' | wc -l)"
  R_COUNTS="$(counts "$SCRATCH/restore$run/restored.sqlite")"
  R_SUM="$(content_checksum "$SCRATCH/restore$run/restored.sqlite")"
  [ "$INTEGRITY" = "ok" ] || { echo "FAIL run$run integrity=$INTEGRITY" >&2; exit 1; }
  [ "$FK" -eq 0 ] || { echo "FAIL run$run foreign_key_violations=$FK" >&2; exit 1; }
  [ "$R_COUNTS" = "$SRC_COUNTS" ] || { echo "FAIL run$run counts $R_COUNTS != $SRC_COUNTS" >&2; exit 1; }
  [ "$R_SUM" = "$SRC_SUM" ] || { echo "FAIL run$run content checksum mismatch" >&2; exit 1; }
  phase "restore_run$run" "$T0"
  echo "restore_run$run counts=$R_COUNTS integrity=ok fk_violations=0 checksum=match"
done

echo "RESULT=PASS (local substitute only: synthetic SQLite + openssl; not age, not R2, not Postgres, not production)"
