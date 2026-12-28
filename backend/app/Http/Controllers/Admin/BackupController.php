<?php
namespace App\Http\Controllers\Admin;
use Illuminate\Support\Facades\Log;
class BackupController extends \App\Http\Controllers\Controller {
    public function index(\App\Services\LocalBackup $backup,\App\Services\BackupSchedule $schedule){
        $backups=$backup->entries();
        // R2 copies are the durable ones; local copies vanish on deploy.
        // A storage outage must not 500 the page.
        $remoteBackups=null;
        try { $remoteBackups=$backup->remoteEntries(); }
        catch(\Throwable $e){ Log::error('Admin backup R2 listing failed.',['exception'=>$e]); }
        $remoteConfigured=(bool)config('filesystems.disks.learning-content.bucket');
        // Schedule status over the merged, de-duplicated copies: the
        // same backup exists locally and in R2 and must count once.
        $merged=[];
        foreach(array_merge($backups,$remoteBackups ?? []) as $entry){
            if(!is_array($entry) || empty($entry['id'])) continue;
            $existing=$merged[$entry['id']] ?? [];
            foreach($entry as $key=>$value) if($value!==null) $existing[$key]=$value;
            $merged[$entry['id']]=$existing;
        }
        $backupSchedule=$schedule->status(array_values($merged),null,$remoteConfigured && $remoteBackups===null);
        return view('admin.workflow.backups',compact('backups','remoteBackups','remoteConfigured','backupSchedule'));
    }
    public function create(\App\Services\LocalBackup $backup){
        try {
            $info=$backup->create();
            $message=($info['restore_verified'] ?? false) ? 'Backup created and verified in isolated storage.' : 'Backup created and verified.';
            if(($info['missing_files'] ?? 0)>0) $message.=' Note: '.$info['missing_files'].' referenced file(s) were already missing and could not be included; see the server log.';
            // Manual backups must be durable too: upload to private R2
            // like the weekly backup:r2 job, or a deploy wipes the only copy.
            if(config('filesystems.disks.learning-content.bucket')) {
                try { $backup->uploadToRemote($info['id']); $message.=' Stored on R2.'; }
                catch(\Throwable $e){ Log::error('Admin backup R2 upload failed.',['backup_id'=>$info['id'],'exception'=>$e]); $message.=' Warning: R2 upload failed; this copy is local only and will be lost on deploy.'; }
            }
            return back()->with('success',$message);
        } catch(\Throwable $e){
            Log::error('Admin backup creation failed.',['exception'=>$e]);
            return back()->withErrors(['backup'=>'Backup failed ('.$this->failureCategory($e).'). The full error is in the server log; retry during a quiet period.']);
        }
    }
    public function download(string $id, \App\Services\LocalBackup $backup){
        abort_if(\App\Support\DemoPrivacy::isDemoAdmin(), 403, 'Demo admin accounts cannot download backups.');
        $path=$backup->downloadPath($id);
        if($path===null) abort(404);
        return response()->download($path,'learn-to-drive-backup-'.basename($path));
    }
    public function verify(string $id,\App\Services\LocalBackup $backup){
        try {$info=$backup->verify($id);return back()->with('success',($info['restore_verified'] ?? false) ? 'Backup integrity and isolated database restore verified.' : 'Backup integrity verified (database dump checked, not test-restored).');}
        catch(\Throwable $e){
            Log::error('Admin backup verification failed.',['backup_id'=>$id,'exception'=>$e]);
            return back()->withErrors(['backup'=>'Verification failed ('.$this->failureCategory($e).'). Keep the backup and investigate before relying on it; the full error is in the server log.']);
        }
    }
    /** Safe coarse reason for the flash; raw messages (hosts/paths) stay in the log. */
    private function failureCategory(\Throwable $e): string {
        $message=strtolower($e->getMessage());
        return match(true) {
            str_contains($message,'pg_dump') || str_contains($message,'database dump') || str_contains($message,'dump is') => 'database dump',
            str_contains($message,'referenced') || str_contains($message,'review file') || str_contains($message,'media on disk') || str_contains($message,'could not read an upload') => 'missing media file',
            str_contains($message,'zip') || str_contains($message,'archive') => 'archive creation',
            str_contains($message,'encrypt') || str_contains($message,'age') => 'encryption',
            str_contains($message,'remote') || str_contains($message,'r2') => 'remote storage',
            str_contains($message,'disk full') || str_contains($message,'could not write') || str_contains($message,'could not create backup file') => 'disk space',
            str_contains($message,'checksum') || str_contains($message,'manifest') || str_contains($message,'integrity') || str_contains($message,'row count') || str_contains($message,'missing table') || str_contains($message,'incomplete') || str_contains($message,'truncated') => 'verification',
            default => 'unexpected error',
        };
    }
}
