<?php

/*
 * Historical chat-evaluation reconciliation shown on the admin page.
 *
 * These are recorded results for the frozen v2 set, reconciled on
 * 29 Dec 2026 (see docs/v2-rubric-reevaluation.md and
 * docs/chat-evaluation.md). They describe the same recorded answers
 * scored by different methods. Each method stays separate and is
 * never blended into one number, and none of this is a fresh run:
 * a new evaluation run produces its own report below the panel and
 * does not update these figures.
 */
return [
    'historical_v2_reconciliation' => [
        'recorded_on' => '29 Dec 2026',
        'methods' => [
            [
                'label' => 'Automatic keyword scorer (original)',
                'result' => '18/30',
                'detail' => 'Refusals 7/14 · Hallucination flags 11',
            ],
            [
                'label' => 'Human review (single-rater, not independent)',
                'result' => '28/30',
                'detail' => 'Recorded human verdicts on the same answers',
            ],
            [
                'label' => 'Improved offline scorer',
                'result' => '25/30',
                'detail' => 'Same recorded answers, rescored offline; refusals 14/14',
            ],
            [
                'label' => 'Rubric re-evaluation (28 Dec 2026 rubric)',
                'result' => '18 full / 6 partial / 6 not correct',
                'detail' => 'Only full counts toward the headline; agent re-score, not an independent human review',
            ],
            [
                'label' => 'Blind rubric re-score (same agent, not independent)',
                'result' => '18 full / 6 partial / 6 not correct',
                'detail' => 'Blind to per-row verdicts; the earlier aggregate was known, so this is not an independent review',
            ],
        ],
        'rubric_dimensions' => [
            ['label' => 'Factual correctness', 'result' => '27/30'],
            ['label' => 'Completeness', 'result' => '26/30 + 1 partial'],
            ['label' => 'Language adherence', 'result' => '22/30 + 4 partial'],
            ['label' => 'Citation correctness (6 citation rows)', 'result' => '3/6 + 1 partial'],
        ],
        'sources' => 'docs/v2-rubric-reevaluation.md · docs/chat-evaluation.md',
    ],
];
