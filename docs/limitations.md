# Limitations (honest list, Dec 29, 2026)

What Learn to Drive does **not** do yet, or only does in demo form.
Kept current so portfolio claims never outrun the product.

## Schools and bookings

- The live demo is practice mode: bookings, enrollments and payments
  are simulated. No real seat is reserved and no school is contacted.
- The 29 demo schools are **listed** directory entries compiled from
  public sources (see [driving-schools.md](driving-schools.md)), not
  partner schools. Nobody from those schools has claimed or confirmed
  their page; instructors, cars and package prices shown for them are
  demo data, labelled as such on the school page.
- Map pins are neighbourhood-accurate (area-centre coordinates), not
  door-accurate, until an admin verifies exact coordinates.
- All 29 seeded listings now carry a source name and an http(s)
  source URL (the 22 regional ones were paired with their source
  URLs on Dec 25, 2026; an admin-set URL is never overwritten by the
  seeder). A source link shows where the listing was compiled from,
  not that the school confirmed it.
- No real-school pilot has run yet, and merchant keys for eSewa/Khalti
  are not configured, so no real payment has ever been taken.
- School claim requests are reviewed manually by an admin; there is
  no automatic identity verification.

## Learning content

- Practice questions are a study aid, not the official exam. Official
  pool questions come from the DoTM 2082-83 collection; malformed
  extractions are held as Draft rather than published.
- The 210 corrected answer keys were human-reviewed by Sumit
  (single-rater, not independent, 26 Dec 2026 PST): **210/210 agree**
  (A/K 138, B 72), 0 disagree, 0 unsure. No second-person independent
  review has been done, so they are not independently verified.
- Educational validation sample reviewed by Sumit (single-rater, not
  independent, 27 Dec 2026 PST): questions **101/101 agree/ok**;
  Nepali translations **56/60 ok, 4/60 awkward** (one fixed to
  English per his note, three unchanged without a correction).
  Not independently validated.
- Diagram state (seeded bank, audited locally Dec 28, 2026):
  required-diagram questions are **200/200 with a diagram attached**
  (0 missing), and **16 optional** sign questions describe the sign
  in words and have no illustration (not a defect). The **12
  live-only rows** that are not in the seed data have **not been
  verified live**; their classification is unverified until the
  post-deploy readiness check in
  [diagram-classification-and-ak415.md](diagram-classification-and-ak415.md)
  runs against the live bank. No live verification is claimed here.
- AI study chat answers can be wrong. The frozen v1 40-prompt
  evaluation scored 37/40 (92.5%) on a real Gemini run
  (`gemini-3.5-flash-lite`, 27 Dec 2026 Nepal time, refusals 8/8),
  automatic scoring is keyword matching. Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend. See
  [gemini-scoring-packet.md](gemini-scoring-packet.md). The v2
  30-prompt set (Nepali, citations, prompt injection) first real run
  (live Admin, 27 Dec 2026 PST) was quota-distorted (18/30,
  refusals 6/14, 12 hallucination flags, 4 HTTP 429 rows) and must
  not be quoted. Clean full rerun (live Admin, 27 Dec 2026 PST):
  **18/30** automatic score, refusals **7/14**, 11 hallucination
  flags, **no HTTP 429 rows** — quotable as the automatic keyword
  result only. Human rescore (Sumit, single-rater, not independent, 27 Dec 2026 PST; 5 flagged rows re-rated 28 Dec 2026 PST): **28/30 correct** — 13 grounded-correct + 1 correct-paraphrase (ne-bank-3), 14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1; generic non-answers). Re-rate: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Of the 12 automatic failures, 10 are scorer misses and 2 are genuinely wrong. Automatic stays **18/30**; report both, never blend. See
  [gemini-v2-eval-packet.md](gemini-v2-eval-packet.md).

## Product and operations

- Premium is Rs 500 one-time in the demo configuration; online
  checkout is gated off until merchant credentials exist.
- Hosting is a small free-tier container (0.2 vCPU / 512 MB): latency
  figures in [quality.md](quality.md) are snapshots, not guarantees.
  Load/stress scripts exist ([load-and-e2e-testing.md](load-and-e2e-testing.md))
  but no run has been recorded, so no throughput or concurrency
  figure is quoted anywhere.
- Flutter parity is partial: some flows (private-session requests,
  package split alternatives, staff management, map, gateway
  checkout) hand off to the responsive website.
- Physical-device checks (real Android/iOS, real-phone PWA install,
  camera flows) and moderated usability testing have not been done;
  accessibility checks so far are automated/markup-level plus
  Lighthouse, not screen-reader user testing.
- Screenshots in the README are a dated December 2026 snapshot; the
  live pages may have changed since.
- Test figures on the demo page are the latest CI-published
  snapshot (`backend/config/test-metrics.json`; Jan 1, 2027 CI,
  commit `88bc370`: 1,571 tests, 1,563 passed, 0 failed,
  8 skipped, 91.08% lines), not a live count, and the tested
  commit they were measured on can differ from the deployed
  commit. The page shows both separately; the deployed commit is
  "not recorded" until the owner records `APP_DEPLOYED_COMMIT`
  after a deploy (`scripts/deployed-commit.mjs` + the Northflank
  step in [operations.md](operations.md)), because no host injects
  it today; a value not updated after the next deploy goes stale,
  which `scripts/verify-deployment.mjs --expected-commit` catches. Metrics publishing is
  serialised and stale-run-safe in this repo's `tests.yml` /
  `scripts/publish-test-metrics.sh` (see
  [quality.md](quality.md)); workflow files reach `origin` only
  via the GitHub web UI, so that protection is live only once the
  workflow there is updated.
