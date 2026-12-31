# Review 25 tracker — status of every item, blocked named

Started 31 Dec 2026. One row per review item: **done** (with the
evidence), **partial** (what exists, what gap remains), or
**blocked** (on whom/what, exact next step). A substitute is always
labelled a substitute; it never upgrades a blocked item to done.
Other tracks append their rows under their heading — do not delete
or reword another track's row, add a dated note instead.

## Track C — ops / docs / CI (31 Dec 2026)

| # | Item | Status | Evidence / gap / next step |
| --- | --- | --- | --- |
| C1 | Wire `scripts/publish-test-metrics.sh` into `tests.yml` (replace pull --rebase/push, keep concurrency) | Done locally, **not on origin** | `publish-metrics` job now runs the script with `TESTED_SHA=${{ github.sha }}`, `fetch-depth: 0`, same `publish-test-metrics` concurrency group. Race simulations pass (`python3 scripts/publish-test-metrics.test.py`). Next step: owner/parent pushes the workflow file through the GitHub web UI (connector has no Workflows permission); until then origin still has the rebase version. |
| C2 | SAST + container scanning (free tools, not breaking) | Done locally, **not on origin**; report-only | New `.github/workflows/security.yml`: Semgrep `p/php`+`p/javascript` (CodeQL has no PHP extractor, so it would miss most of this codebase), Gitleaks full-history, Trivy filesystem scan per push/PR, Trivy image scan of `backend/Dockerfile` weekly/manual. Findings upload as artifacts and do not fail jobs yet; tool/build errors do fail. Next step: web-UI push, triage first reports, then flip one job at a time to gating. No DAST/pen test — still not done. |
| C3 | Independent uptime monitoring | Partial | Existing `scripts/uptime-check.mjs` (self-hosted, Option A in [monitoring.md](monitoring.md)) plus new scheduled `.github/workflows/uptime.yml` (Option C): GitHub runners ping `/healthz` every 30 min, 2 consecutive failures = failed run (+ optional `UPTIME_ALERT_WEBHOOK_URL` secret). Limits stated in the workflow and monitoring.md: GitHub schedule delay/drop, ~30 min detection latency, failure email depends on owner notification settings, Actions-minute cost on private repos. Blocked part: external monitor account (Option B) is an owner signup, not done; workflow reaches origin only via web UI. |
| C4 | Staging load test | **Blocked (no staging instance); local substitute done** | Runnable substitute: `scripts/load/load-local.mjs` (+ k6 script), localhost-only by default, booking/AI opt-in, now with argument bounds, remote-AI refusal, fetch timeout and a no-network `--check` smoke (run 31 Dec 2026, see [load-and-e2e-testing.md](load-and-e2e-testing.md)). Recorded local runs 25/28 Dec 2026 prove flows, not capacity. Next step for the real item: provision a staging instance (Postgres, seeded) and run the seat-contention procedure in load-and-e2e-testing.md; the staging row there stays "not run yet" until then. Never load-test the live demo. |
| C5 | Postgres booking contention (last seat) | Done (already covered) + gap closed locally | `PostgresParallelConcurrencyTest::test_parallel_last_seat_exactly_one_winner` already races 8 forked learners on separate Postgres connections: exactly 1 winner, 7 validation failures, 1 Booked row. Gap found and added 31 Dec 2026: same learner double-submitting the same lesson in parallel (6 racers, all idempotent-ok, exactly 1 Booked row). Both skip on SQLite and execute only in the CI `backend-postgres` job — local run 31 Dec: 5 tests, 5 skipped. Proof = green CI run containing them; do not claim local execution. |
| C6 | Encrypted backup restore drill | **Blocked on owner age key; local substitute re-run** | Real drill needs the owner's age private key + a real R2 `.zip.age` copy; procedure in [backup-restore-drill.md](backup-restore-drill.md), never run yet, key must never go on server/CI. Substitute `scripts/restore-drill-local.sh` (synthetic SQLite + openssl, **not age/R2/Postgres**) re-run 31 Dec 2026: PASS, wrong passphrase rejected, 3 restores exact counts/integrity/checksum. Next step: owner runs the documented drill on their machine and records date/backup ID/timings in backup-restore-drill.md. |
| C7 | This tracker | Done | This file. Blocked items below stay blocked until their named next step happens. |

