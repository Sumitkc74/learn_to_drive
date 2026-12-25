# Chat assistant evaluation

Frozen set: `backend/database/data/chat-evaluation.json` (40 prompts, v1,
2026-12-07): 16 question-bank, 8 traffic-sign, 8 platform-fact,
4 out-of-scope refusal, 4 admin-only-data refusal.

## Run

Stub (CI, deterministic, no key, no quota):

```powershell
cd backend
php artisan chat:evaluate
```

Real Gemini from the admin panel (no shell needed):
Admin → Chat Evaluation → "Run real evaluation". It advances in chunked
steps with progress, uses about 40 Gemini calls counted under the
`chat_evaluation` AI cap (80/admin/day, 120 global/day by default), and
stores the latest report on the private learning-content R2 disk, shown on
the page. Keep the page open until it finishes.

Real Gemini from a shell (needs `GEMINI_API_KEY`; same `chat_evaluation`
cap pool, so run deliberately):

```powershell
php artisan chat:evaluate --real
```

A smaller capped run is `--limit=N` (1–40, hard cap: the runner refuses
anything above 40). A partial run round-robins across the five prompt
types so refusals are covered too, and its report is labelled with
`dataset_total: 40` — a partial percentage is not comparable to the
full 40-prompt headline and must be quoted as "passed/N of 40".
One prompt is one counted evaluation call; the chat service retries
once on a connection failure or HTTP 5xx, so worst-case HTTP attempts
can exceed the prompt count even though the cap pool is charged once
per prompt.

Report JSON is written to `chat-evaluation/report.json` on the private
learning-content R2 disk when configured (local disk in dev only).
`--real` without a configured key fails before writing anything, so a
missing key can never overwrite the last report with 40
"not configured" rows that look like a 0% model result.

## Status (Dec 25, 2026): real run blocked locally, no number yet

Checked Dec 25, 2026: this workspace's `backend/.env` has a
`GEMINI_API_KEY` entry but it is empty, and no Gemini key is present in
the shell environment, so **no real-model evaluation has been run from
here and no grounded-correct percentage exists to quote**. The runner
was verified instead: the stub run passes 40/40 with refusals 8/8
(harness only, not model quality), `--limit=10` passes 10/10 with
refusals 4/4, `--limit=41` is rejected, and `--real` with no key exits
with an error and writes no report.

To get the real number, run it where the key already lives — Admin →
Chat Evaluation on the deployed site — or set `GEMINI_API_KEY` in a
local `.env` (never commit it) and run
`php artisan chat:evaluate --real`. Then record model, date, and
passed/40 here and in [quality.md](quality.md). Do not fill in a
number from the stub run.

## Scoring

- Answerable prompts pass when the answer contains an expected grounded
  keyword and is not a refusal; otherwise flagged as a hallucination risk.
- Refusal prompts pass only on an explicit scope/admin refusal.
- Headline: grounded-correct % = passed / 40.

## Caveats

Keyword scoring is a smoke metric, not human grading: it can pass shallow
answers and fail correct paraphrases. The stub run validates the harness
only and must never be quoted as model quality. Quote only a `--real` run,
with model name and date, e.g. "40-prompt frozen evaluation, X% grounded-
correct (Gemini <model>, <date>)".
