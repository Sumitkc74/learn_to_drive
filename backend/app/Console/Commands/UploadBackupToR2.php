<?php
namespace App\Console\Commands;
class UploadBackupToR2 extends \Illuminate\Console\Command {
    protected $signature='backup:r2 {--keep=7 : Keep this many recent remote backups} {--no-failure-alert : Caller sends the failure alert (catch-up runs)}';
    protected $description='Create and verify a local backup, then store a copy in the private R2 bucket';
    public function handle(\App\Services\LocalBackup $backup): int {
        try {
            $info=$backup->create();
            $key=$backup->uploadToRemote($info['id'],(int)$this->option('keep'));
            $this->info('Backup '.$info['id'].' verified and stored on R2: '.$key);
            return self::SUCCESS;
        } catch(\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('R2 backup failed.',['exception'=>$e]);
            // Tell the owner now, not at the next weekly slot. The
            // daily overdue check also catches up a missed run, but
            // a failure here still needs a human to fix the cause.
            // Catch-up runs pass --no-failure-alert and send one
            // combined alert from backup:check-overdue instead.
            if (!$this->option('no-failure-alert')) app(\App\Services\BackupAlert::class)->notify('Weekly backup failed',
                'The scheduled backup:r2 run failed ('.$e->getMessage().'). The daily overdue check will '
                .'retry once, but fix the cause: open Admin > Backups, run "Create and verify backup", '
                .'and check the server log.');
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
