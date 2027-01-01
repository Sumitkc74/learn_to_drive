<?php
namespace Tests\Feature;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
class LocalBackupTest extends TestCase {
    use DatabaseMigrations;
    private function backupService(): \App\Services\LocalBackup {
        return new class extends \App\Services\LocalBackup {
            private ?string $folder=null;
            public function root(): string {
                if(!$this->folder){$this->folder=storage_path('framework/testing/backup-'.\Illuminate\Support\Str::uuid());mkdir($this->folder,0700,true);}return $this->folder;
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
    public function test_backup_round_trip_verifies_files_and_detects_tampering(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        Storage::disk('public')->put('example.txt','Test bytes');
        $backup=$this->backupService();
        $info=$backup->create();$this->assertSame('Verified',$info['status']);
        $this->assertSame('Verified',$backup->verify($info['id'])['status']);
        file_put_contents($backup->root().'/'.$info['id'].'.zip','damaged');
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('checksum mismatch');$backup->verify($info['id']);
    }
    public function test_encrypted_backup_round_trip_decrypts_to_verified_zip(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        $age=$this->ageBinary();
        if($age===null) $this->markTestSkipped('age binary required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        Storage::disk('public')->put('example.txt','Test bytes');
        $keys=$this->ageKeypair($age);
        config(['backup.age_public_key'=>$keys['public'],'backup.age_binary'=>$age]);
        $backup=$this->backupService();
        $info=$backup->create();
        $this->assertSame('Verified',$info['status']);
        $this->assertSame('age',$info['encrypted'] ?? null);
        $this->assertSame($info['id'].'.zip.age',$info['archive'] ?? null);
        $this->assertFalse(is_file($backup->root().'/'.$info['id'].'.zip'));
        $agePath=$backup->root().'/'.$info['id'].'.zip.age';
        $this->assertTrue(is_file($agePath));
        $this->assertSame($agePath,$backup->downloadPath($info['id']));
        $out=$backup->root().'/decrypted.zip';
        $process=new \Symfony\Component\Process\Process([$age,'-d','-i',$keys['private'],'-o',$out,$agePath]);
        $process->run();
        $this->assertTrue($process->isSuccessful(),$process->getErrorOutput());
        $zip=new \ZipArchive();$this->assertTrue($zip->open($out));
        $manifest=json_decode($zip->getFromName('manifest.json'),true);
        $this->assertIsArray($manifest);$this->assertArrayHasKey(\Illuminate\Support\Facades\DB::connection()->getDriverName()==='sqlite' ? 'database.sqlite' : 'database.sql',$manifest);
        $zip->close();
        $this->assertSame('Verified',$backup->verify($info['id'])['status']);
    }
    public function test_tampered_encrypted_backup_fails_verification(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        $age=$this->ageBinary();
        if($age===null) $this->markTestSkipped('age binary required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        $keys=$this->ageKeypair($age);
        config(['backup.age_public_key'=>$keys['public'],'backup.age_binary'=>$age]);
        $backup=$this->backupService();
        $info=$backup->create();
        $this->assertSame('Verified',$info['status']);
        file_put_contents($backup->root().'/'.$info['id'].'.zip.age','tampered',FILE_APPEND);
        $this->assertNull($backup->downloadPath($info['id']));
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('checksum mismatch');$backup->verify($info['id']);
    }

    public function test_backup_records_missing_referenced_media_instead_of_failing(): void {
        if(!class_exists(\ZipArchive::class)) $this->markTestSkipped('ZIP extension required.');
        foreach(['public','protected-media','learning-content'] as $disk) Storage::fake($disk);
        \Illuminate\Support\Facades\DB::table('media')->insert(['model_type'=>\App\Models\User::class,'model_id'=>1,'uuid'=>(string)\Illuminate\Support\Str::uuid(),'collection_name'=>'default','name'=>'x','file_name'=>'missing.jpg','mime_type'=>'image/jpeg','disk'=>'public','conversions_disk'=>'public','size'=>1,'manipulations'=>'[]','custom_properties'=>'[]','generated_conversions'=>'[]','responsive_images'=>'[]','created_at'=>now(),'updated_at'=>now()]);
        $backup=$this->backupService();
        $info=$backup->create();
        $this->assertSame('Verified',$info['status']);
        $this->assertSame(1,$info['missing_files'] ?? null);
        $this->assertSame('Verified',$backup->verify($info['id'])['status']);
    }
}
