<?php

return [
    // Repeatable booking scenarios for a demo deployment. This is opt-in:
    // a real deployment leaves it off and the seeder is a no-op.
    'scenarios_enabled' => filter_var(env('DEMO_SCENARIOS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Optional shared password for the clearly labelled demo scenario
    // accounts. When unset, newly created accounts get a random password.
    // Set it only in the deployment environment, never in the repository.
    'scenarios_password' => env('DEMO_SCENARIO_PASSWORD'),
];
