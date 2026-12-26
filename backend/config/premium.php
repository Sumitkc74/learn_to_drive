<?php
return [
    'chat_model'=>env('GEMINI_CHAT_MODEL',env('GEMINI_TRANSLATION_MODEL','gemini-3.5-flash')),
    'daily_chat_limit'=>(int)env('PREMIUM_CHAT_DAILY_LIMIT',30),
    'admin_daily_chat_limit'=>(int)env('ADMIN_CHAT_DAILY_LIMIT',100),
    // Optional provider prices (USD per 1M tokens) for evaluation cost
    // reporting. Unset = cost reported as null, never guessed.
    'chat_input_price_per_1m'=>env('GEMINI_CHAT_INPUT_PRICE_PER_1M'),
    'chat_output_price_per_1m'=>env('GEMINI_CHAT_OUTPUT_PRICE_PER_1M'),
];
