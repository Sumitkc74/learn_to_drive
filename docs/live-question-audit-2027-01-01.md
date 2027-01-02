# Live question audit — 1 Jan 2027 export reconciled

Admin questions export dated 1 Jan 2027 (1,178 rows) audited
against the seeded bank in code (1,118 rows) on 1 Jan 2027 PST,
read-only. Nothing live was changed or deleted. Reproduce with:

```bash
cd backend
php artisan questions:audit-bank --csv=<export.csv> --limit=100
```

The export carries no id, source, licence category or diagram, so
matching is by normalized content (question + option set + correct
answer text, option order ignored — the seeder shuffles options).
Source-keyed outdated detection needs the live database audit
(`questions:audit-bank` without `--csv`, run on the deployment).

## Counts

| Measure | Count |
| --- | --- |
| Live export rows | 1,178 (1,170 Published, 8 Draft) |
| Seeded bank (1,000 official DoTM + 118 authored) | 1,118 |
| Matched by content | 1,118 |
| Live-only (no seeded content) | **60, all Published** |
| Seeded missing live | 0 |
| Outdated (source-keyed drift) | 0 by content; unprovable from CSV alone |
| Duplicate-content groups | 32 (see below) |

So the live bank is exactly the seeded bank plus 60 published
rows. There are no older-version leftovers: every seeded row is
present with identical normalized content, and no live row shares
seeded wording with different options/key.

## The 60 live-only rows

30 topics × English + Nepali pairs, authored style with full
explanations, categories General 12, Road Signs 12, Traffic Rules
14, Road Safety 12, Vehicle Knowledge 10. They are not created by
`RealContentSeeder` at this revision — they were added to the live
database outside the seeder (admin/import or an unmerged seeder
batch). Until they are either added to the seeder or removed live
by an owner decision, a fresh install seeds 1,118 questions while
production serves 1,170 published, and these 60 have no source
record in code. They are the rows the live-only review sheet
covers; that sheet was sent for review and is unanswered, so their
keys/wording are not independently verified yet.

## Why an earlier diff flagged 69, not 60

The review sheet was built by matching live question text against
texts found in the two review-sheet workbooks, not against the
full seeded bank. 9 seeded questions whose text appears in neither
workbook were therefore false positives: 69 flagged = 60 true
live-only + 9 seeded. The 9 (all Published): T-junction approach,
right-hand control on a two-wheeler, foot brake wheel (petrol
motorcycle), inter-province vehicle inspection authority, reserved
seats for senior citizens, well-conditioned vehicle smoke colour,
lane change on a one-way road, figure-eight marks (Category B
practical), RFID sticker placement. `questions:audit-bank --csv`
now compares against the full seeded manifest so this cannot
recur.

## Drafts and duplicates

- All 8 live Drafts are seeded official rows: A/K 415 (duplicate
  options, held by design), one copy of the duplicated B 79/B 336
  pair (held by design), and A/K 349, B 137, B 190, B 192, B 195,
  B 213. The last six are not held by the current seeder logic, so
  their Draft status is live-side drift (admin hold or an older
  seeder rule); the CSV cannot say which. They stay Draft until an
  admin decides — the audit changes nothing.
- The 32 duplicate-content groups are 31 A/K-vs-B sign questions
  with identical text/options distinguished only by their diagram
  (invisible in the CSV) plus the B 79/B 336 duplicate pair. The
  seeded bank has the same 32 groups, so these are not live-only
  duplication.
