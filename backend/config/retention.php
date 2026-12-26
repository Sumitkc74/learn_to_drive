<?php

// Privacy retention windows (days) for operational data that has no
// business reason to live forever. Money records (payments, bookings),
// audit logs and learning content are deliberately NOT listed here and
// are never pruned by privacy:prune-retention. See
// docs/privacy-and-retention.md.
return [
    // Expired API tokens are deleted as soon as they expire; tokens with
    // no expiry are left alone (every token this app issues has one).
    'expired_tokens_days' => 0,
    // Database sessions idle longer than this (session lifetime is far
    // shorter; this only clears rows the session GC missed).
    'idle_sessions_days' => 30,
    // Password-reset tokens older than this can never be used again.
    'password_reset_tokens_days' => 7,
    // Failed queue jobs kept for admin inspection on /admin/health.
    'failed_jobs_days' => 30,
    // AI usage rows (provider/model/status/error, no prompt text) kept
    // for quota and cost review.
    'ai_usage_logs_days' => 365,
    // Premium study-chat turns contain learner text, so they get the
    // shortest content window.
    'premium_chat_turns_days' => 180,
    // Read in-app notifications only; unread ones are kept.
    'read_notifications_days' => 180,
];
