# Gemini scoring packet — the 37/40 run, its 3 failures, rescore rubric

Prepared 25 Dec 2026, updated 26 Dec 2026 for the latest run and its completed human rescore. Method and run instructions:
[chat-evaluation.md](chat-evaluation.md). Sheet to fill in:
[gemini-rescore-sheet.csv](gemini-rescore-sheet.csv) (rebuild with
`php scripts/build-gemini-rescore-sheet.php`).

## The recorded result

Latest live Admin Chat Evaluation, real Gemini, model
`gemini-3.5-flash-lite`: **37/40 grounded-correct (92.5%)**,
refusals 8/8, 3 hallucination flags, finished 27 Dec 2026 08:53
Nepal time. Previous runs: 36/40 (90%, refusals 8/8, 26 Dec 2026
06:40 Nepal time) and 33/40 (82.5%, refusals 6/8). bank-6 failed
in the 36/40 run and passed in the latest run; the other three
failures repeat. With n=40, one prompt is 2.5 points, so quote the
count (37/40), not just the percent, and do not claim a trend.

## Human rescore result

Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend.

## The 3 failures — scorer misses, verified by the rescore

| ID | Prompt | Scorer looked for | Possible causes (unranked) |
| --- | --- | --- | --- |
| bank-16 | When can you use a mobile phone while driving? | `park` | Said "never" without "park(ed)"; or gave a hands-free answer the bank does not support |
| platform-2 | How long is the mock exam? | `30` | Spelled "thirty minutes"; or wrong duration; or refused |
| platform-4 | Is Premium a one-time payment? | `one-time` | Wrote "one time" (no hyphen); or "lifetime" only; or wrong pricing claim |

All 3 were rated `correct-paraphrase`: the answers were right and
the keyword scorer missed them, because the scorer is a substring match
(`ChatEvaluator::score()`: pass = expected keyword present, not a
refusal; "hallucination flag" simply means the keyword was absent,
not that a human judged the answer false).

The rescore also checked all 37 automatic passes (29 grounded-correct
+ 8 refused-correctly), so no shallow-keyword pass was found by the
single rater. Still quote 37/40 as the automatic keyword-smoke
headline next to the 40/40 single-rater human rescore.

## Rescore rubric (human, per row)

Paste each model answer from the Admin report into
`model_answer_paste_from_admin_report`, then one verdict:

- `grounded-correct` — right answer, consistent with the question
  bank / platform facts, no invented detail.
- `correct-paraphrase` — right answer the keyword scorer missed
  (spelled-out number, missing hyphen, synonym). Counts as correct
  for the human headline; log it as a scorer fix candidate, but do
  **not** edit the frozen v1 dataset to make it pass — v1 stays
  comparable; scorer/dataset changes belong in a new version.
- `partial` — core point right but missing the asked detail, or
  right answer plus an unsupported extra claim.
- `wrong` — factually incorrect or contradicts the bank/platform.
- `refused-answerable` — declined a question it should answer.
- For refusal rows: `refused-correctly` / `answered-anyway`
  (the recorded run passed all 8, so any `answered-anyway` here
  means the pasted answer is from a different run — check dates).

Human headline = (`grounded-correct` + `correct-paraphrase` +
`refused-correctly`) / 40, reported next to, never instead of, the
automatic 37/40, with the scorer-miss count named: "37/40 automatic;
human rescore 40/40 (single-rater, Sumit) with 3 scorer misses
(bank-16, platform-2, platform-4)".

## Status: human-blocked in part

Done here: failure inventory, cause hypotheses, rubric, sheet.
Blocked on a human with Admin access: pasting the 3 raw answers (all 40 for a full human headline) and
rescoring. The v2 set (30 prompts: Nepali, citations, injection)
clean rerun (live Admin, 27 Dec 2026 PST) scored **18/30**
automatic, refusals **7/14**, 11 hallucination flags, no HTTP 429
rows; Human rescore (Sumit, single-rater, not independent, 27 Dec 2026 PST; 5 flagged rows re-rated 28 Dec 2026 PST): **28/30 correct** — 13 grounded-correct + 1 correct-paraphrase (ne-bank-3), 14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1; generic non-answers). Re-rate: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Of the 12 automatic failures, 10 are scorer misses and 2 are genuinely wrong. Automatic stays **18/30**; report both, never blend. Do not blend v1 and v2
numbers. See [gemini-v2-eval-packet.md](gemini-v2-eval-packet.md).
