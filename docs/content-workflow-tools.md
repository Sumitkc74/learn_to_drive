> **Folder layout:** Run Laravel commands from `backend/`; application-relative paths below refer to that folder.

# Content workflow tools

## Version history

Content history links appear beside creator information for questions, notices,
question banks, exam information, signs, vision tests, and tutorials. Text and
settings are captured on creation and changes; the first subsequent edit to a
legacy record also captures its previous state. History starts with this feature,
not retroactively. The comparison shows each saved field next to the current value.

Restore requires confirmation and an unchanged current-record hash. Questions and
notices restore as drafts. Question answer verification is cleared. Other content
types do not have a draft lifecycle, so restoring their text updates live content
after confirmation. Files are not versioned; current attachments remain unchanged.

## Bulk review and assignments

Review Operations lists pending learning resources, pending government imports,
and published notices. Select up to 25 rows for rejection, category assignment,
admin assignment, claiming/releasing review, or notice archiving. Supported actions
depend on the selected queue. Rejection needs a reason; every batch needs confirmation.
The batch is atomic: stale or conflicting items reject the whole operation.
There is no bulk publishing. Assignments prevent another admin approving/rejecting
or claiming the item; an admin can explicitly reassign it via Review Operations.

## Source management

Scraping Sources enables/pauses configured official sources and sets each daily time
in Asia/Kathmandu. Both scheduled and manual fetching respect pause state. Existing
imports remain untouched. Arbitrary new URLs still use the separate Website Import
workflow and are not automatically scheduled. Import History shows previous checks.

## Linked learner reports

Authenticated API clients can send:

    POST /api/content/{type}/{id}/report
    {"message":"Describe the problem"}

Types: question, traffic-sign, vision-test, question-bank, exam-information, notice,
tutorial. The server derives the subject, content reference, and user identity.
Questions must be published and notices must be visible to learners. Invalid/private
references are rejected. Requests are rate limited. Support tickets provide an Open
content link for admins. Existing POST /api/support also accepts these content types.

The learner frontend is outside this repository; its Report problem button must call
the above endpoint. The admin workflow and API are implemented here.

## Backups

See [Backup and restore](backup-restore.md) for coverage and the recovery procedure.

## Question approval workflow (Dec 26, 2026)

Questions carry a `review_state` on top of visibility status:
`draft -> in_review -> approved`, with `changes_requested` (note
required) back to `in_review`. Approval alone does not publish;
publishing through the workflow (`ContentApprovalWorkflow::publish`,
buttons on the question preview page) requires `approved`. Every
transition is recorded in `content_review_events` (actor, note,
timestamp) and shown at Admin → Questions → Preview → Review history.
A material edit to a Published question drops it to Draft and back to
`in_review`. Legacy paths that set Published directly (admin form,
seeder) mark the question `approved`, so a live question is never
labelled unreviewed; existing Published rows were backfilled to
`approved` by the migration.

Source references: questions have `source_document`, `source_page`,
and `source_url` (editable in the question form, shown on preview).
PDF-imported questions record the source document, physical PDF page,
and asset URL from the import candidate. Official DoTM pool questions record the collection document and
physical PDF page (4-58) from `official-source-pages.json`, extracted
from the official giwmscdnone.gov.np PDFs by
`scripts/extract-official-source-pages.py` (printed footer = physical - 3).

Near-duplicates: `php scripts/find-semantic-duplicates.php
--write-report` writes [semantic-duplicate-report.md](semantic-duplicate-report.md)
(TF-IDF cosine over question + options; lexical signal, human judges
each pair). Exact duplicates remain handled by `questions:validate`
and the seeder's Draft holds.

## Reported-question resolution

Resolving a Content report ticket now requires a structured
`resolution_type` (`fixed`, `not_a_problem`, `duplicate`,
`needs_source_check`); the resolver and time are stored, and
reopening clears them. For a reported question the admin can also
tick "unpublish and send back for review", which pulls it to Draft /
`changes_requested` and records the event in the review history.
