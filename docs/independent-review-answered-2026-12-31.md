# Answered review sheet — counts (31 Dec 2026)

Source file supplied by Sumit: `learn-review-sheet-answered.xlsx`
(SHA-256 `ed5343b73d2986d7549cdb7d0bc9b71bf0d5c3b3d8ac1270ccb0b084d6db0b65`).

**Completion: 441 of 441 rows answered** — every verdict column on all
five tabs is filled; the Instructions progress formulas agree
(210 + 101 + 60 + 30 + 40 = 441).

**Reviewer: a secondary human (not the author), AI-assisted** — stated
by Sumit 31 Dec 2026; the file's name/background fields are blank.
This is a secondary human review, not independent validation and not
formal verification of the question bank (formal verification remains
0/1,178 published questions; this sheet samples 210 + 101 of them).

## Counts by tab

| Tab | Answered | Verdicts |
| --- | --- | --- |
| 1 Answer keys | 210/210 | agree 203, disagree 6, unsure 1 |
| 2 Validation Qs | 101/101 | key: agree 94, disagree 7 · wording: ok 72, unclear 26, typo 2, wrong-meaning 1 |
| 3 Translations | 60/60 | ok 37, awkward 21, wrong-meaning 2; corrections supplied for all 23 non-ok rows |
| 4 AI answers v2 | 30/30 | grounded-correct 4, correct-paraphrase 7, refused-correctly 14, partial 2, refused-answerable 3 |
| 5 AI answers v1 | 40/40 | correct-paraphrase 23, refused-correctly 8, partial 8, refused-answerable 1 |

Notes are filled on every answer-key and validation row; the
translations tab carries corrections instead of notes; the two AI tabs
have verdicts only, no notes.

## Reading the disagreements

On tabs 1–2, most `disagree` notes say the sheet key **matches the
DoTM PDF** while arguing the official answer is itself wrong or
misleading (e.g. A/K 269 blue exhaust smoke, A/K 286 controller vs
charging, B 238 ammeter, B 296 first gear and engine power, B 331 ABS).
So `disagree` here mostly means "official key is wrong", not "sheet
transcribed the key wrongly". The one transcription-level exception is
B 260 (`unsure`): the accessible official copy marks A (one) while the
sheet has B (two); the note asks for the exact linked revision to be
confirmed.

AI tabs, positive verdicts only (grounded-correct + correct-paraphrase
+ refused-correctly): v2 25/30, v1 31/40. These are this sheet's
verdicts on the recorded answers; they do not replace the automatic
scores (v2 auto 18/30 in the sheet's fixed label; v1 auto 37/40) or
Sumit's earlier single-rater results (v2 human 28/30, v1 human 40/40),
and must not be blended with them. Non-positive rows: v2 ne-bank-5 and
ne-cite-2 (partial), ne-sign-2, cite-3, ne-cite-1
(refused-answerable); v1 bank-6, bank-8, bank-9, bank-11, bank-12,
sign-6, platform-2, platform-5 (partial), platform-4
(refused-answerable).

## Corrections applied locally (31 Dec 2026, not pushed)

- Translations: 22 of 23 reviewer corrections applied to
  `backend/lang/ne.json`. Skipped: "GitHub repository" stays in
  English per Sumit's earlier decision.
- Answer keys: no key changed — every disputed key matches the DoTM
  PDF, so the official answer is kept for exam fidelity. Reviewer
  notes teaching the correct real-world point were added to the
  explanations of the 13 disputed questions (A/K 269, 286, 311, 321,
  361, 371, 391; B 238, 260, 296, 331, 386, 391) in
  `RealContentSeeder` (VERSION 23). B 260's key still needs
  confirmation against the exact DoTM revision.
- Wording: hyphen-space extraction typos ("two- wheeler",
  "well- conditioned") are now cleaned at seed time. Other
  "unclear" wording is official DoTM text and is kept as-is.
- AI tabs: verdicts recorded above only; no code change (fresh real
  V2/V3 runs were done separately on 31 Dec 2026).
