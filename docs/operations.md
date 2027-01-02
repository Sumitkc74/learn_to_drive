# Operations

One page for running the deployed demo: what watches it, how a
backup restore has actually been tested, the security checks that
really run, and how the deployed commit gets recorded. Detail lives
in the linked pages; this page only claims what those pages prove.

## Error monitoring — what exists

- **`/admin/health`** (admin sidebar → Health): failed queue jobs,
  pending job counts, recent errors / job failures / external-service
  failures, PDF worker and official-source status, and per-service
  status in one vocabulary — **Not configured**, **Configured**, or
  **Degraded — configured, recent failures**. Configuration alone
  never reads as healthy; for Gemini the status is decided from
  recorded successes/failures in a 24-hour window, with no live probe
  (probing would spend quota on every page load). Secret values are
  never displayed.
- **Structured log channels** (`backend/storage/logs/`, daily, 14
  days kept, written only through `App\Services\Monitoring`):
  `errors` (reported exceptions), `jobs` (queue job failures),
  `external` (payment gateway, Gemini chat, manual-payment storage
  failures). Credential-shaped context keys are dropped and messages
  truncated before writing; no request payloads or secret values are
  logged.
- **`GET /healthz`** is the public uptime probe: `200 {"status":"ok"}`
  when the app booted and can reach its database, `503` otherwise, no
  versions or counts exposed. Alert after 2 consecutive failures, not
  1 (one can be a deploy restart). Rule of thumb: healthz down = site
  down; healthz up but `external` failures rising on `/admin/health`
  = a provider (Gemini, gateway, mail, push) is failing while the
  site itself is fine.
- **Uptime alerting**: `scripts/uptime-check.mjs` (free, no signup,
  runs outside the production container, webhook alert once per
  outage and once on recovery) is implemented, and a GitHub Actions
  scheduled check (`.github/workflows/uptime.yml`, every 30 min,
  2 consecutive failures = failed run, optional webhook secret) is
  wired locally as the independent backstop — it starts only once
  the workflow reaches the default branch via the GitHub web UI,
  and its detection latency/alerting limits are stated in
  [monitoring.md](monitoring.md) Option C. An external monitor
  service still needs an owner signup that has **not** been done. There is no third-party error tracker
  (Sentry etc.) — `/admin/health` plus the log channels are the error
  monitoring that exists. Setup and limits: [monitoring.md](monitoring.md).

## Recording the deployed commit

The demo page shows the tested commit (from CI-published
`backend/config/test-metrics.json`) and the deployed commit
separately. Resolution order (`config/quality.php`, first valid
SHA wins): `APP_DEPLOYED_COMMIT` / host runtime names, the
Dockerfile build-arg stamp (`.build-commit`), then the
release-branch stamp (`backend/.deployed-commit`). Northflank
injects no commit by itself, so the automation is: the Release
workflow promotes each green master commit to `release` with a
stamp-only commit recording that SHA
(`scripts/promote-release.sh`; the stamp is gitignored on master
and force-added on release only, an older commit never overwrites
a newer stamp, and the push is force-with-lease). Once Northflank
builds the `release` branch and the workflow files are on origin
(GitHub web UI), every deploy records itself with no manual step.
Until then the page honestly says "Deployed commit: not
recorded" — the tested commit is never shown in its place. The
manual fallback below still works for a master-branch deploy.

Exact owner step (manual fallback), after each deploy succeeds:

```powershell
node scripts/deployed-commit.mjs <deployed-sha>
```

The script validates the SHA and prints the value and steps; then:

1. Northflank dashboard → the Learn to Drive service → Environment.
2. Set `APP_DEPLOYED_COMMIT=<deployed-sha>` (replace any previous
   value; it is not a secret).
3. Save and restart/redeploy the service so the container picks it up.
4. Verify: `node scripts/verify-deployment.mjs --expected-commit <deployed-sha>`
   — it reads "Deployed commit:" on `/learn/demo` and fails on a
   mismatch; `--require-version` also fails while it is not recorded.

Repeat after every deploy: until then the previous value is stale and
the page would name the older commit (step 4 catches exactly that).
Never set it before the deploy succeeds, and never copy the tested
commit instead. For a local/staging env file the same script stamps
it directly (`--write-env <path>`; it refuses `.example` templates so
a stamped value can never be committed and go stale). Build-arg
stamping also exists in the Dockerfile for hosts that pass a commit
build argument; Northflank does not populate one today, which is
why the release-branch stamp above is the automated path.

## Backup restore — tested, with the partial part named

