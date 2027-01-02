# Review Jan 1, 2027 (27 items) — tracker

One row per item: **done** (with evidence), **partial** (what
exists, what gap remains), or **blocked** (on whom/what, exact next
step). Nothing here is pushed; workflow files reach origin only
through the GitHub web UI. Other tracks append their rows under
their heading — do not delete or reword another track's row.

## Track B — ops / content (1 Jan 2027)

| # | Item | Status | Evidence / gap / next step |
| --- | --- | --- | --- |
| B1 | Uptime env/schedule/confirmation mismatch | Done locally, **not on origin** | Workflow now `*/30`, passes `UPTIME_URL` (legacy `HEALTH_URL` secret still honoured), probes with `--attempts 2 --retry-delay-ms 60000` so only two consecutive failures alert/open the issue; script accepts `HEALTH_URL` alias; docs/monitoring.md aligned. `node --test scripts/uptime-check.test.mjs` green incl. new confirmation tests. Next: web-UI push of `uptime.yml`, verify first scheduled run. |
| B2 | Wire publish-test-metrics.sh into tests.yml | Done locally, **not on origin** | Rebase/push block replaced by `bash scripts/publish-test-metrics.sh` with `TESTED_SHA=${{ github.sha }}`, `fetch-depth: 0`, same `publish-test-metrics` concurrency group; race simulations + ops script tests added to the secret-scan job. `bash -n` ok (no shellcheck on VM), `python3 scripts/publish-test-metrics.test.py` passes. Next: web-UI push. |
| B3 | Security workflow (Semgrep/Gitleaks/Trivy) | Done locally, **not on origin**; report-only | `.github/workflows/security.yml` created (adapted from the earlier local version): Semgrep p/php+p/javascript, Gitleaks full history, Trivy fs per push/PR, Trivy image weekly; findings are artifacts, jobs do not gate yet. Actions use the repo's major-version pins; Trivy pinned 0.28.0; Semgrep image is `latest` (unpinned — pin after first triage). Next: web-UI push, triage first reports, gate one job at a time. |
| B4 | Deployed commit recorded automatically | Done locally, **not on origin / not live** | Release workflow now runs `scripts/promote-release.sh`: promotes the green master SHA to `release` with a stamp-only `backend/.deployed-commit` commit (gitignored on master, force-added on release, older never overwrites newer, force-with-lease). `config/quality.php` + entrypoint read it as last fallback; never guessed. Simulations (`scripts/promote-release.test.py`) + PHPUnit stamp tests green. Partial until: workflow files pushed via web UI **and** Northflank pointed at `release` branch, then verify demo page shows the SHA. |
| B5 | Live question audit (69 flagged) | Done (record); live rows untouched | [live-question-audit-2027-01-01.md](live-question-audit-2027-01-01.md): 1,178 live = 1,118 seeded matched + **60 live-only Published** (30 EN/NE topic pairs), 0 seeded missing, 0 content drift; 69 = 60 + 9 false positives from matching against review-sheet texts. `questions:audit-bank --csv` added so the audit is reproducible against the full seeded manifest. Open owner decision: seed the 60 in code or remove live; 6 Draft-status drifts named in the record. Nothing deleted. |
| B6 | Formal verification vs fidelity/correctness | Partial | Three claims separated in [verification-reconciliation.md](verification-reconciliation.md); `Question::officialKeyDisputed()` flag from reviewer-note explanations; `questions:import-reviewer-verdicts` imports agree rows only, dry-run default, drift-skipping, provenance + audit log, disputed never bulk-marked (PHPUnit green). Still partial: formal verification remains **0/1,178** — import not run on production (owner decision), 60 live-only sheet unanswered, B 260 fidelity unresolved. |
| B7 | Backup age-key rotation recorded | Done (docs); restore partial | backup-restore.md, backup-restore-drill.md, limitations.md, operations.md updated: old key lost, old backups (incl. shared-key EcoVate/MealMate) undecryptable, `BACKUP_AGE_PUBLIC_KEY` rotated, fresh backup `e10e0637` decrypted by owner Dec 31, 2026. **Partial:** full R2 restore into a scratch DB still not done. |
| B8 | Stale test/coverage figures + this tracker | Done | README, quality.md, limitations.md updated to Jan 1, 2027 CI figures from `backend/config/test-metrics.json`: 1,571 tests (1,563 passed, 0 failed, 8 skipped), 91.08% lines (12,692/13,935), commit `88bc370`. This tracker created. |
| B9 | Payment lifecycle failure tests | Done | Existing refund success/failure + stacked-access tests confirmed; gap closed in `Review27PaymentLifecycleTest`: verify lookup HTTP 500 and connection failure grant nothing and retry succeeds, refunded payment cannot be re-granted by verify replay (mocked HTTP, no merchant). No webhook endpoint exists — documented in premium-payments.md with background-processing rationale (sync queue + pdf-extraction worker; dedicated payment worker deliberately not built for single-container hosting). |
| B10 | PostgreSQL load run | Done locally (bounded); staging still partial | Embedded PostgreSQL 18.4, seeded 1,118, `load-local.mjs --vus 3 --iterations 20 --book`: zero 500s, no SQLite lock artifact, booking contention 422; thresholds failed on app rate limits (429) and shared-VM p95 — recorded honestly in [load-and-e2e-testing.md](load-and-e2e-testing.md). `PostgresParallelConcurrencyTest` 5/5, `BookingConcurrencyTest` 5/5 on the same cluster. Never loaded live. Staging seat-contention run remains not run (no staging instance). |

## Other tracks (AI, UX/mobile) — 17 items

Rows for the remaining 17 of the 27 review items are appended by
their owning tracks under this heading, same format. Track B was
not given those items' text, so they are not listed or guessed
here; the tracker is complete only once those rows land.

## Blocked / partial summary (Track B)

- Workflow files (B1–B4) reach origin only through the GitHub web
  UI; until pushed and first runs verified, none of them is live.
- B4 also needs Northflank pointed at the `release` branch.
- B5: 60 live-only rows need an owner seed-or-remove decision and
  their review sheet answered.
- B6: formal verification 0/1,178 until the import is run on
  production with reviewer verdicts; B 260 unresolved.
- B7: full R2 restore into a scratch database not done (decrypt
  proven).
- B10: no staging instance; local PostgreSQL run is not a staging
  capacity proof.

## Track A — AI (1 Jan 2027)
Citation negation/unrelated-source veto, Romanized Srot/refusal/language scorer + chat retry, v4 120-prompt held-out set wired (unmeasured, quota), blind reviewer sheet-builder (fresh answers not local — export + reviewer blocked), latency p99/cost-per-success/retry rate, unsupported-claim counts separate. Targeted tests green; no real Gemini calls.

## Track C — UX/mobile (1 Jan 2027)
Learner next-step primary + consolidated entry points + exam-vs-driving copy (Nepali translation unreviewed), admin panels collapsed + review-queue keyboard/select-all (bulk publish deliberately not added), Nepali/360px CSS, Flutter compile break fixed + handoff tests (flutter test timed out — unproven), funnel counts from existing records. Pilot/physical/screen-reader blocked on people/hardware.