## Blocked items (all tracks — named, with exact next step)

| Item | Status | Why blocked / exact next step |
| --- | --- | --- |
| Real V2 + V3 AI evaluation (live Gemini scoring) | **Blocked on AI quota** | No quota spent in this review. Next step: when quota is available, run the prepared V2 packet/sheet ([gemini-v2-eval-packet.md](gemini-v2-eval-packet.md)) and the V3 equivalent against the real model, then record model, date, n and scores in the packet doc — author-labelled/single-rater limits stated, no generalisation claim. |
| Formal in-app verification of questions | **Blocked: 0/1178** | Developer-reviewed samples exist but set no `answer_verified_at`; see [verification-reconciliation.md](verification-reconciliation.md). Next step: verify questions one by one in Admin → Content Readiness against source (or a proven row-by-row import matching id + review hash). Do not bulk-mark from packets. |
| Independent validation (content/AI, non-developer rater) | **Blocked on an independent reviewer** | All human reviews so far are single-rater by Sumit. A 441-row independent reviewer sheet is prepared for an outside rater. Next step: give that sheet to a reviewer who is not the developer, collect their verdicts unchanged, record agreement + disagreements; until then no "independently validated" claim anywhere. |
| Physical-device check | **Blocked on real hardware** | Emulation audits exist ([device-emulation-audit.md](device-emulation-audit.md), [flutter-pwa-emulation-audit.md](flutter-pwa-emulation-audit.md)); they are substitutes. Next step: run [flutter-physical-device-checklist.md](flutter-physical-device-checklist.md) / [pwa-offline-physical-checklist.md](pwa-offline-physical-checklist.md) on a real Android (and iOS if available) device and record device/OS/date. |
| Screen-reader check | **Partial: iOS VoiceOver done by Sumit 30 Dec 2026; rest blocked** | VoiceOver on iOS was checked by Sumit on 30 Dec 2026. Still not done: NVDA/JAWS (desktop), TalkBack (Android), and any session by a disabled user. Next step: run the remaining readers in [human-session-checklists.md](human-session-checklists.md) §3 and record reader/browser/date/findings in [screen-reader-a11y-audit.md](screen-reader-a11y-audit.md). |
| Real pilot (learners / one school) | **Blocked on recruiting people** | Plan only ([usability-pilot-plan.md](usability-pilot-plan.md)); no pilot has run, no real learner or school recruited, persona review is a synthetic substitute. Next step: Sumit recruits 5 licence candidates for the usability sessions (then one school for the pilot), runs the scripted tasks, records per-task counts + verbatim quotes. |
| Workflow files reaching origin (C1–C3) | **Blocked on GitHub web UI push** | The connector has no Workflows permission. Next step: paste/commit `.github/workflows/tests.yml`, `security.yml`, `uptime.yml` through the GitHub web UI, then verify the first runs (Tests publish-metrics, Security scan reports, Uptime schedule) before quoting any of them as live. |
| External uptime monitor account (Option B) | **Blocked on owner signup** | Dashboard-only step; `/healthz` is already compatible. Next step: owner creates the free account, points it at `https://learn-to-drive.sumitkc74.com.np/healthz`, alert after 2 consecutive failures. |
| Staging instance for load/contention runs (C4) | **Blocked: none exists** | See C4. Next step: provision staging (Postgres) or explicitly accept the local substitute + CI Postgres races as the ceiling and say so in quality.md. |
| Age-key encrypted R2 restore (C6) | **Blocked on owner** | See C6. |

## Other tracks

Rows for the remaining review-25 items are appended by their owning
tracks under this heading, same format: done with evidence, partial
with the gap named, blocked with who/what and the exact next step.