- **Scheduled backup**: weekly (Sundays 22:45 Nepal time), verified
  age-encrypted archive uploaded to the private R2 bucket, 7 most
  recent kept; a daily check emails the owner if it is overdue, a
  failed run alerts immediately, and missed-run catch-up is
  implemented (no production catch-up run recorded yet). The exact
  cause of an earlier ~20.6-day gap between retained backups is
  unproven.
- **Restore drill, measured 25 Dec 2026** (synthetic scratch SQLite
  at roughly production content scale, production backup code):
  create + verify 0.207 s; restore (extract + SHA-256 manifest check
  + integrity/foreign-key checks + row counts) median 0.042 s over
  3 runs, exact counts every run. The same drill is pinned as
  `BackupRestoreDrillTest` in the normal suite, including
  tampered-archive rejection. A local encrypted-restore substitute
  (28 Dec 2026, openssl passphrase — **not age**) proved
  encrypt → lose plaintext → decrypt → verify → restore and the
  wrong-key failure. The Postgres scratch restore (real
  `database.sql` into a throwaway database) is wired into the CI
  `backend-postgres` job; it counts as proven only once that job is
  green with the test — check GitHub Actions, do not assume it.
- **Partial**: the old age private key was lost and rotated
  Dec 31, 2026 (old encrypted backups, including shared-key
  EcoVate/MealMate copies, are undecryptable; Northflank
  `BACKUP_AGE_PUBLIC_KEY` rotated). The owner decrypted a fresh
  backup (`e10e0637`) with the new key, so decrypt is proven.
  Restoring a real R2 `.zip.age` copy end to end into a scratch
  database is still not recorded — the procedure is in
  [backup-restore-drill.md](backup-restore-drill.md) and no live
  encrypted restore is claimed. RPO/RTO and the full procedure:
  [backup-restore.md](backup-restore.md),
  [backup-restore-drill.md](backup-restore-drill.md).

## Security checklist — only what is true

- [x] **Secret scan**: `scripts/check-secrets.py` (committed env/key
  files and provider token shapes) runs in the CI `guards` job and,
  once enabled with `git config core.hooksPath .githooks`, as a local
  pre-push hook. Root and `backend/` `.gitignore` ignore `.env*`
  (templates hold placeholders only) and key material.
- [x] **PHP dependency audit gate**: `composer audit --locked` runs
  as a hard gate (no `continue-on-error`) in the `tests.yml` backend
  job in this repo; clean locally 28 Dec 2026. Workflow files reach
  `origin` only through the GitHub web UI — verify the workflow on
  `origin/master` before quoting it as gating a push.
- [x] **JS dependency audit**: `npm audit --omit=dev` is a step in
  this repo's `ci.yml` frontend job (0 vulnerabilities locally
  27 Dec 2026); same origin-verification caveat as above.
- [x] **Rate limits and session guards are tested**: login throttles,
  registration 5/min per IP, per-minute AI throttles, daily AI caps,
  session-id regeneration on login/registration, logout invalidation,
  guest/non-admin rejection (`SecurityRateSessionGuardTest`, 13
  tests green locally 27 Dec 2026).
- [x] **Read-only demo admin**: mutating requests from the demo admin
  are refused with 403 (browser-tested in `e2e/tests/admin.spec.ts`);
  demo accounts can only make practice bookings, never hold a real
  seat.
- [x] **No secrets in monitoring**: log context is sanitized,
  `/admin/health` never displays secret values, AI failure reasons
  are plain-English categories, never raw provider messages.
- [~] **SAST/container scanning wired locally, report-only, not
  on origin** (31 Dec 2026): `.github/workflows/security.yml` —
  Semgrep `p/php`+`p/javascript` (CodeQL has no PHP extractor),
  Gitleaks full-history, Trivy filesystem per push/PR, Trivy image
  weekly. Findings are artifacts until triaged, then jobs become
  gates one at a time. Verify on origin after the web-UI push
  before quoting it as running.
- [ ] **Not done**: no DAST/dynamic scanning, no independent
  penetration test, no third-party error tracker, no external
  uptime monitor account. These are owner/independent-blocked, not
  silently skipped — see [limitations.md](limitations.md),
  [quality.md](quality.md) and
  [review-25-tracker.md](review-25-tracker.md).

## After every deploy

1. Verify the deployed commit was recorded (release stamp, or the
   manual step above) and run
   `node scripts/verify-deployment.mjs --expected-commit <sha>`.
2. Run the read-only smoke checks in
   [post-deploy-smoke.md](post-deploy-smoke.md).
3. Glance at `/admin/health`: no new failed jobs, no service newly
   Degraded.
