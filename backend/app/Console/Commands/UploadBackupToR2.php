<?php
namespace App\Console\Commands;
class UploadBackupToR2 extends \Illuminate\Console\Command {
    protected $signature='backup:r2 {--keep=7 : Keep this many recent remote backups}';
    protected $description='Create and verify a local backup, then store a copy in the private R2 bucket';
    public function handle(\App\Services\LocalBackup $backup): int {
        try {
            $info=$backup->create();
            $key=$backup->uploadToRemote($info['id'],(int)$this->option('keep'));
            $this->info('Backup '.$info['id'].' verified and stored on R2: '.$key);
            return self::SUCCESS;
        } catch(\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('R2 backup failed: '.$e->getMessage());
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
