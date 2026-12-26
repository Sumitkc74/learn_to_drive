# Changelog

Major changes to Learn to Drive, newest first. This changelog was
started in December 2026; earlier entries are summarised from the
repository history and dated documentation, so only changes with a
recorded date are listed. The public version of this page is at
`/learn/changelog` on the live site.

## Unreleased (built locally Dec 25, 2026, not yet live)

- School trust labels: Partner vs Listed school, details-checked
  freshness with next re-check date, source links, and demo
  instructor/vehicle/price labels in practice mode; school owners
  can claim a listed school for admin review.
- Limitations page added ([limitations.md](limitations.md)).

## December 24, 2026

- Question corrections: the full DoTM question-bank review is
  complete, with 1,116 published questions. The 17 previously
  malformed questions were repaired from the DoTM bank or replaced,
  and malformed extractions are held as Draft instead of publishing.
- Demo isolation: one click creates an isolated demo account per
  reviewer (fresh user every click, never shared), so reviewers
  cannot see or affect each other or real users. The demo admin is
  read-only, demo accounts cannot make real payments, demo data
  never counts as real users or revenue, and demo accounts are
  pruned after 7 days.
- Lighthouse mobile scores recorded for the schools page
  (99 / 100 / 96 / 100) and the demo page (100 in each category);
  methodology in [quality.md](quality.md).

## December 23, 2026

- Downloadable offline learning pack: published questions, traffic
  signs and notices in one file that works without internet, with
  sign diagrams embedded so sign questions stay answerable offline.
  Public content only — no personal data in the pack.
- Test coverage measured in CI: 89.34% of lines
  (8,628 / 9,658), 71.44% of methods, 43.08% of classes.

## December 7, 2026

- Frozen 40-prompt evaluation set for the AI study chat added
  (question-bank, traffic-sign, platform-fact and refusal prompts),
  with a deterministic stub run in CI. See
  [chat-evaluation.md](chat-evaluation.md).

## December 2026

- School directory performance work on the live demo: schools page
  server response ~4.6s → 0.57–0.88s and school detail page
  45.9s → 0.51–0.92s (repeated `curl` measurements, warm cache,
  guest pages; method and dataset size in [quality.md](quality.md)).
- Demo hosting on Northflank (always-on container, auto-deploys on
  push) with Aiven PostgreSQL and Cloudflare R2 for media and
  backups, replacing the earlier Render free-tier setup.

## November 1, 2026

- Mobile package renamed to `learn_to_drive` with bundle identifier
  `com.sumitkc74.learn_to_drive`; Composer and npm dependencies
  updated for Dependabot alerts.
- First free demo deployment setup: Docker image, Render Blueprint
  and Aiven database guide, including migration fixes for Aiven.

## October 30, 2026

- Backend and mobile feature update; Pillow upgraded to >=13.0.0.
