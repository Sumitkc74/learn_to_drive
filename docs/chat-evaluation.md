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

Real Gemini (needs `GEMINI_API_KEY`; each prompt counts toward learner-chat
AI usage caps, so run deliberately):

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
