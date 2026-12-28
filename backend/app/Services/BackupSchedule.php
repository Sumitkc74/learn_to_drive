<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Weekly backup schedule status for the admin Backups page.
 *
 * The schedule itself lives in app/Console/Kernel.php and reads its
 * day/time/timezone from these constants, so the page can never
 * describe a different schedule from the one that runs.
 *
 * Definitions:
 * - Successful backup: status Created, Verified or Stored (older R2
 *   archives without metadata). Failed / Verification failed attempts
 *   never count as the last backup.
 * - Overdue: the last successful backup is older than the weekly
 *   interval plus a 6-hour grace period (the job itself takes time,
 *   and a short container restart should not read as a missed week).
 *   A manual backup therefore resets the clock even if it was not
 *   the scheduled run. No successful backup at all is its own state.
 * - Gap: largest interval between consecutive successful backups
 *   among the copies still retained (newest 7 in R2). Older history
 *   is pruned, so this is a retained-window gap, not all-time.
 * - Restore status comes from the latest backup's metadata:
 *   restore_verified=true only for an isolated SQLite test-restore;
 *   false means the dump was structure-checked, not test-restored on
 *   this server; null means older metadata never recorded it.
 */
class BackupSchedule
{
    public const DAY = 0; // Sunday
    public const TIME = '22:45';
    public const TIMEZONE = 'Asia/Kathmandu';
    public const INTERVAL_DAYS = 7;
    public const GRACE_HOURS = 6;

    private const SUCCESS_STATUSES = ['Created', 'Verified', 'Stored'];

    /**
     * @param  list<array>  $entries  merged local + remote backup metadata
     * @param  bool  $remoteUnknown  R2 is configured but listing it failed,
     *                               so a stale local list cannot prove overdue
     */
    public function status(array $entries, ?CarbonInterface $now = null, bool $remoteUnknown = false): array
    {
        $now = $now ? Carbon::parse($now) : now();
        $previousDue = $this->previousDue($now);
        $nextDue = $previousDue->copy()->addDays(self::INTERVAL_DAYS);

        $successful = [];
        $lastAttempt = null;
        foreach ($entries as $entry) {
            if (! is_array($entry) || empty($entry['created_at'])) {
                continue;
            }
            try {
                $created = Carbon::parse($entry['created_at']);
            } catch (\Throwable) {
                continue;
            }
            $entry['_created'] = $created;
            if ($lastAttempt === null || $created->gt($lastAttempt['_created'])) {
                $lastAttempt = $entry;
            }
            if (in_array($entry['status'] ?? null, self::SUCCESS_STATUSES, true)) {
                $successful[] = $entry;
            }
        }
        usort($successful, fn ($a, $b) => $b['_created'] <=> $a['_created']);
        $latest = $successful[0] ?? null;

        $largestGapDays = null;
        for ($i = 0; $i + 1 < count($successful); $i++) {
            $gap = $successful[$i + 1]['_created']->diffInMinutes($successful[$i]['_created']) / 1440;
            $largestGapDays = $largestGapDays === null ? $gap : max($largestGapDays, $gap);
        }

        if ($latest === null) {
            $state = $remoteUnknown ? 'unknown' : 'no_backup';
            $overdue = ! $remoteUnknown;
        } elseif ($now->gt($latest['_created']->copy()->addDays(self::INTERVAL_DAYS)->addHours(self::GRACE_HOURS))) {
            // Older than one interval plus grace. When R2 could not be
            // listed, the durable copy may exist unseen.
            $state = $remoteUnknown ? 'unknown' : 'overdue';
            $overdue = ! $remoteUnknown;
        } else {
            $state = 'ok';
            $overdue = false;
        }

        $restoreVerified = $latest['restore_verified'] ?? null;
        $restoreStatus = match (true) {
            $latest === null => 'No successful backup, so there is nothing to restore.',
            $restoreVerified === true => 'Latest backup was test-restored in isolation (SQLite integrity and referenced files checked).',
            $restoreVerified === false => 'Latest backup dump was structure-checked (completion marker and row counts), not test-restored on this server. A real restore is proven separately by the CI drill; see docs/backup-restore-drill.md.',
            default => 'Restore check not recorded for the latest backup (older metadata). Verify it before relying on it.',
        };

        return [
            'schedule_label' => 'Every Sunday at '.self::TIME.' Nepal time',
            'interval_days' => self::INTERVAL_DAYS,
            'grace_hours' => self::GRACE_HOURS,
            'previous_due_at' => $previousDue->toIso8601String(),
            'next_due_at' => $nextDue->toIso8601String(),
            'state' => $state,
            'overdue' => $overdue,
            'overdue_since' => $overdue && $latest !== null
                ? $latest['_created']->copy()->addDays(self::INTERVAL_DAYS)->addHours(self::GRACE_HOURS)->toIso8601String() : null,
            'last_backup_at' => $latest ? $latest['_created']->toIso8601String() : null,
            'last_backup_age_days' => $latest
                ? round($latest['_created']->diffInMinutes($now) / 1440, 1) : null,
            'last_verified_at' => $latest['verified_at'] ?? null,
            'last_attempt_status' => $lastAttempt['status'] ?? null,
            'last_attempt_at' => isset($lastAttempt['_created'])
                ? $lastAttempt['_created']->toIso8601String() : null,
            'backup_count' => count($successful),
            'largest_gap_days' => $largestGapDays === null ? null : round($largestGapDays, 1),
            'gap_exceeds_interval' => $largestGapDays !== null && $largestGapDays > self::INTERVAL_DAYS + 1,
            'restore_verified' => $restoreVerified,
            'restore_status' => $restoreStatus,
        ];
    }

    /**
     * Status over the merged local + R2 copies (de-duplicated by ID:
     * the same backup exists in both places and must count once).
     * Shared by the admin Backups page and the overdue-alert command
     * so they can never disagree. A failed R2 listing is reported as
     * "unknown", never guessed from deploy-wiped local copies.
     *
     * @return array{status: array, remote: ?array, remote_configured: bool}
     */
    public function mergedStatus(LocalBackup $backup, ?CarbonInterface $now = null): array
    {
        $remote = null;
        try {
            $remote = $backup->remoteEntries();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Backup R2 listing failed.', ['exception' => $e]);
        }
        $remoteConfigured = (bool) config('filesystems.disks.learning-content.bucket');
        $merged = [];
        foreach (array_merge($backup->entries(), $remote ?? []) as $entry) {
            if (! is_array($entry) || empty($entry['id'])) {
                continue;
            }
            $existing = $merged[$entry['id']] ?? [];
            foreach ($entry as $key => $value) {
                if ($value !== null) {
                    $existing[$key] = $value;
                }
            }
            $merged[$entry['id']] = $existing;
        }

        return [
            'status' => $this->status(array_values($merged), $now, $remoteConfigured && $remote === null),
            'remote' => $remote,
            'remote_configured' => $remoteConfigured,
        ];
    }

    /** Most recent scheduled slot at or before $now (Nepal time). */
    public function previousDue(CarbonInterface $now): Carbon
    {
        $local = Carbon::parse($now)->setTimezone(self::TIMEZONE);
        [$hour, $minute] = array_map('intval', explode(':', self::TIME));
        $slot = $local->copy()->startOfDay()->addHours($hour)->addMinutes($minute);
        // Walk back to the scheduled weekday, then a further week if
        // today's slot is still in the future.
        while ((int) $slot->dayOfWeek !== self::DAY) {
            $slot->subDay();
        }
        if ($slot->gt($local)) {
            $slot->subDays(self::INTERVAL_DAYS);
        }

        return $slot;
    }
}
