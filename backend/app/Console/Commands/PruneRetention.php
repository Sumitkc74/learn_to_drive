<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes operational rows past their retention window
 * (config/retention.php). Never touches payments, bookings, audit
 * logs or learning content. Safe to run repeatedly; --dry-run only
 * reports counts.
 */
class PruneRetention extends Command
{
    protected $signature = 'privacy:prune-retention {--dry-run : Report counts without deleting}';

    protected $description = 'Prune expired tokens/sessions and old operational logs past their retention window';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $days = fn (string $key) => max(0, (int) config("retention.{$key}", 0));

        // [label, table, column, cutoff] — column compared with '<'.
        $rules = [
            ['expired API tokens', 'personal_access_tokens', 'expires_at', now()->subDays($days('expired_tokens_days'))],
            ['idle sessions', 'sessions', 'last_activity', now()->subDays($days('idle_sessions_days'))->timestamp],
            ['password reset tokens', 'password_reset_tokens', 'created_at', now()->subDays($days('password_reset_tokens_days'))],
            ['failed jobs', 'failed_jobs', 'failed_at', now()->subDays($days('failed_jobs_days'))],
            ['AI usage logs', 'ai_usage_logs', 'created_at', now()->subDays($days('ai_usage_logs_days'))],
            ['premium chat turns', 'premium_chat_turns', 'created_at', now()->subDays($days('premium_chat_turns_days'))],
        ];

        foreach ($rules as [$label, $table, $column, $cutoff]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $query = DB::table($table)->whereNotNull($column)->where($column, '<', $cutoff);
            $count = $dry ? $query->count() : $query->delete();
            $this->line(($dry ? '[dry-run] would delete ' : 'deleted ').$count.' '.$label);
        }

        // Read notifications only: an unread notice is still owed to the learner.
        if (Schema::hasTable('school_notifications')) {
            $cutoff = now()->subDays($days('read_notifications_days'));
            $query = DB::table('school_notifications')->whereNotNull('read_at')->where('read_at', '<', $cutoff);
            $count = $dry ? $query->count() : $query->delete();
            $this->line(($dry ? '[dry-run] would delete ' : 'deleted ').$count.' read notifications');
        }

        return self::SUCCESS;
    }
}
