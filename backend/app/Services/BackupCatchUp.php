<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Missed-run catch-up for the weekly backup.
 *
 * Laravel's scheduler has no catch-up: if the container is down at
 * the Sunday 22:45 Asia/Kathmandu slot (or that run fails), the next
 * scheduled chance is a week later — the mechanism behind the
 * observed ~20.6-day retained gap (docs/backup-restore.md). The
 * daily backup:check-overdue command therefore does more than
 * alert: when the merged status proves a backup is overdue (or none
 * exists), it runs backup:r2 immediately, at most once per
 * config('backup.catch_up_min_interval_hours') so a persistently
 * failing backup cannot be retried in a loop by repeated checks.
 *
 * It never runs when the state is "unknown" (R2 configured but
 * unlistable): a durable copy may already exist unseen, and a
 * catch-up upload would fail against the same broken R2 access.
 * Set BACKUP_CATCH_UP=0 to fall back to alert-only behaviour.
 */
class BackupCatchUp
{
    public const ATTEMPT_CACHE_KEY = 'backup:catch-up-last-attempt';

    /**
     * Pure decision, unit-tested without running a backup.
     *
     * @param  array  $status  BackupSchedule::status() result
     * @return array{run: bool, reason: string}
     */
    public function decision(array $status, ?CarbonInterface $lastAttemptAt = null, ?CarbonInterface $now = null): array
    {
        if (! config('backup.catch_up_enabled', true)) {
            return ['run' => false, 'reason' => 'catch-up disabled by BACKUP_CATCH_UP'];
        }
        if (! in_array($status['state'] ?? null, ['overdue', 'no_backup'], true)) {
            return ['run' => false, 'reason' => 'state '.($status['state'] ?? 'missing').' does not prove a missed backup'];
        }
        $minHours = max(1, (int) config('backup.catch_up_min_interval_hours', 20));
        $now = $now ? \Carbon\Carbon::parse($now) : now();
        if ($lastAttemptAt !== null && \Carbon\Carbon::parse($lastAttemptAt)->gt($now->copy()->subHours($minHours))) {
            return ['run' => false, 'reason' => 'catch-up already attempted within '.$minHours.'h'];
        }

        return ['run' => true, 'reason' => 'backup is '.$status['state'].'; running the missed backup now'];
    }

    /**
     * Run backup:r2 as the catch-up, recording the attempt first so
     * a crash mid-backup still counts against the retry interval.
     * Returns the backup:r2 exit code (0 = created, verified, stored).
     */
    public function run(): int
    {
        $minHours = max(1, (int) config('backup.catch_up_min_interval_hours', 20));
        Cache::put(self::ATTEMPT_CACHE_KEY, now()->toIso8601String(), now()->addHours($minHours));
        Log::warning('Backup catch-up: running backup:r2 outside the weekly slot.');

        // The caller sends one combined alert, so backup:r2 must not
        // also send its own failure email for this run.
        return Artisan::call('backup:r2', ['--no-failure-alert' => true]);
    }

    public function lastAttemptAt(): ?\Carbon\Carbon
    {
        $value = Cache::get(self::ATTEMPT_CACHE_KEY);

        return $value ? \Carbon\Carbon::parse($value) : null;
    }
}
