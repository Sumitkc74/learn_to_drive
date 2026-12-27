# Educational validation packet — questions and translations

Prepared 25 Dec 2026 (Slice C, local build only). This packet lets a
second person check a **sample** of the learning content and the
Nepali interface strings. It complements, and does not replace, the
full 210-row [answer-key review packet](answer-key-review-packet.md):
that packet covers every corrected key; this one samples the whole
pool and the translations, which have had no independent review.

## Sheets

- [educational-validation-questions.csv](educational-validation-questions.csv)
  — 101 rows: a stratified systematic sample of 100 from the 1,000
  official DoTM 2082-83 pool questions (500 Category A/K + 500
  Category B), plus 1 forced anomaly row (below).
- [educational-validation-translations.csv](educational-validation-translations.csv)
  — 60 rows sampled from the 1,977 keys in `backend/lang/ne.json`.

Rebuild both with `php scripts/build-educational-validation-packet.php`.
Sampling is systematic, not random — every 10th question inside each
of the 12 category+subject strata (sorted by question number), every
33rd translation key in sorted order — so anyone can regenerate the
identical packet and confirm no row was cherry-picked. Copy a
filled-in sheet under a new name before regenerating; the generator
overwrites.

## What the sample can and cannot prove

- 100 of 1,000 questions (10%), spread across all 6 subjects in both
  categories in proportion to their size. If a reviewer finds **zero**
  key errors in 100, the rule-of-three upper bound on the pool-wide
  error rate is about 3% (roughly: rates above ~3% would usually
  show up at least once in 100 draws). It does **not** prove the
  other 900 keys are right, and it says nothing about the 210
  corrected keys beyond the rows that overlap — those need the
  dedicated packet.
- 60 of 1,977 translation strings (~3%). Zero problems in 60 bounds
  the string-level problem rate only at ~5%. This is a smoke sample
  for a native speaker, not a full editorial pass.

## Mechanical checks already run (25 Dec 2026, scripted, no human)

- `ne.json`: 1,977 keys; only 2 values identical to their English
  source (`PREMIUM`, `PostgreSQL` — proper nouns, expected); 0
  placeholder (`:count`, `:name`, …) mismatches between source and
  Nepali; every other value contains Devanagari. Mechanical
  cleanliness is not translation quality — word choice, register and
  plain-English faithfulness still need a native speaker.
- Official pools: 1,000 rows, 6 subjects × 2 categories, exactly
  mirrored counts (130/110/90/80/60/30 per category). One anomaly:
  **Category A/K #415** ("What color are the boards placed to
  indicate direction?") has duplicate options — Green / Red / Red /
  Black, key D. Two identical choices make the item defective as
  written even if the key matches the PDF; it is force-included in
  the sheet, labelled `ANOMALY`. Fixing it means checking the DoTM
  PDF wording first (the duplicate may be in the source), not
  inventing a fourth option.

## How to review

Questions (needs the DoTM PDFs linked in the answer-key packet):

1. For each row, find the question number in its category PDF.
2. `reviewer_verdict_key`: `agree` / `disagree` / `unsure` — does the
   PDF tick match `key`?
3. `reviewer_verdict_wording`: `ok` / `typo` / `unclear` /
   `wrong-meaning` — is the question/options text faithful and
   understandable for a learner?
4. Note the PDF page for any `disagree`.

Translations (needs a native Nepali speaker; no PDF):

1. `reviewer_verdict`: `ok` / `awkward` / `wrong-meaning` /
   `too-formal` / `too-casual`.
2. Put a better wording in `reviewer_correction` whenever the verdict
   is not `ok`. Keep placeholders (`:count` etc.) unchanged.
3. Judge as a first-time learner would read it on a phone, not as a
   translator: short, plain, one idea per string.

Report counts per verdict and every `disagree` / `wrong-meaning`
row. A disagree means the seeded content must be fixed, not the
sheet edited to match.

## Status: reviewed by Sumit (single-rater, not independent)

Reviewed by Sumit (single-rater, not independent, 27 Dec 2026 PST):
questions **101/101 key agree, 101/101 wording ok** (including the
forced A/K #415 anomaly row, rated agree/ok as written);
translations **56/60 ok, 4/60 awkward**, 0 wrong-meaning.
Awkward rows, no correction supplied except as noted: the Nepal
road-sign SVG credit line, "All cars", "Homepage", and
"GitHub repository ↗" (note: no translation needed — `ne.json` now
keeps the English string for that key). The other three awkward
strings are unchanged pending a supplied correction. This is a
single-rater review, not independent validation; do not describe
the pool or Nepali copy as independently validated. Regenerating
the packet overwrites the filled CSVs.