- AI health (Health / Settings / Chat Evaluation) is inferred from
  recorded calls in the last 24 hours, never a live Gemini probe
  (probing would spend quota per page load): "Configured" with no
  recent calls means the key is set but reachability is unproven,
  and a provider outage with no attempted calls will not show as
  Degraded until a call fails. See [monitoring.md](monitoring.md).
- Chat-evaluation history covers finished **admin** runs only
  (newest 20 shown per dataset); command-line runs overwrite the
  latest report without archiving, and archives are not pruned.
  Row filtering and safe-markdown answer rendering do not change
  the keyword scoring caveats above.
- App backups are weekly (Sunday 22:45 Nepal time), so uploads and
  any data only in the app backup can lose up to ~7 days; the
  database provider's own daily backups bound database loss to
  ~24 hours but exclude uploads. The Backups page flags overdue
  (older than 7 days + 6-hour grace) and the largest gap among
  retained copies (newest 7), so older missed runs are invisible.
  A daily check emails the owner when a backup is overdue, a
  failed run alerts immediately, and missed-run **catch-up is
  implemented** (Dec 28, 2026: the daily check runs the missed
  backup itself, at most once per 20 hours by default) — but no
  catch-up run against production has been recorded yet, so its
  live behaviour is unverified. The exact cause of the earlier
  ~20.6-day gap between retained backups is **unproven**; it needs
  production logs / an R2 listing
  ([backup-restore.md](backup-restore.md)).
  Production (Postgres) backups are dump-checked, not test-restored
  on the server — restore proof is the CI drill
  ([backup-restore-drill.md](backup-restore-drill.md)) — and an
  age-encrypted backup's contents cannot be re-verified server-side
  at all, only its checksum. The old age private key was lost and
  rotated Dec 31, 2026: backups encrypted to the old key (including
  shared-key EcoVate/MealMate copies) are undecryptable. The owner
  decrypted a fresh backup (`e10e0637`) with the new key the same
  day, so decrypt is proven; a full restore of a real R2 copy into
  a scratch database remains **partial** (not done), and the local
  substitute drill is not production proof.
- Gemini dollar cost per chat/evaluation is unknown: the price env
  vars (`GEMINI_CHAT_INPUT_PRICE_PER_1M` /
  `GEMINI_CHAT_OUTPUT_PRICE_PER_1M`) are unset, so cost reports are
  null by design and no figure is quoted. Call/token bounds and the
  pricing formula are in [quality.md](quality.md). Local latency
  probe figures there are in-process, shared-VM numbers, not live
  latency.

## Security testing limits

- Automated coverage exists for login/AI rate limits, session
  regeneration/invalidation, and auth guards
  (`SecurityRateSessionGuardTest`, 13 tests, Dec 27, 2026), plus a
  secret scan in CI (clean locally Dec 27, 2026, 3,505 files) and
  `npm audit --omit=dev` (0 vulnerabilities locally; a step in
  this repo's `ci.yml`) and `composer audit --locked` (clean
  locally Dec 28, 2026 after patching egulias/email-validator,
  league/commonmark, and nette/utils; a hard-gate step with no
  `continue-on-error` in this repo's `tests.yml`). Workflow files
  reach `origin` only via the GitHub web UI, so verify both
  workflows on `origin/master` before quoting either audit as
  gating pushes.
- SAST/container scanning is wired locally but report-only and not
  yet on origin (Semgrep/Gitleaks/Trivy in
  `.github/workflows/security.yml`, 31 Dec 2026; first reports not
  triaged, nothing gates on it). DAST/dynamic scanning and any
  independent penetration test are not done. A clean
  secret/npm/composer/Semgrep/Trivy scan is not proof the app is
  secure.

## Human / independent validation — blocked

These need a second person or real users and are **blocked**, not
done; single-rater results above must never be quoted as
independent validation:

- A secondary human (not the author), AI-assisted, completed the
  441-row review sheet on 31 Dec 2026 (answer keys 203/210 agree,
  validation, translations, AI v1/v2 rescores; see
  `docs/independent-review-answered-2026-12-31.md`). Because AI
  assistance was used, this is a secondary review, **not**
  independent validation; formal verification remains 0/1,178.
- Independent (no AI assistance) second-person sample review is now
  done: Aditya Sewa completed the 441-row packet on 31 Dec 2026
  (answer keys 196/210 agree; see
  `docs/independent-review-aditya-2026-12-31.md`). Formal verification
  of all 1,178 recorded questions remains incomplete — the packet
  samples 311 questions. Stub results are harness-only.
- Moderated usability testing, screen-reader user testing, and
  physical-device checks (real Android/iOS, PWA install, camera).
- Real-school pilot and real payments (merchant keys not
  configured); no real user/revenue figures exist to quote.
- Independent security review / penetration test (above).
