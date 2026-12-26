<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Index review (slice B): public/school hot paths already have
// composites (2026_09_28_000014, 2026_12_10_000010). The gaps were the
// retention prune (privacy:prune-retention) and waitlist hold scans,
// whose filters have no usable leading-column index:
// - personal_access_tokens.expires_at / failed_jobs.failed_at: none
// - premium_chat_turns: only (user_id, created_at)
// - school_notifications: only (user_id, read_at)
// - lesson_waitlist: only unique (driving_lesson_id, user_id) and
//   (status, driving_lesson_id); hold expiry scans status + held_until
// ai_usage_logs (day, ...) and sessions (last_activity) already fit.
return new class extends Migration
{
    private const INDEXES = [
        ['personal_access_tokens', ['expires_at'], 'pat_expires_idx'],
        ['failed_jobs', ['failed_at'], 'failed_jobs_failed_at_idx'],
        ['premium_chat_turns', ['created_at'], 'chat_turns_created_idx'],
        ['school_notifications', ['read_at'], 'notifications_read_idx'],
        ['lesson_waitlist', ['status', 'held_until'], 'waitlist_hold_idx'],
        ['lesson_waitlist', ['user_id', 'status'], 'waitlist_user_status_idx'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $columns, $name]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::INDEXES) as [$table, $columns, $name]) {
            if (Schema::hasTable($table)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
            }
        }
    }
};
