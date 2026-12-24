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
    private function ageBinary(): ?string {
        $bin='/home/hatch/workspace/tools/age/age/age';
        return is_executable($bin) ? $bin : null;
    }
    private function ageKeypair(string $age): array {
        $dir=storage_path('framework/testing/age-'.\Illuminate\Support\Str::uuid());mkdir($dir,0700,true);
        $keyFile=$dir.'/key.txt';
        $process=new \Symfony\Component\Process\Process([dirname($age).'/age-keygen','-o',$keyFile]);
        $process->run();
        if(!$process->isSuccessful()) throw new \RuntimeException('age-keygen failed: '.$process->getErrorOutput());
        if(!preg_match('/# public key: (age1[0-9a-z]+)/',file_get_contents($keyFile),$m)) throw new \RuntimeException('age-keygen produced no public key.');
        return ['private'=>$keyFile,'public'=>$m[1]];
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
        $remote=Storage::disk('learning-content')->files('backups');$this->assertCount(2,$remote);
        $this->assertContains($info['r2_key'],$remote);
        $this->assertContains('backups/'.$info['id'].'.json',$remote);
        $this->assertSame(hash_file('sha256',$service->root().'/'.$info['id'].'.zip'),hash('sha256',Storage::disk('learning-content')->get($info['r2_key'])));
        config(['filesystems.disks.learning-content.bucket'=>'test-bucket']);
        $listed=$service->remoteEntries();$this->assertCount(1,$listed);
        $this->assertSame('Verified',$listed[0]['status']);$this->assertGreaterThan(0,$listed[0]['size']);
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
        $remote=$disk->files('backups');$this->assertCount(3,$remote); // 2 archives kept + new metadata json
        $this->assertTrue($disk->missing($old1));$this->assertTrue($disk->missing($old2));
        $this->assertTrue($disk->exists($old3));
        $entries=$service->entries();$this->assertCount(1,$entries);
        $zip=new \ZipArchive();$zip->open($service->root().'/'.$entries[0]['id'].'.zip');
        $manifest=json_decode($zip->getFromName('manifest.json'),true);$zip->close();
        foreach(array_keys($manifest) as $name) $this->assertStringNotContainsString('files/learning-content/backups/',$name);
    }
    public function test_r2_backup_uploads_encrypted_copy(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        $age=$this->ageBinary();
        if($age===null) $this->markTestSkipped('age binary required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        $keys=$this->ageKeypair($age);
        config(['backup.age_public_key'=>$keys['public'],'backup.age_binary'=>$age]);
        $service=$this->backupService();$this->app->instance(\App\Services\LocalBackup::class,$service);
        $this->artisan('backup:r2')->assertExitCode(0);
        $entries=$service->entries();$this->assertCount(1,$entries);
        $info=$entries[0];
        $this->assertSame('age',$info['encrypted'] ?? null);
        $this->assertStringEndsWith('.zip.age',$info['r2_key'] ?? '');
        $remote=Storage::disk('learning-content')->files('backups');$this->assertCount(2,$remote);
        $this->assertContains($info['r2_key'],$remote);
        $this->assertStringStartsWith('age-encryption.org/v1',Storage::disk('learning-content')->get($info['r2_key']));
    }
}
