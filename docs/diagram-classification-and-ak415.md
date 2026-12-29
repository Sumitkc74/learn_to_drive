# Diagram classification audit and the A/K415 decision

Local audit, 28 Dec 2026. No content was invented, no diagram was
created, and A/K415 was not changed or published. This doc is the
record to check the live bank against after the next deploy.

**Recorded state (Dec 28, 2026):** seeded required-diagram rows
**200/200 attached (0 missing)**; **16 optional** rows with no
illustration (not a defect); **12 live-only rows unverified** —
they are not in the seed data and no live check of them is claimed
in this doc. Live verification still needs the post-deploy
readiness check below.

## How classification works

One classifier decides whether a question needs a diagram:
`Question::textRequiresImage()` (`backend/app/Models/Question.php:107`).
A question is **required**-diagram when its text points at a visual
("this traffic sign", "the sign below", "shown in the image",
"what is pictured?") or names a sign only by code ("traffic sign
A1", "sign A-1", "ट्राफिक चिन्ह A1"), or when it came from a PDF
import flagged `needs_diagram`
(`ContentReadiness::requiresDiagram()`,
`backend/app/Services/ContentReadiness.php:123`). It is **optional**
when it is a sign-category question described in words
(`imageRequirement()`, same file:142) and **none** otherwise.
Publishing, the readiness queues, `questions:validate`, and
practice-serving (`scopeServableInPractice()`, `Question.php:143`)
all judge by this one classifier.

Gaps found and fixed in this audit (seeded counts unchanged):

- Wording the old regex missed is now required: "the sign below",
  "these signs", "in the image" (only picture/figure/diagram were
  covered), "what is pictured?", "the following picture", plurals,
  double-space/hyphen variants ("this  traffic-sign"), bare sign
  codes ("sign A-1"), and Nepali "माथिको चित्र", "तल देखाइएको चिन्ह",
  "चित्रमा के छ?".
- Practice-serving used a hand-copied SQL `LIKE` phrase list that
  had drifted from the regex (it missed "following picture",
  "माथिको चित्र", codes past D, and every spacing variant), so a
  legacy Published row could be unpublishable yet still served. It
  now scans id+question through the exact classifier, like
  readiness and validation already did.
- Optional-category matching now tolerates legacy spellings
  (" road signs ", "Road Sign", "Traffic Signs"). The official
  pools' "Traffic Signals" subject still does not count as
  optional: most of its non-diagram rows are general signal theory.
- False-positive guards pinned by tests: "a sign showing a
  pedestrian…" (described in words), "which of the following
  actions…", "documents shown to traffic police", "figure-eight",
  "safe following distance", and the Nepali "देखाउने चिन्ह"
  equivalents all stay optional/none.

Known limits, deliberately not changed:

- A deictic question that also describes the sign in words ("this
  sign: a red octagon…") still counts as required. That is the
  safe direction: it holds as Draft until a diagram is attached or
  the wording is edited.
- The PDF/OCR import warning is broad (any "sign/figure/picture/
  shown/signal" or Nepali equivalent), so an imported text-described
  sign question is flagged `needs_diagram` and counts as required
  until a diagram is attached; there is no clear-the-flag path.
  That is conservative for imports whose diagram was not extracted,
  but an admin who rewrites the wording to describe the sign will
  still be blocked. Flagged here, not silently relaxed.
- Options are not classified: a question whose *options* point at a
  visual ("the sign on the left") with plain question text is not
  detected. No seeded row does this.

## Seeded bank counts (exact)

Seeded by `RealContentSeeder`: 1,118 questions = 1,000 official
DoTM rows + 118 authored (44 EN + 44 NE + 15 EN sign + 15 NE sign).
1,116 Published, 2 Draft (A/K415 and the duplicate B336).

| Class | Total | Published | Draft | Diagram attached | Missing |
| --- | ---: | ---: | ---: | ---: | ---: |
| Required | 200 | 200 | 0 | 200 | **0** |
| Optional (illustration only) | 16 | 16 | 0 | 0 | 16 (not a defect) |
| None | 902 | 900 | 2 | 0 | — |

Required 200 = 170 official (A/K 416–500 and B 416–500, every one
worded "What does this traffic sign indicate?", each matched in
`official-sign-images.json` to an existing SVG; 97 distinct files,
25 entries custom illustrative) + 30 authored sign-code questions
(15 EN "traffic sign A1…" + 15 NE "ट्राफिक चिन्ह A1…", each with its
SVG). No required diagram is missing in the seeded bank, and no
image-map entry points at a non-required row.

### The 16 optional rows (ambiguous-looking, correctly optional)

Authored, no source number; match live rows by exact text. Each
describes the sign in words, so it is answerable as text:

EN (`questions()` 11–18): red-bordered triangular road sign;
red-bordered circular road sign; blue circular road sign; red
octagonal STOP sign; upside-down triangular sign (point at the
bottom, red border); sign showing a pedestrian on a striped
crossing; blue square sign with a white letter P; sign showing a
horn with a red line through it.
NE (`nepaliQuestions()` 11–18): the same eight in Nepali
(रातो किनारा भएको त्रिकोणाकार…, रातो किनारा भएको गोलाकार…,
नीलो गोलाकार…, रातो अष्टभुजाकार STOP…, उल्टो त्रिकोणाकार…,
धर्से भएको क्रसिङमा…देखाउने चिन्ह, सेतो P अक्षर भएको नीलो
वर्गाकार…, रातो रेखाले काटिएको हर्न देखाउने चिन्ह).

### Official "Traffic Signals" rows classified none

50 official rows (25 per licence) are Traffic Signals but not
diagram questions; they classify as **none**, not optional. The 22
that mention signs/boards/markings and could look ambiguous are all
answerable in words: A/K396, 397, 398 (triangular / rectangular /
circular sign shape), A/K399, 400 (road markings), A/K407–411
(following signs, lane markings, sign types/locations), A/K413
(why signs are placed), A/K415 (direction boards; Draft for its
duplicate options, not for a diagram), and B396–401, B407, B409,
B411, B413 (the B equivalents, plus zebra-crossing marking colour
and highway direction-board colour). The remaining 28 are signal
theory with no sign reference.

## Checking the 12 live-only rows after deploy

The 12 live rows that are not in the seed data cannot be classified
from the repo; they classify automatically once this code deploys.
To verify them, after deploy:

1. Open `/admin/content-readiness` and read the two image queues:
   "Missing required sign/diagram images" (split Draft/Published)
   and "Optional sign illustration missing". Seeded expectation:
   required 0/0, optional 16 Published. Anything above that is a
   live-only row (or a seeded row whose diagram file was lost).
2. For each extra required row, attach its diagram or keep it
   Draft; a Published required row without a diagram is already
   excluded from practice by `scopeServableInPractice()`, but it
   should not stay Published.
3. Run `php artisan questions:validate --limit=0` on the server:
   every `[missing_image]` line names the row id, status and text.
4. Sanity-check the 12 by wording against the classifier rules
   above, especially any "sign below / in the image / pictured"
   phrasing, which the old code would have missed.

Until that check runs, the live classification of those 12 rows is
unverified; nothing in the repo can settle it.

## A/K415: evidence and decision options

The row: Category A/K #415, Traffic Signals, "What color are the
boards placed to indicate direction?", options Green / Red / Red /
Black, key **D (Black)** (`official-pools.json:5384`, physical PDF
page 49, printed page 46). It seeds as Draft and is never served.

What the repo evidence establishes:

- The duplicate is in the official PDF itself, not an extraction
  error: the full-pool re-check against the DoTM 2082-83 English
  PDFs on 2026-12-25 found Green/Red/Red/Black in the source
  (`RealContentSeeder.php:62`, `ChecklistVerificationTest.php:39`).
- The key D/Black is the PDF's tick: the answer-key packet records
  the correction from the originally extracted A/Green to D/Black
  against that PDF, reviewed agree (`answer-key-review-packet.csv`
  line 88). The educational-validation sheet likewise rates the row
  agree/ok as written, labelled ANOMALY
  (`educational-validation-questions.csv` line 102,
  `educational-validation-packet.md:51`).
- No errata or corrected edition is recorded anywhere in the repo.
- The nearest relative, B411 "What color are the boards used for
  direction signs on highways?" (`official-pools.json:11836`), has
  options Green / Red / Yellow / Black keyed **A (Green)**. It is a
  different question with a different key, so it does not supply a
  source-supported fourth option for A/K415; borrowing its Yellow
  would pair B411's option set with A/K415's Black key, a
  combination no source states.

So the repo evidence does **not** resolve the duplicate; it proves
the defect is the source's. Options:

1. **Keep Draft (recommended).** Pros: the bank stays faithful to
   the official pool; no invented content; the publishing safeguard
   already holds it and tests pin exactly this one duplicate. Cons:
   A/K learners see 499 of 500 official questions; the readiness
   queue permanently shows 1 draft option defect.
2. **Correct per official errata, if one appears.** Pros: faithful
   and publishable. Cons: no errata exists in the repo today; needs
   a new DoTM edition/notice to cite, then a seeder VERSION bump
   and test updates. This is the only correction path that keeps
   the "official pool" claim exact.
3. **Replace one Red with a non-official option (e.g. Yellow) and
   publish as an editorial correction.** Pros: 500/500 served; the
   item becomes answerable. Cons: invents an option the source
   never stated; the row would no longer be the official question
   while still carrying its source number; B411's Yellow is not
   evidence for this row (different wording, different key); every
   doc/test that says "inventing a fourth option would falsify the
   official question" must be rewritten, and the deviation labelled
   wherever the pool is described as official.
4. **Retire the row** (Archive/delete, keep it out of the seed).
   Pros: readiness queue goes clean. Cons: loses the audit trail
   that the official pool contains this defect; a future re-seed or
   pool refresh would silently reintroduce it unless the hold is
   kept in code anyway — at which point keeping the Draft (option
   1) is strictly more informative.

Recommendation: option 1 now; revisit only if DoTM publishes a
corrected edition (option 2). Do not do option 3 without an
explicit decision to label the row as editorially corrected
everywhere the pool is called official.

## Decision recorded — 28 Dec 2026: keep Draft

Decision: **A/K415 stays Draft** (option 1). No option is invented,
the row is not published, and the readiness queue keeps showing the
1 draft duplicate-option defect on purpose — it is the audit trail
that the official pool itself contains the defect.

Revisit only if DoTM publishes a corrected edition or errata
(option 2); then cite it, bump the seeder VERSION, and update the
tests that pin this duplicate. An editorial replacement (option 3)
needs a separate explicit decision and labelling wherever the pool
is called official; it has not been taken.
