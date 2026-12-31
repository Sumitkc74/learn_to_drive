<?php
// Daily AI caps (Nepal calendar day). A cap counts pending + successful
// provider calls; failed calls are logged but refunded, so a provider
// outage cannot burn a user's or the site's allowance. 0 blocks the
// feature; a very large number effectively disables that cap.
return [
    'alert_threshold' => (float) env('AI_USAGE_ALERT_THRESHOLD', 0.8),
    // Optional operator-configured prices for cost ESTIMATES in
    // AiUsageReport: JSON map of model => [input USD per 1M tokens,
    // output USD per 1M tokens]. Empty/unset means cost is reported
    // as unknown (null), never guessed from a hard-coded price.
    'pricing' => json_decode((string) env('AI_PRICING_JSON', ''), true) ?: [],
    'features' => [
        'learner_chat' => [
            'per_user_daily' => (int) env('PREMIUM_CHAT_DAILY_LIMIT', 30),
            'global_daily' => (int) env('AI_LEARNER_CHAT_GLOBAL_DAILY_LIMIT', 300),
        ],
        'admin_chat' => [
            'per_user_daily' => (int) env('ADMIN_CHAT_DAILY_LIMIT', 100),
            'global_daily' => (int) env('AI_ADMIN_CHAT_GLOBAL_DAILY_LIMIT', 200),
        ],
        // Chat evaluation: one real run is ~40 calls, so it needs its
        // own pool (learner_chat's 30/day per-user cap would block it).
        'chat_evaluation' => [
            'per_user_daily' => (int) env('AI_CHAT_EVALUATION_PER_USER_DAILY_LIMIT', 80),
            'global_daily' => (int) env('AI_CHAT_EVALUATION_GLOBAL_DAILY_LIMIT', 120),
        ],
        // Question translation and PDF page translation share one pool:
        // both spend the same provider quota.
        'translation' => [
            'per_user_daily' => (int) env('AI_TRANSLATION_PER_USER_DAILY_LIMIT', 100),
            'global_daily' => (int) env('AI_TRANSLATION_GLOBAL_DAILY_LIMIT', 300),
        ],
        // Screening keeps its existing atomic budget
        // (content-screening.daily_limit / ContentAiBudget); rows here
        // are monitoring only, so no second cap is applied.
        'screening' => ['per_user_daily' => null, 'global_daily' => null],
    ],
];
