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

Real Gemini from the admin panel (no shell needed — Render free has none):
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

Report JSON is written to `chat-evaluation/report.json` on the private
learning-content R2 disk when configured (local disk in dev only).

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
