# Limitations (honest list, Dec 27, 2026)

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
- AI study chat answers can be wrong. The frozen v1 40-prompt
  evaluation scored 37/40 (92.5%) on a real Gemini run
  (`gemini-3.5-flash-lite`, 27 Dec 2026 Nepal time, refusals 8/8),
  automatic scoring is keyword matching. Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend. See
  [gemini-scoring-packet.md](gemini-scoring-packet.md). The v2
  30-prompt set (Nepali, citations, prompt injection) first real run
  (live Admin, 27 Dec 2026 PST) scored **18/30** automatic score, refusals **6/14**, 12 hallucination flags, with **4 rows failing on HTTP 429 (provider quota/rate limit)**. Because 4 rows
  were provider quota errors rather than model answers, 18/30 is
  distorted and must not be quoted as model quality; a clean rerun
  and human rescore are still outstanding; see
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
  `npm audit --omit=dev` (0 vulnerabilities locally, now a CI step).
- Not done: `composer audit` (no Composer binary locally, not in
  CI — PHP dependency scan unverified), SAST (CodeQL/Semgrep),
  container/DAST scanning, and any independent penetration test.
  A clean secret/npm scan is not proof the app is secure.

## Human / independent validation — blocked

These need a second person or real users and are **blocked**, not
done; single-rater results above must never be quoted as
independent validation:

- Independent (second-person) review of the 210 answer keys, the
  educational/translation sample, and the chat-evaluation rescore —
  all so far single-rater by Sumit.
- Clean real-model v2 chat evaluation (30 prompts): first run
  18/30 was distorted by 4 HTTP 429 quota rows; blocked on provider
  quota for a full rerun, then human rescore. Stub results are
  harness-only.
- Moderated usability testing, screen-reader user testing, and
  physical-device checks (real Android/iOS, PWA install, camera).
- Real-school pilot and real payments (merchant keys not
  configured); no real user/revenue figures exist to quote.
- Independent security review / penetration test (above).
