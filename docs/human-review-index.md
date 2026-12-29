# Human review — start here (ready for Sumit, 26 Dec 2026)

Everything below is prepared and fillable. Rows 1–5 (Gemini rescore,
answer keys, validation, translations, Gemini v2) are done;
the rest has not been human-reviewed yet; automated/persona/emulation substitutes are
labelled as such in their own docs and never count as these sessions.
Work top to bottom; each row says who, how long, and what "done"
means. Copy a CSV under a new name (e.g. `…-sumit-2026-12-27.csv`)
before filling it — generators overwrite the originals.

## Priority order

| # | Packet / session | Rows | Who | Time | Done when |
| --- | --- | --- | --- | --- | --- |
| 1 | [Gemini rescore](gemini-scoring-packet.md) + [sheet](gemini-rescore-sheet.csv) | 40 (3 failures first) | Sumit (Admin access) | ~30 min failures+spot-check; ~1 h all 40 | Answers pasted from Admin report, verdict per row, human headline reported next to automatic 37/40 |
| 2 | [Answer-key packet](answer-key-review-packet.md) + [sheet](answer-key-review-packet.csv) | 210 | Independent reviewer if possible; Sumit alone = single-rater, say so | ~3–4 h, split by category | agree/disagree/unsure counts + every disagree row listed; disagrees fixed in pool, not packet |
| 3 | [Educational validation](educational-validation-packet.md): [questions](educational-validation-questions.csv) | 101 | Same reviewer as #2 | ~1.5 h | Key + wording verdicts; A/K #415 anomaly decided against DoTM PDF |
| 4 | [Educational validation](educational-validation-packet.md): [translations](educational-validation-translations.csv) | 60 | Native Nepali speaker | ~45 min | Verdict + correction for every non-`ok` row |
| 5 | [Gemini v2 packet](gemini-v2-eval-packet.md) + [sheet](gemini-v2-rescore-sheet.csv) | 30 | Sumit (done 27 Dec 2026 PST, single-rater) | done | Clean rerun auto 18/30 + human 28/30 recorded (re-rated 28 Dec 2026) in chat-evaluation/quality/limitations together |
| 6 | [Physical / screen-reader / usability sessions](human-session-checklists.md) | 4 sessions | Sumit + phone(s); 5 learners for usability | See sheet | Recording table filled per session; failures filed, not silently fixed in notes |

## Honesty rules (apply to every row)

- Single-rater by Sumit is allowed, but label it "single-rater
  (Sumit), not independent" wherever the result is quoted. Only a
  second person makes #2–#4 independent.
- Report counts with denominators (37/40, 3 of 5), never bare
  percentages, and never blend v1/v2 or automatic/human numbers.
- A `disagree` / `wrong` / critical usability finding is a product
  fix first and a documentation update second — do not edit the
  packet to match the product.
- Record date, device/OS or model, and who reviewed, in the sheet
  copy name or first notes row, so a later reader can tell runs apart.

## Current recorded state (26 Dec 2026)

- Gemini v1 latest: **37/40 (92.5%)**, refusals 8/8, failures
  bank-16, platform-2, platform-4, finished 27 Dec 2026 08:53 Nepal
  time (`gemini-3.5-flash-lite`). Previous: 36/40, then 33/40.
  Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend.
  v2 first real run (live Admin, 27 Dec 2026 PST) was
  quota-distorted (18/30, refusals 6/14, 12 hallucination flags,
  4 HTTP 429 rows — not quotable). Clean rerun (live Admin,
  27 Dec 2026 PST): **18/30**, refusals **7/14**, 11 hallucination
  flags, **no HTTP 429 rows**. Human rescore (Sumit, single-rater, not independent, 27 Dec 2026 PST; 5 flagged rows re-rated 28 Dec 2026 PST): **28/30 correct** — 13 grounded-correct + 1 correct-paraphrase (ne-bank-3), 14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1; generic non-answers). Re-rate: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Of the 12 automatic failures, 10 are scorer misses and 2 are genuinely wrong. Automatic stays **18/30**; report both, never blend.
- Answer keys: 210 corrected; human review done by Sumit
  (single-rater, not independent, 26 Dec 2026 PST): **210/210 agree**
  (A/K 138, B 72), 0 disagree, 0 unsure. Independent review by a
  second person still not done.
- Validation/translations: reviewed by Sumit (single-rater, not
  independent, 27 Dec 2026 PST): questions **101/101 agree/ok**;
  translations **56/60 ok, 4/60 awkward** (road-sign credit,
  "All cars", "Homepage", "GitHub repository ↗" — last fixed to
  English per his note, other three unchanged, no correction given).
  Independent/native second-person review still not done.
- Physical device, screen reader, real-learner usability: not done;
  emulation/markup/persona substitutes only.
