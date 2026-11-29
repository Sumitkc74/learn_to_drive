<?php
namespace Tests\Feature;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
class R2BackupTest extends TestCase {
    use DatabaseMigrations;
    private function backupService(): \App\Services\LocalBackup {
        return new class extends \App\Services\LocalBackup {
            private ?string $folder=null;
            public function root(): string {
                if(!$this->folder){$this->folder=storage_path('framework/testing/backup-r2-'.\Illuminate\Support\Str::uuid());mkdir($this->folder,0700,true);}return $this->folder;
            }
        };
    }
    public function test_r2_backup_uploads_verified_copy_and_records_it(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        Storage::disk('public')->put('example.txt','Test bytes');
        $service=$this->backupService();$this->app->instance(\App\Services\LocalBackup::class,$service);
        $this->artisan('backup:r2')->assertExitCode(0);
        $entries=$service->entries();$this->assertCount(1,$entries);
        $info=$entries[0];$this->assertSame('Verified',$info['status']);
        $this->assertNotEmpty($info['r2_key'] ?? null);$this->assertNotEmpty($info['r2_uploaded_at'] ?? null);
        $remote=Storage::disk('learning-content')->files('backups');$this->assertCount(1,$remote);
        $this->assertSame($info['r2_key'],$remote[0]);
        $this->assertSame(hash_file('sha256',$service->root().'/'.$info['id'].'.zip'),hash('sha256',Storage::disk('learning-content')->get($info['r2_key'])));
    }
    public function test_r2_backup_prunes_old_copies_and_never_rezips_them(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        $disk=Storage::disk('learning-content');
        $old1='backups/2026-01-01-000000-old-1.zip';$old2='backups/2026-01-02-000000-old-2.zip';$old3='backups/2026-01-03-000000-old-3.zip';
        $disk->put($old1,'old1');$disk->put($old2,'old2');$disk->put($old3,'old3');
        touch($disk->path($old1),strtotime('2026-01-01 00:00:00'));
        touch($disk->path($old2),strtotime('2026-01-02 00:00:00'));
        touch($disk->path($old3),strtotime('2026-01-03 00:00:00'));
        $service=$this->backupService();$this->app->instance(\App\Services\LocalBackup::class,$service);
        $this->artisan('backup:r2',['--keep'=>2])->assertExitCode(0);
        $remote=$disk->files('backups');$this->assertCount(2,$remote);
        $this->assertTrue($disk->missing($old1));$this->assertTrue($disk->missing($old2));
        $this->assertTrue($disk->exists($old3));
        $entries=$service->entries();$this->assertCount(1,$entries);
        $zip=new \ZipArchive();$zip->open($service->root().'/'.$entries[0]['id'].'.zip');
        $manifest=json_decode($zip->getFromName('manifest.json'),true);$zip->close();
        foreach(array_keys($manifest) as $name) $this->assertStringNotContainsString('files/learning-content/backups/',$name);
    }
}
