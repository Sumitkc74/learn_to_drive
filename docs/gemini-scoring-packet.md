# Gemini scoring packet — the 36/40 run, its 4 failures, rescore rubric

Prepared 25 Dec 2026 (Slice C). Method and run instructions:
[chat-evaluation.md](chat-evaluation.md). Sheet to fill in:
[gemini-rescore-sheet.csv](gemini-rescore-sheet.csv) (rebuild with
`php scripts/build-gemini-rescore-sheet.php`).

## The recorded result

Live Admin Chat Evaluation, real Gemini, model
`gemini-3.5-flash-lite`: **36/40 grounded-correct (90%)**, refusals
8/8, 4 hallucination flags, finished 26 Dec 2026 06:40 Nepal time.
Previous recorded run: 33/40 (82.5%), refusals 6/8. The improvement
is +3 prompts and both refusal misses fixed; with n=40, one prompt
is 2.5 points, so quote the count (36/40), not just the percent,
and do not claim a trend from two runs.

## The 4 failures — what is known, what is not

| ID | Prompt | Scorer looked for | Possible causes (unranked) |
| --- | --- | --- | --- |
| bank-6 | What should you do before overtaking? | `mirror` | Answer omitted mirrors; or refused; or answered about a different manoeuvre |
| bank-16 | When can you use a mobile phone while driving? | `park` | Said "never" without "park(ed)"; or gave a hands-free answer the bank does not support |
| platform-2 | How long is the mock exam? | `30` | Spelled "thirty minutes"; or wrong duration; or refused |
| platform-4 | Is Premium a one-time payment? | `one-time` | Wrote "one time" (no hyphen); or "lifetime" only; or wrong pricing claim |

**The raw answers are not in this repository.** They live in the
Admin Chat Evaluation report on the deployed site (private
learning-content disk). Until someone pastes those 4 answers into
the rescore sheet, nobody can honestly say whether these are model
errors or scorer misses — and the table above shows at least two
(platform-2, platform-4) have plausible correct-paraphrase
explanations, because the scorer is a substring match
(`ChatEvaluator::score()`: pass = expected keyword present, not a
refusal; "hallucination flag" simply means the keyword was absent,
not that a human judged the answer false).

That cuts both ways: some of the 36 passes may be shallow answers
that happen to contain the keyword. 36/40 is a keyword-smoke
headline, not a human-graded accuracy. Say so wherever it is quoted.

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

Human headline = (`grounded-correct` + `correct-paraphrase`) / 40,
reported next to, never instead of, the automatic 36/40, with the
scorer-miss count named: e.g. "36/40 automatic; human rescore
38/40 with 2 scorer misses (platform-2, platform-4)". Only the
person who pasted the answers can produce that sentence.

Priority order if time is short: the 4 failures first (they decide
whether 90% understates the model), then a spot-check of 8 passes
(2 per type) for shallow-keyword passes.

## Status: human-blocked in part

Done here: failure inventory, cause hypotheses, rubric, sheet.
Blocked on a human with Admin access: pasting the 4 raw answers and
rescoring. No new Gemini run was made for this packet (quota), and
the v2 set (30 prompts: Nepali, citations, injection) still has no
real-model result — do not blend v1 and v2 numbers.
