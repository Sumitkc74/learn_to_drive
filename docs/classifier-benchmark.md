# Practice diagram-classifier benchmark

Measured locally on 28 December 2026 (PST) on the development VM
(shared/noisy — treat as order-of-magnitude, not a latency guarantee).

## What is scanned, and where

Practice-serving must never serve a question whose text points at a
diagram that is not attached. `Question::scopeServableInPractice()`
(`backend/app/Models/Question.php`) therefore scans `id + question`
for **every** question row and runs the single classifier,
`Question::textRequiresImage()`, over each text, on every practice
query. The seeded bank is 1,118 questions (1,116 Published), so the
scan is ~1.1k regex classifications per practice request, plus one
`SELECT id, question` cursor query and a media `EXISTS` check in SQL.
Readiness and `questions:validate` scan the same way, but those are
admin/CLI paths, not learner traffic.

## Method

`scripts/benchmark-diagram-classifier.php` (no Laravel boot, no
database): loads the real classifier through the Composer autoloader
and runs it over the 1,000 real official-pool question texts
(`backend/database/seeders/data/official-pools.json`), cycled to the
target size. Per size: 3 warmup scans, then 30 timed full scans
(`hrtime`). This measures the CPU/regex part only; the database
cursor query and media check are excluded, so the full request cost
is higher than these numbers.

```powershell
php scripts/benchmark-diagram-classifier.php
```

## Results (PHP 8.3.24, development VM, 28 Dec 2026)

Two runs; the VM is shared, so medians moved between runs while the
minimums were stable. The minimum is the closest figure to the
classifier's own cost; the median includes neighbour noise.

| Rows scanned | Required-diagram rows | Median full scan | Min full scan |
| ---: | ---: | ---: | ---: |
| 1,118 (seeded bank) | 170 | 8.2–8.8 ms | 4.2–4.3 ms |
| 1,200 | 170 | 5.3–5.5 ms | 4.4–4.5 ms |
| 5,000 | 850 | 71.6 ms | 18.1 ms |
| 10,000 | 1,700 | 115.0 ms | 49.2 ms |

Per question that is roughly 4 µs at seeded size (min basis),
growing linearly with bank size, as expected for a full scan.

## Recommendation

No change needed at the current bank size: ~4–9 ms of regex work per
practice query is small next to the measured practice-page cost
(see [quality.md](quality.md), local probe median ~282 ms, itself
noisy). Persisting the classification (a `requires_diagram` boolean
column maintained on question save/import, backfilled once, then
indexed) becomes worthwhile when either:

- the bank grows past roughly **5,000 questions** (scan ≈ 18 ms min /
  ~70 ms noisy median and rising linearly, on every practice query), or
- practice traffic makes the repeated full-table `id + question`
  read itself show up in query logs.

Until then the scan is the safer design: one classifier, judged at
read time, can never drift from a stored flag. If the column is
added later, keep `textRequiresImage()` as the single source that
writes it, and re-run this benchmark plus the diagram audit
([diagram-classification-and-ak415.md](diagram-classification-and-ak415.md))
before trusting the stored values.
