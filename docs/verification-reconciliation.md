# Answer verification — reconciliation with manual reviews

Prepared 28 Dec 2026 PST. Two different things have both been called
"reviewed", and they must not be merged into one number:

1. **Formal in-app verification** — per question, in Admin → Content
   Readiness. Recorded state: **0/1178** questions formally verified
   (bank-wide count as recorded Dec 2026; the live denominator is
   whatever the readiness page shows).
2. **Developer-reviewed samples** — offline packet reviews by Sumit
   (single-rater, not independent). These are real reviews of samples,
   but they did not set the in-app verified flag on any question.

## How formal verification is stored and displayed

- Storage: `questions.answer_verified_at`, `answer_verified_by`, and
  `answer_review_hash` (migration
  `2026_09_11_000004_add_readiness_and_health_tracking`).
- It is set only by an admin action that confirms "I checked the
  wording, four options and correct answer against the source"
  (Content Readiness verify, or the PDF-import approval path), which
  records the acting admin and a hash of the current wording, options,
  correct answer and diagram (`ContentReadiness::answerHash`).
- Editing the wording/options/correct answer or changing the diagram
  clears the flag, so verification always refers to the exact current
  content. A row counts as verified in the progress tables only while
  its stored hash still matches.
- Display: Admin → Content Readiness shows verified/unverified
  progress by category and source, a per-question "Answer verified" /
  "Answer not verified" badge, and the verification queue. The
  dashboard splits published verified vs published unverified.
  Publication is not verification: a question can be published and
  unverified, or verified and Draft.

## Mapping: manual reviews vs formal verification

| Manual review | Packet | Scope and result | Row identity in packet | Formally verified? |
| --- | --- | --- | --- | --- |
| Corrected answer keys | [answer-key-review-packet.md](answer-key-review-packet.md) | 210 corrected keys (A/K 138, B 72), **210/210 agree**, Sumit single-rater, 26 Dec 2026 PST | Licence category + pool number | No — no `answer_verified_at` set |
| Educational validation, questions | [educational-validation-packet.md](educational-validation-packet.md) | 101 sampled questions, **101/101 agree/ok** (key + wording), Sumit single-rater, 27 Dec 2026 PST | Licence category + pool number | No — no `answer_verified_at` set |
| Educational validation, translations | [educational-validation-packet.md](educational-validation-packet.md) | 60 UI/content strings, **56/60 ok, 4/60 awkward**, Sumit single-rater, 27 Dec 2026 PST | String key/text, not questions | Not applicable — these are not question rows |

## Why the samples are not bulk-marked verified

- The packets identify rows by licence category + official pool
  number, not by database question id. Questions do carry
  `licence_category` and `source_number`, so a match is conceivable,
  but it has not been proven row-by-row against the live bank
  (duplicates, authored rows, and wording drift since the packet was
  generated would all need checking, and the review hash must match
  the current wording/options/diagram).
- The reviews are single-rater by the developer, not independent.
  Marking them "verified" in-app would present them as the formal
  per-question check and hide that distinction.
- The translation sample is not question content at all.

So the honest state is: developer-reviewed samples exist and are
recorded; formal verification is still 0/1178 until questions are
verified one by one (or by a future proven import) in Content
Readiness. The readiness page now shows both side by side under
separate headings — "Answer verification progress" (formal, live
counts) and "Developer-reviewed samples (not formal verification)"
(the recorded samples above, from
`ContentReadiness::DEVELOPER_REVIEWED_SAMPLES`) — so neither number
can be mistaken for the other. Viewing that panel marks nothing
verified.

## How to close the gap

1. Work the Content Readiness verification queue (published
   unverified first — learners see those now), checking each question
   against its source and using Verify Answer. The packet samples are
   a sensible order to start from, but each row still gets its own
   in-app confirmation against current content.
2. Or, as a separate deliberate step: prove a packet-to-database match
   (category + source number + wording/options/key identical to the
   packet row) and record those rows under a distinct
   "developer-reviewed" status — never by writing
   `answer_verified_at`, which means the formal check.
3. Independent verification still needs a second reviewer; that is
   blocked (no second reviewer available), for the samples and for
   formal verification alike.

## Bank size: seeded 1,118 vs live 1,178

These are different denominators, not a contradiction:

- **Seeded bank (code):** `RealContentSeeder` creates **1,118**
  questions = 1,000 official DoTM rows + 118 authored (44 EN + 44 NE
  + 15 EN sign + 15 NE sign); **1,116 Published, 2 Draft**
  (A/K415, duplicate B336). This is the number README/quality quote
  as "seeded published questions".
- **Live bank (production DB, recorded Dec 2026):** **1,178**
  questions = **1,170 Published, 8 Draft**. This is the readiness /
  formal-verification denominator (0/1178).
- **Difference: 60 live-only rows** (54 Published + 6 Draft beyond
  the seeded split). They are not created by the current seeder;
  they accumulated in the live database (earlier seeder wordings
  whose text later changed, and/or admin/PDF imports — question
  rows are keyed by wording, so a wording change seeds a new row
  and the old row stays). Their exact composition is only provable
  from the live DB (Admin → Content Readiness groups verification
  by source; rows without `source = dotm-2082-83` and not matching
  the 118 authored texts are the live-only set). Until that audit
  is run, do not quote 1,170 as the seeded count or 1,116 as the
  live published count.
