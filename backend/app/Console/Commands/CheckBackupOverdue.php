<?php

namespace App\Console\Commands;

use App\Services\BackupAlert;
use App\Services\BackupCatchUp;
use App\Services\BackupSchedule;
use App\Services\LocalBackup;
use Illuminate\Console\Command;

/**
 * Daily overdue check with missed-run catch-up. The weekly
 * backup:r2 job itself has no catch-up: if the container is down at
 * the Sunday slot, or the run fails, the next scheduled chance is a
 * week later (the mechanism behind the ~20.6-day retained gap; see
 * docs/backup-restore.md). This command therefore:
 *  - runs the missed backup immediately when the merged local + R2
 *    status proves it is overdue or missing (BackupCatchUp, at most
 *    once per BACKUP_CATCH_UP_MIN_INTERVAL_HOURS, never when R2 is
 *    unlistable and the state is only "unknown"), and
 *  - emails the seed admin (BackupAlert) either way, exiting
 *    non-zero unless the schedule is on track or the catch-up
 *    backup succeeded.
 */
class CheckBackupOverdue extends Command
{
    protected $signature = 'backup:check-overdue {--no-catch-up : Alert only; do not run the missed backup}';

    protected $description = 'Run the missed weekly backup if overdue, and alert the seed admin';

    public function handle(LocalBackup $backup, BackupSchedule $schedule, BackupAlert $alert, BackupCatchUp $catchUp): int
    {
        $status = $schedule->mergedStatus($backup)['status'];

        if ($status['state'] === 'ok') {
            $this->info('Backup schedule is on track. Last successful backup: '.($status['last_backup_at'] ?? 'none').'.');

            return self::SUCCESS;
        }

        $detail = match ($status['state']) {
            'overdue' => 'Backup overdue since '.$status['overdue_since'].'. Last successful backup was '
                .$status['last_backup_age_days'].' day(s) ago ('.$status['last_backup_at'].'). '
                .'Largest gap between retained backups: '.($status['largest_gap_days'] ?? 'unknown').' day(s).',
            'no_backup' => 'No successful backup is recorded, so there is nothing to restore.',
            default => 'R2 copies could not be listed, so whether a durable backup is overdue cannot be confirmed.',
        };

        $decision = $this->option('no-catch-up')
            ? ['run' => false, 'reason' => 'catch-up skipped by --no-catch-up']
            : $catchUp->decision($status, $catchUp->lastAttemptAt());

        if ($decision['run']) {
            $exit = $catchUp->run();
            if ($exit === 0) {
                $alert->notify('Backup catch-up completed',
                    $detail."\n\nThe daily check ran the missed backup immediately (backup:r2) and it "
                    .'succeeded, so a fresh verified copy now exists. Still check the server log for why '
                    .'the Sunday slot was missed. Schedule: '.$status['schedule_label'].'.');
                $this->info($detail.' Catch-up backup completed.');

                return self::SUCCESS;
            }
            $detail .= ' The daily check attempted a catch-up backup (backup:r2) and it failed; '
                .'see the server log for the backup error.';
        } else {
            $detail .= ' Catch-up not run: '.$decision['reason'].'.';
        }

        $alert->notify('Backup '.str_replace('_', ' ', $status['state']),
            $detail."\n\nOpen Admin > Backups, run \"Create and verify backup\", and check the scheduler "
            .'(schedule:work in the web container) and the server log. Schedule: '.$status['schedule_label'].'.');
        $this->error($detail);

        return self::FAILURE;
    }
}
