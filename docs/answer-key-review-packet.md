# Answer-key correction review packet (210 keys)

Generated 2026-12-25 by `php scripts/build-answer-key-review-packet.php`.
The sheet to fill in is
[answer-key-review-packet.csv](answer-key-review-packet.csv)
(210 rows: A/K 138, B 72).

## What changed and why

On Dec 25, 2026 all 1,000 official DoTM 2082-83 pool rows (500
Category A/K + 500 Category B) were re-checked against the official
English PDFs. Extraction had shifted answer keys in ranges, so
**210 answer keys were corrected** (A/K 138, B 72), alongside 43 repaired
questions and 36 repaired options (RealContentSeeder v21, commit
`dd25357`). This packet lists every row whose key changed: question,
options A-D, old key and answer text, new key and answer text, whether
the question/options text also changed in the same pass
(14 of the 210 rows), and the source PDF for its category.

Old keys are read from git history at `dd25357^` (the pool before the
correction); new keys are the current
`backend/database/seeders/data/official-pools.json`. Nothing in this
packet is a new judgement about the answers: it is a diff, prepared so
a second person can check the correction against the PDFs.

## Sources

- Category A/K: DoTM 2082-83 English PDF,
  <https://giwmscdnone.gov.np/media/files/Category%20AK%202082-83%20English%20(1)_jfsw4vq.pdf>
  (landing page
  <https://www.dotm.gov.np/content/112/written-test-questions-2082-83-for--ak--class/>)
- Category B: DoTM 2082-83 English PDF,
  <https://giwmscdnone.gov.np/media/files/Category%20B%202082-83%20English%20(1)_4bgzjog.pdf>
  (landing page
  <https://www.dotm.gov.np/content/111/-b--written-examination-questions-for-class-2082-83/>)

## Review status: independent review blocked

**No independent human review of these 210 corrections has been
done.** The correction was made and checked by the same person/process
(script extraction of the PDF tick column, spot-checked in
`OfficialPoolsTest`), so it is single-reviewer evidence. An independent
reviewer is not currently available; that is the blocker, not the
packet. Until a second person works through the CSV against the PDFs,
do not describe the corrected keys as independently verified.

## How to review

1. Open the CSV in a spreadsheet and the matching category PDF.
2. For each row, find the question number in the PDF and check the
   ticked option against `new_key` / `new_answer_text`. Rows with
   `question_or_options_also_changed = yes` need the wording checked
   too, not only the key.
3. Fill `reviewer_verdict` with `agree`, `disagree`, or `unsure`, and
   put the PDF page or any doubt in `reviewer_notes`.
4. Report the counts (agree / disagree / unsure) and every disagree
   row; a disagree means the seeded key and the PDF tick differ and
   the pool must be fixed, not the packet edited to match.

Re-running the generator overwrites both packet files, so keep a copy
of the filled-in CSV under a new name before regenerating.
