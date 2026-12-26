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
"v1 40-prompt frozen evaluation, X% grounded-correct (Gemini <model>,
<date>); v2 30-prompt EN/NE + injection set, Y%". As of Dec 26, 2026
no real run is recorded in this repository (no Gemini key in the
local workspace), so no percentage — including any "36/40" — can be
quoted yet. Run it from Admin → Chat Evaluation on the deployed site
(v1) or with a local key, then record model, date, and passed/total
in [chat-evaluation.md](chat-evaluation.md) and
[quality.md](quality.md).
