<?php

return [
    // Repeatable booking scenarios for a demo deployment. This is opt-in:
    // a real deployment leaves it off and the seeder is a no-op.
    'scenarios_enabled' => filter_var(env('DEMO_SCENARIOS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Optional shared password for the clearly labelled demo scenario
    // accounts. When unset, newly created accounts get a random password.
    // Set it only in the deployment environment, never in the repository.
    'scenarios_password' => env('DEMO_SCENARIO_PASSWORD'),
    // Premium demo AI: small per-visitor allowance plus a hard daily
    // ceiling across every demo visitor (Nepal calendar day).
    'ai_per_session_daily' => (int) env('DEMO_AI_PER_SESSION_DAILY_LIMIT', 5),
    'ai_all_demos_daily' => (int) env('DEMO_AI_ALL_DEMOS_DAILY_LIMIT', 50),
];
