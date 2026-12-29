> **Folder layout:** Run Laravel commands from `backend/`; application-relative paths below refer to that folder.

# Content readiness and system health

The main Dashboard has two new panels. **Content Readiness** links to `/admin/content-readiness`, where admins can filter draft questions and open their editor.

Readiness checks cover:

- Duplicate or invalid options: empty options, an invalid answer letter, options that repeat after ignoring case/punctuation/markers, and extraction bleed such as "Turn left (D) None of the above". A combined option such as "Both (A) and (B)" is a legitimate official-pool convention and is not flagged.
- Incomplete answer data: empty wording/options, an invalid answer letter, or duplicate options.
- Answers without an explicit verification record. Verification progress is also grouped by category and by source (official rows split by licence category), counting a row as verified only while its review hash still matches its current wording, options and diagram.
- Missing required sign/diagram images: the question points at "this traffic sign", names a sign only by code, or was imported flagged as diagram-dependent, so it cannot be answered without the image.
- Optional sign illustration missing: a Road Signs question that describes the sign in words and is answerable as text. An illustration would help, but its absence is not a defect.
- Missing explanations. Explanations remain recommended, not a new publishing requirement.

Every queue covers Draft and Published questions, split by status; a Published count is already visible to learners. Archived and soft-deleted questions are excluded. Counts overlap.

Publishing is guarded on every path (admin question form, spreadsheet import, approval workflow, seeder, and restoring from trash): a question with duplicate/invalid options or a missing required diagram cannot be published, while saving it as a Draft stays allowed so it can be fixed. An optional illustration never blocks publishing.

**Verify Answer** requires confirmation and the exact question snapshot shown to the admin. A concurrent wording, option, answer, or image change blocks the stale submission. Changes to those fields, or adding/removing/updating question images through the media library, clear verification. Explanation-only edits retain it. The authenticated admin and verification time are recorded and audited. New PDF imports carry verification because their existing import form requires an explicit answer check. Existing drafts are not retroactively assumed to be verified.

**System Health** reports:

- PDF-worker heartbeat: the dedicated worker records its presence at most every 30 seconds. A heartbeat within 180 seconds is recent; older retained heartbeats are stale. No recorded heartbeat means availability is unknown, not necessarily that a worker is down. Heartbeats expire from cache after 10 minutes. Restart older workers to load the new tracking code.
- Queue backlog, failed extraction runs, and active runs with no recorded progress for five minutes. A long wait is an attention signal, not proof of a dead worker.
- Whether private storage (or its parent before creation) is writable; free/total space on its volume; tracked source-download bytes. Download totals exclude previews, OCR packages/models and logs, and do not constitute a full filesystem usage scan.
- The latest successful or failed discovery request for each configured official source. **Check Source** and `content:fetch-official` record results. A PDF download and the read-only preview command are separate operations. Previous check history is not fabricated; sources start as Never checked. Errors are logged on the server; the dashboard exposes no exception text.

Dashboard requests read local data only and perform no external source checks, OCR or recursive filesystem scans. Values refresh when the dashboard is reloaded. Additional indexes support readiness and stale-run queries.

To refresh workers after this change, use `php artisan queue:restart`, then start the dedicated worker as documented in [admin workflow optimizations](admin-workflow-optimizations.md).

Diagram classification counts, ambiguous rows, the live-row check after deploy, and the A/K415 decision options are recorded in [diagram classification and A/K415](diagram-classification-and-ak415.md). Seeded expectation (local audit, Dec 28, 2026): required-diagram rows 200/200 attached (0 missing), 16 optional rows with no illustration; the 12 live-only rows are unverified until this readiness check runs against the live bank — no live result is recorded here.
