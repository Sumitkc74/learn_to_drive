# AI regression evaluation

How to tell whether a chat change made the assistant better or worse,
without inventing numbers.

## Sets

- **v1** (`backend/database/data/chat-evaluation.json`): 40 English
  prompts, frozen 2026-12-07. The headline set.
- **v2** (`backend/database/data/chat-evaluation-v2.json`): 30 prompts,
  frozen 2026-12-26 — Nepali, citation expectations, and
  prompt-injection attempts. Quote v1 and v2 separately.

Both are keyword-scored smoke metrics, not human grading. Independent
human review of answer keys/eval quality is blocked (no second
reviewer), so treat pass rates as regression signals, not proof of
correctness.

## Run and compare

```powershell
cd backend
# Baseline (stub in CI; --real where the Gemini key lives)
php artisan chat:evaluate --dataset=v2
# Later, compare against the saved baseline report
php artisan chat:evaluate --dataset=v2 --baseline=path\to\report-v2.json --max-drop=0
```

`--baseline` must be the same dataset version and same mode (stub vs
real-gemini); mixing them is refused because they do not measure the
same thing. The command prints baseline → current percent, the delta
in percentage points, and which prompt ids regressed/improved, and
exits nonzero when the drop exceeds `--max-drop`. The comparison is
also stored in the new report under `regression`.

Each report row carries latency, token counts (null when unreported),
attempts, citation presence/count, and estimated cost (null unless
`GEMINI_CHAT_INPUT_PRICE_PER_1M` and `GEMINI_CHAT_OUTPUT_PRICE_PER_1M`
are set — prices are configuration, never hardcoded guesses).

## Quoting results

Only quote a `--real` run, with model and date, per dataset:
"v1 40-prompt frozen evaluation, X/40 grounded-correct (Gemini
<model>, <date>); v2 30-prompt EN/NE + injection set, Y/30".
Recorded so far: v1 **37/40** (live Admin Chat Evaluation,
`gemini-3.5-flash-lite`, finished 27 Dec 2026 08:53 Nepal time;
previous runs 36/40, 33/40;
keyword-smoke headline; Human rescore (Sumit, single-rater, not independent, 26 Dec 2026 PST): **40/40 correct** — 29 grounded-correct, 3 correct-paraphrase scorer misses (bank-16, platform-2, platform-4), 8 refused-correctly; platform-3 verified grounded-correct. Automatic keyword score stays **37/40**; report both, never blend. See
[gemini-scoring-packet.md](gemini-scoring-packet.md)). v2 first real
run (live Admin, 27 Dec 2026 PST) was quota-distorted (18/30,
refusals 6/14, 12 hallucination flags, 4 HTTP 429 rows — do not
quote it). Clean full rerun (live Admin, 27 Dec 2026 PST):
**18/30** automatic score, refusals **7/14**, 11 hallucination
flags, **no HTTP 429 rows** — the quotable v2 automatic result;
Human rescore (Sumit, single-rater, not independent, 27 Dec 2026 PST; 5 flagged rows re-rated 28 Dec 2026 PST): **28/30 correct** — 13 grounded-correct + 1 correct-paraphrase (ne-bank-3), 14 refused-correctly, 2 wrong (ne-sign-2, ne-cite-1; generic non-answers). Re-rate: ne-sign-2 wrong, ne-cite-1 wrong, ne-bank-5/ne-cite-2/cite-3 grounded-correct. Of the 12 automatic failures, 10 are scorer misses and 2 are genuinely wrong. Automatic stays **18/30**; report both, never blend. The ready-to-run
packet, stub verification, and rescore sheet are in
[gemini-v2-eval-packet.md](gemini-v2-eval-packet.md). After any real
run, record model, date, and passed/total in
[chat-evaluation.md](chat-evaluation.md), [quality.md](quality.md),
and [limitations.md](limitations.md) in the same edit.

## Jan 1 2027 additions

- **v3** (`chat-evaluation-v3.json`): 20 held-out prompts frozen
  2026-12-29 (Romanized Nepali, Devanagari, English). Unrun.
- **v4** (`chat-evaluation-v4.json`): 120 held-out prompts frozen
  2027-01-01 (40 English / 40 Devanagari / 40 Romanized Nepali;
  bank/sign/platform/citation/refusal/injection/admin-refusal in
  each language). **Unmeasured** — no real run yet; ~120 Gemini
  calls exceeds the default 80/day per-user `chat_evaluation`
  cap, so raise the cap or split `--limit` runs across days.
  Quote every dataset separately, never blended.
- Report summaries now also carry latency p50/p95, total
  attempts/retries, estimated cost per passed row, failure-reason
  counts, unsupported-claim rows/totals (separate from keyword
  misses) and language-mismatch rows. `php artisan ai:usage-report`
  aggregates p50/p95/p99 latency, retries/retry rate, tokens and
  configured-price cost per successful call from existing logs —
  read-only, no quota.
- Independent review: fresh answers live only in the live admin
  report, so export one and build a blind sheet with
  `php scripts/build-chat-review-sheet.php <report.json> <sheet.csv>`
  (stub reports refused). Blocked on that export plus an
  independent reviewer; see [chat-evaluation.md](chat-evaluation.md).
