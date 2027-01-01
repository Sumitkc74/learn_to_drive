<?php
namespace App\Services;
use Illuminate\Support\Facades\{Cache,DB,Log,Storage};
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;
class LocalBackup {
    public function root(): string { $root=storage_path('app/private/backups'); if(!is_dir($root)) mkdir($root,0700,true); return $root; }
    public function entries(): array {
        $items=[]; foreach(glob($this->root().'/*.json') as $path) $items[]=json_decode(file_get_contents($path),true);
        usort($items,fn($a,$b)=>strcmp($b['created_at'],$a['created_at'])); return $items;
    }
    public function create(): array {
        if(!class_exists(ZipArchive::class)) throw new RuntimeException('PHP ZIP extension is required.');
        $driver=DB::connection()->getDriverName();
        if(!in_array($driver,['sqlite','mysql','pgsql'],true)) throw new RuntimeException('This backup tool supports SQLite, MySQL and Postgres deployments. Use a database-native backup for other engines.');
        $id=(string)Str::uuid();$root=$this->root();$dbFile=in_array($driver,['mysql','pgsql'],true) ? $id.'.sql' : $id.'.sqlite';$dbPath=$root.'/'.$dbFile;$zipPath=$root.'/'.$id.'.zip';
        $info=['id'=>$id,'created_at'=>now()->toIso8601String(),'status'=>'Creating','verified_at'=>null,'driver'=>$driver];
        file_put_contents($root.'/'.$id.'.json',json_encode($info));
        $zip=new ZipArchive();
        try {
            $pdo=DB::connection()->getPdo();
            $manifest=[];
            if($driver==='mysql') {
                $dumped=$this->dumpMysql($pdo,$dbPath);
                $manifest['database.sql']=hash_file('sha256',$dbPath);
                $manifest['database_tables']=array_keys($dumped);
                $manifest['database_rows']=$dumped;
            } elseif($driver==='pgsql') {
                $dumped=$this->dumpPostgres($dbPath);
                $manifest['database.sql']=hash_file('sha256',$dbPath);
                $manifest['database_tables']=array_keys($dumped);
                $manifest['database_rows']=$dumped;
            } else {
                $version=$pdo->query('PRAGMA data_version')->fetchColumn();
                $pdo->exec('VACUUM INTO '.$pdo->quote($dbPath));
            }
            if($zip->open($zipPath,ZipArchive::CREATE|ZipArchive::EXCL)!==true) throw new RuntimeException('Could not create backup archive.');
            if(in_array($driver,['mysql','pgsql'],true)) { $zip->addFile($dbPath,'database.sql'); }
            else {
                $manifest['database.sqlite']=hash_file('sha256',$dbPath);$zip->addFile($dbPath,'database.sqlite');
            }
            // Include every disk production media can live on, s3 (the
            // public R2 bucket) included. If media rows reference a disk
            // this backup cannot copy, fail loudly instead of producing
            // a verified-but-incomplete archive (finding 11).
            $disks=['public','protected-media','learning-content'];
            if(config('filesystems.disks.s3.bucket')) $disks[]='s3';
            $referenced=\Illuminate\Support\Facades\Schema::hasTable('media')
                ? DB::table('media')->distinct()->pluck('disk')->all() : [];
            $missingDisks=array_diff($referenced,$disks);
            if($missingDisks!==[]) throw new RuntimeException('Backup cannot include media on disk(s): '.implode(', ',$missingDisks).'. Configure the disk before backing up.');
            $referencedFiles=[];
            if(\Illuminate\Support\Facades\Schema::hasTable('media')) {
                foreach(DB::table('media')->get(['disk','id','file_name']) as $media) {
                    if(in_array($media->disk,['public','protected-media','s3'],true))
                        $referencedFiles[]='files/'.$media->disk.'/'.$media->id.'/'.$media->file_name;
                }
            }
            if(\Illuminate\Support\Facades\Schema::hasTable('learning_content_imports')) {
                foreach(DB::table('learning_content_imports')->whereNotNull('file_path')->pluck('file_path') as $filePath)
                    $referencedFiles[]='files/learning-content/'.$filePath;
            }
            $manifest['referenced_files']=array_values(array_unique($referencedFiles));
            $manifest['disks_included']=$disks;
            $manifest['media_referenced_disks']=$referenced;
            $tempFiles=[];
            foreach($disks as $diskName) {
                $disk=Storage::disk($diskName);
                foreach($disk->allFiles() as $file) {
                    if($diskName==='learning-content' && (str_starts_with($file,'pdf-previews/') || str_starts_with($file,'translation-builds/') || str_starts_with($file,'backups/') || str_starts_with($file,'protected-media/'))) continue;
                    $name='files/'.$diskName.'/'.$file;
                    // Remote disks: stream to a temp file and hash/zip
                    // that instead of loading whole objects into memory.
                    $stream=$disk->readStream($file);
                    if($stream===null) throw new RuntimeException('Could not read an upload for backup: '.$name);
                    $temp=tempnam(sys_get_temp_dir(),'ltd-backup-');
                    $out=fopen($temp,'wb');
                    stream_copy_to_stream($stream,$out);
                    fclose($stream); fclose($out);
                    $tempFiles[]=$temp;
                    $manifest[$name]=hash_file('sha256',$temp);
                    if(!$zip->addFile($temp,$name)) throw new RuntimeException('Could not add an upload.');
                }
            }
            // A referenced file that is already gone (e.g. protected-media
            // on Render's ephemeral disk, wiped by a deploy) must not block
            // every future backup forever: record it in the manifest and
            // warn, but still capture everything that exists.
            $missingReferenced=array_values(array_filter($manifest['referenced_files'],fn($f)=>!isset($manifest[$f])));
            $manifest['missing_referenced_files']=$missingReferenced;
            if($missingReferenced!==[]) Log::warning('Backup proceeding with '.count($missingReferenced).' missing referenced file(s).',['missing_referenced_files'=>$missingReferenced]);
            $zip->addFromString('manifest.json',json_encode($manifest));
            $closed=$zip->close();
            foreach($tempFiles ?? [] as $temp) if(is_file($temp)) unlink($temp);
            if(!$closed) throw new RuntimeException('Could not finish backup archive.');
            if($driver==='sqlite' && $version!==$pdo->query('PRAGMA data_version')->fetchColumn()) throw new RuntimeException('Database changed during backup. Retry during a quiet period.');
            $info['status']='Created';$info['missing_files']=count($missingReferenced ?? []);$info['files']=count(array_filter(array_keys($manifest),fn($key)=>str_starts_with($key,'files/')));$info['sha256']=hash_file('sha256',$zipPath);
            file_put_contents($root.'/'.$id.'.json',json_encode($info));
            $info=$this->verify($id);
            return $this->encryptArchive($id,$info);
        } catch(\Throwable $e) {
            Log::error('Backup creation failed.',['exception'=>$e]);
            $info['status']='Failed';$info['error']='Backup creation or verification failed. Check extensions, disk space and logs, then retry during a quiet period.';
            file_put_contents($root.'/'.$id.'.json',json_encode($info));
            throw $e;
        } finally { if(is_file($dbPath)) unlink($dbPath); }
    }
    /**
     * Logical MySQL dump (SHOW CREATE TABLE + chunked INSERTs) written
     * straight to $path. Runs inside one transaction so the dump is a
     * consistent snapshot under the default REPEATABLE READ isolation.
     * Returns table => row count, stored in the manifest for verification.
     * Values are quoted with PDO::quote; the application stores no blobs
     * in the database (uploads live on disk), so quoted text is safe here.
     */
    /** fwrite that fails loudly on a short/failed write (finding 39). */
    private function writeAll($handle, string $data): void {
        $written=fwrite($handle,$data);
        if($written===false || $written<strlen($data)) throw new RuntimeException('Could not write backup file (disk full?).');
    }
    private function dumpMysql(\PDO $pdo, string $path): array {
        $handle=fopen($path,'wb');
        if($handle===false) throw new RuntimeException('Could not create backup file.');
        $started=false;
        $rows=[];
        try {
            if(!$pdo->inTransaction()) { $pdo->beginTransaction(); $started=true; }
            $tables=$pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(\PDO::FETCH_COLUMN);
            $this->writeAll($handle,"-- Learn to Drive database backup\n-- Created: ".now()->toIso8601String()."\n-- Driver: mysql\n\nSET FOREIGN_KEY_CHECKS=0;\n");
            foreach($tables as $table) {
                $create=$pdo->query('SHOW CREATE TABLE '.$this->quoteMysqlIdentifier($table))->fetch(\PDO::FETCH_ASSOC);
                $createSql=$create['Create Table'] ?? null;
                if(!is_string($createSql)) throw new RuntimeException('Could not read table definition for '.$table.'.');
                $this->writeAll($handle,"\nDROP TABLE IF EXISTS ".$this->quoteMysqlIdentifier($table).";\n".$createSql.";\n");
                $count=(int)$pdo->query('SELECT COUNT(*) FROM '.$this->quoteMysqlIdentifier($table))->fetchColumn();
                // Stable pagination: order by primary key (or every column
                // when the table has none) so LIMIT/OFFSET cannot skip or
                // repeat rows.
                $pk=$pdo->query("SELECT COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=".$pdo->quote($table)." AND CONSTRAINT_NAME='PRIMARY' ORDER BY ORDINAL_POSITION")->fetchAll(\PDO::FETCH_COLUMN);
                if($pk===[]) $pk=$pdo->query('SHOW COLUMNS FROM '.$this->quoteMysqlIdentifier($table))->fetchAll(\PDO::FETCH_COLUMN);
                $orderBy=' ORDER BY '.implode(',',array_map(fn($c)=>$this->quoteMysqlIdentifier($c),$pk));
                $dumped=0;
                $offset=0;
                while($offset<$count) {
                    $batch=$pdo->query('SELECT * FROM '.$this->quoteMysqlIdentifier($table).$orderBy.' LIMIT 500 OFFSET '.$offset)->fetchAll(\PDO::FETCH_ASSOC);
                    if($batch===[]) break;
                    $columns=array_keys($batch[0]);
                    $values=[];
                    foreach($batch as $row) $values[]='('.implode(',',array_map(fn($value)=>$value===null?'NULL':$pdo->quote((string)$value),array_values($row))).')';
                    $this->writeAll($handle,'INSERT INTO '.$this->quoteMysqlIdentifier($table).' ('.implode(',',array_map(fn($column)=>$this->quoteMysqlIdentifier($column),$columns)).') VALUES '.implode(',',$values).";\n");
                    $dumped+=count($batch);
                    $offset+=count($batch);
                }
                if($dumped!==$count) throw new RuntimeException('Backup row count mismatch for table '.$table.'.');
                $rows[$table]=$dumped;
                $this->writeAll($handle,'-- rows: `'.$table.'`='.$dumped."\n");
            }
            $this->writeAll($handle,"\nSET FOREIGN_KEY_CHECKS=1;\n-- END OF BACKUP\n");
            if($started) $pdo->commit();
        } catch(\Throwable $e) {
            if($started && $pdo->inTransaction()) $pdo->rollBack();
            fclose($handle);
            throw $e;
        }
        if(!fclose($handle)) throw new RuntimeException('Could not finish backup file.');
        return $rows;
    }
    private function quoteMysqlIdentifier(string $name): string {
        return '`'.str_replace('`','``',$name).'`';
    }
    /**
     * Postgres dump via pg_dump (plain format, public schema only, no
     * owner/privilege/comment statements so the file restores anywhere).
     * Returns table => row count, stored in the manifest for verification.
     * The password travels in the child process environment (PGPASSWORD),
     * never on the command line, and is never logged. Connection values
     * come from the active connection's resolved config, so a DATABASE_URL
     * is honoured too. pg_dump runs as a separate process, so it only
     * sees committed data: callers inside a test transaction must commit
     * first (see AdminReviewFixesTest).
     */
    private function dumpPostgres(string $path): array {
        $connection=DB::connection();
        $host=(string)($connection->getConfig('host') ?? '127.0.0.1');
        $port=(string)($connection->getConfig('port') ?? '5432');
        $database=(string)($connection->getConfig('database') ?? '');
        $username=(string)($connection->getConfig('username') ?? '');
        $password=(string)($connection->getConfig('password') ?? '');
        $sslmode=(string)($connection->getConfig('sslmode') ?? 'prefer');
        if($database==='' || $username==='') throw new RuntimeException('Postgres backup needs a configured database and username.');
        $pdo=$connection->getPdo();
        // Counts and pg_dump share one exported snapshot, so the manifest
        // row counts describe the dump exactly (finding 39). When the
        // caller already holds a transaction (tests), its snapshot is
        // used as-is.
        $started=false;
        if(!$pdo->inTransaction()) { $pdo->exec('BEGIN TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $started=true; }
        try {
            $snapshot=$pdo->query('SELECT pg_export_snapshot()')->fetchColumn();
            $tables=$pdo->query("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename")->fetchAll(\PDO::FETCH_COLUMN);
            $rows=[];
            foreach($tables as $table) $rows[$table]=(int)$pdo->query('SELECT COUNT(*) FROM '.$this->quotePostgresIdentifier($table))->fetchColumn();
            $handle=fopen($path,'wb');
            if($handle===false) throw new RuntimeException('Could not create backup file.');
            // pg_dump --schema=public omits CREATE EXTENSION, but the
            // dump can reference extension objects (the pg_trgm GIN
            // indexes from the admin-search migration), so restoring
            // into a fresh database failed with 'operator class
            // "public.gin_trgm_ops" does not exist' (CI Tests #123).
            // Prepend idempotent creation for every non-plpgsql
            // extension so the backup restores standalone.
            $extensions=$pdo->query("SELECT e.extname, n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace WHERE e.extname<>'plpgsql' ORDER BY e.extname")->fetchAll(\PDO::FETCH_ASSOC);
            foreach($extensions as $extension) {
                $this->writeAll($handle,'CREATE EXTENSION IF NOT EXISTS '.$this->quotePostgresIdentifier($extension['extname']).' WITH SCHEMA '.$this->quotePostgresIdentifier($extension['nspname']).";\n");
            }
            $args=['pg_dump','--no-owner','--no-privileges','--no-comments','--schema=public','--format=plain','-w','--host='.$host,'--port='.$port,'--username='.$username,'--dbname='.$database];
            if(is_string($snapshot) && $snapshot!=='') $args[]='--snapshot='.$snapshot;
            $process=new Process($args,null,['PGPASSWORD'=>$password,'PGSSLMODE'=>$sslmode]);
            $process->setTimeout(300);
            try {
                $process->run(function ($type,$buffer) use ($handle) { if($type===Process::OUT) $this->writeAll($handle,$buffer); });
                if($process->isSuccessful()) $this->writeAll($handle,"\n-- Learn to Drive backup complete\n");
            } catch(\Throwable $e) {
                throw new RuntimeException('pg_dump failed: '.$e->getMessage(),0,$e);
            } finally { fclose($handle); }
            if(!$process->isSuccessful()) throw new RuntimeException('pg_dump failed: '.trim($process->getErrorOutput() ?: 'pg_dump exited with code '.$process->getExitCode()));
            if(!is_file($path) || filesize($path)===0) throw new RuntimeException('pg_dump produced an empty backup file.');
            if($started) $pdo->exec('COMMIT');
            return $rows;
        } catch(\Throwable $e) {
            if($started && $pdo->inTransaction()) $pdo->exec('ROLLBACK');
            throw $e;
        }
    }
    private function quotePostgresIdentifier(string $name): string {
        return '"'.str_replace('"','""',$name).'"';
    }
    /**
     * Path of a complete, checksum-verified backup archive, or null when
     * the id is invalid, the files are missing, or the checksum fails.
     * Only Created/Verified archives are downloadable: a Failed create
     * may leave a partial zip behind.
     */
    public function downloadPath(string $id): ?string {
        if(!Str::isUuid($id)) return null;
        $root=$this->root();$metadata=$root.'/'.$id.'.json';$path=$root.'/'.$id.'.zip';
        if(!is_file($metadata)) return null;
        $info=json_decode(file_get_contents($metadata),true);
        if(!is_array($info) || !in_array($info['status'] ?? null,['Created','Verified'],true)) return null;
        $path=$root.'/'.$this->archiveFile($info);
        if(!is_file($path)) return null;
        if(!isset($info['sha256']) || !hash_equals($info['sha256'],hash_file('sha256',$path))) return null;
        return $path;
    }
    /**
     * Store a verified local backup in the private R2 bucket (the
     * learning-content disk) under backups/, record the copy in the
     * backup metadata, and prune older remote copies, keeping $keep.
     * The local archive is left in place: the admin Download button
     * keeps serving it. Returns the remote key.
     */
    public function uploadToRemote(string $id, int $keep=7): string {
        Cache::forget('backup-remote-entries');
        $path=$this->downloadPath($id);
        if($path===null) throw new RuntimeException('Backup is not verified or its archive is missing.');
        $keep=max(1,$keep);
        $disk=Storage::disk('learning-content');
        // Deterministic key per backup: a retry overwrites/skips the same
        // object instead of consuming another keep-N slot (finding 38).
        $key='backups/'.basename($path);
        if(!$disk->exists($key) || $disk->size($key)!==filesize($path)) {
            $stream=fopen($path,'rb');
            if($stream===false) throw new RuntimeException('Could not read backup archive.');
            try { $disk->put($key,$stream); } finally { fclose($stream); }
        }
        if($disk->size($key)!==filesize($path)) { $disk->delete($key); throw new RuntimeException('Remote backup size mismatch.'); }
        $metadata=$this->root().'/'.$id.'.json';$info=json_decode(file_get_contents($metadata),true);
        $info['r2_key']=$key;$info['r2_uploaded_at']=now()->toIso8601String();file_put_contents($metadata,json_encode($info));
        // Metadata rides along so the admin page can list R2 copies
        // (status/verified/encrypted) after a deploy wipes local copies.
        $disk->put('backups/'.$id.'.json',json_encode($info));
        $this->pruneRemote($disk,$keep);
        $this->pruneLocal($keep,$id);
        return $key;
    }
    /** Prune local archives/metadata beyond the retention count. */
    public function pruneLocal(int $keep, ?string $exceptId=null): void {
        $entries=array_values(array_filter($this->entries(),fn($e)=>is_array($e) && isset($e['id'])));
        foreach(array_slice($entries,max(1,$keep)) as $old) {
            if($exceptId!==null && $old['id']===$exceptId) continue;
            $archive=$this->root().'/'.$this->archiveFile($old);
            if(is_file($archive)) unlink($archive);
            $metadata=$this->root().'/'.$old['id'].'.json';
            if(is_file($metadata)) unlink($metadata);
        }
    }
    private function pruneRemote($disk, int $keep): void {
        // Archives only: each backup also stores a .json metadata file,
        // which must not consume a keep-N slot.
        $files=array_values(array_filter($disk->files('backups'),fn($f)=>str_ends_with($f,'.zip') || str_ends_with($f,'.zip.age')));
        usort($files,fn($a,$b)=>$disk->lastModified($b)<=>$disk->lastModified($a));
        foreach(array_slice($files,$keep) as $old) {
            $disk->delete($old);
            $disk->delete('backups/'.preg_replace('/\.zip(\.age)?$/','.json',basename($old)));
        }
    }
    /**
     * Backup copies stored in the private R2 bucket, newest first.
     * Local entries() only sees this container's disk, which every
     * deploy wipes — R2 is the durable copy, so the admin page lists
     * these too. Metadata .json (uploaded since Dec 2026) enriches a
     * row when present; older archives list by name/size/date alone.
     */
    public function remoteEntries(): array {
        if(!config('filesystems.disks.learning-content.bucket')) return [];
        // R2 listing + per-file metadata on every page load is slow;
        // 60s cache, busted by uploadToRemote().
        if(($cached=Cache::get('backup-remote-entries'))!==null) return $cached;
        $disk=Storage::disk('learning-content');
        $items=[];
        foreach($disk->files('backups') as $file) {
            if(!str_ends_with($file,'.zip') && !str_ends_with($file,'.zip.age')) continue;
            $id=preg_replace('/\.zip(\.age)?$/','',basename($file));
            $meta=null;
            if($disk->exists('backups/'.$id.'.json')) {
                $decoded=json_decode((string)$disk->get('backups/'.$id.'.json'),true);
                if(is_array($decoded)) $meta=$decoded;
            }
            $items[]=[
                'id'=>$id,'key'=>$file,'size'=>$disk->size($file),
                'modified_at'=>date('c',$disk->lastModified($file)),
                'created_at'=>$meta['created_at'] ?? date('c',$disk->lastModified($file)),
                'status'=>$meta['status'] ?? 'Stored',
                'verified_at'=>$meta['verified_at'] ?? null,
                'restore_verified'=>$meta['restore_verified'] ?? null,
                'encrypted'=>$meta['encrypted'] ?? (str_ends_with($file,'.age') ? 'age' : null),
            ];
        }
        usort($items,fn($a,$b)=>strcmp($b['created_at'],$a['created_at']));
        Cache::put('backup-remote-entries',$items,60);
        return $items;
    }
    private function archiveFile(array $info): string { return $info['archive'] ?? ($info['id'].'.zip'); }
    /**
     * Encrypt a verified backup with age, using the configured public
     * key as recipient. Only the matching private key (held by the
     * owner, never on the server) can decrypt it. The plaintext zip
     * is deleted once the encrypted file exists, and the metadata
     * then describes the encrypted archive. When no key is
     * configured the backup stays unencrypted, as before.
     */
    public function encryptArchive(string $id, array $info): array {
        $key=(string)config('backup.age_public_key','');
        if($key==='') return $info;
        if(!str_starts_with($key,'age1')) throw new RuntimeException('BACKUP_AGE_PUBLIC_KEY is not an age recipient key.');
        $binary=(string)config('backup.age_binary','age');
        $plain=$this->root().'/'.$id.'.zip';
        $encrypted=$this->root().'/'.$id.'.zip.age';
        $process=new Process([$binary,'-r',$key,'-o',$encrypted,$plain]);
        $process->setTimeout(300);
        try {
            $process->run();
            if(!$process->isSuccessful()) throw new RuntimeException('Backup encryption failed: '.trim($process->getErrorOutput() ?: 'age exited with code '.$process->getExitCode()));
            if(!is_file($encrypted) || filesize($encrypted)===0) throw new RuntimeException('Backup encryption produced an empty file.');
        } catch(\Throwable $e) {
            if(is_file($encrypted)) unlink($encrypted);
            throw $e;
        }
        unlink($plain);
        $info['encrypted']='age';$info['archive']=$id.'.zip.age';$info['sha256']=hash_file('sha256',$encrypted);
        file_put_contents($this->root().'/'.$id.'.json',json_encode($info));
        return $info;
    }
    public function verify(string $id): array {
        try { return $this->verifyArchive($id); }
        catch (\Throwable $e) {
            if (Str::isUuid($id)) {
                $path=$this->root().'/'.$id.'.json';
                if (is_file($path)) {
                    $info=json_decode(file_get_contents($path),true);
                    $info['status']='Verification failed';
                    file_put_contents($path,json_encode($info));
                }
            }
            throw $e;
        }
    }
    private function verifyArchive(string $id): array {
        if(!Str::isUuid($id)) throw new RuntimeException('Invalid backup ID.');
        $root=$this->root();$metadata=$root.'/'.$id.'.json';
        if(!is_file($metadata)) throw new RuntimeException('Backup not found.');
        $info=json_decode(file_get_contents($metadata),true);$path=$root.'/'.$this->archiveFile($info);
        if(!is_file($path) || !isset($info['sha256']) || !hash_equals($info['sha256'],hash_file('sha256',$path))) throw new RuntimeException('Backup checksum mismatch.');
        if(($info['encrypted'] ?? null)==='age') {
            // The server never holds the private key, so an encrypted
            // archive cannot be opened here: creation already verified
            // its contents before encryption, and this re-check proves
            // the file is intact and unchanged.
            $info['status']='Verified';$info['verified_at']=now()->toIso8601String();file_put_contents($metadata,json_encode($info));return $info;
        }
        $zip=new ZipArchive();if($zip->open($path)!==true) throw new RuntimeException('Cannot open backup.');
        $restore=$root.'/verify-'.Str::uuid().'.sqlite';
        try {
            $manifest=json_decode($zip->getFromName('manifest.json'),true);if(!is_array($manifest) || (!isset($manifest['database.sqlite']) && !isset($manifest['database.sql']))) throw new RuntimeException('Missing manifest.');
            foreach($manifest as $file=>$hash) {
                if(!is_string($hash)) continue;
                $stream=$zip->getStream($file);if(!$stream) throw new RuntimeException('Missing backup file.');
                $ctx=hash_init('sha256');hash_update_stream($ctx,$stream);fclose($stream);
                if(!hash_equals($hash,hash_final($ctx))) throw new RuntimeException('Backup file checksum mismatch.');
            }
            foreach($manifest['referenced_files'] ?? [] as $referencedFile) {
                if(!isset($manifest[$referencedFile]) && !in_array($referencedFile,$manifest['missing_referenced_files'] ?? [],true))
                    throw new RuntimeException('Backup is missing referenced file: '.$referencedFile);
            }
            if(isset($manifest['database.sql'])) {
                // No MySQL/Postgres server is available to test-restore
                // into, so a SQL dump is verified by structure: every
                // dumped table must have its CREATE TABLE in the file. The
                // manifest hash check above already proves the archive is
                // intact. pg_dump quotes identifiers only when it must,
                // so the table name may or may not be quoted.
                $sql=$zip->getFromName('database.sql');
                if(!is_string($sql) || $sql==='') throw new RuntimeException('Backup database dump is empty.');
                // A truncated dump must fail: require the completion
                // marker and per-table row counts matching the manifest
                // (finding 39), not just CREATE TABLE presence.
                $expectedRows=$manifest['database_rows'] ?? [];
                if(($info['driver'] ?? null)==='pgsql') {
                    if(!str_contains($sql,'-- Learn to Drive backup complete')) throw new RuntimeException('Backup dump is incomplete (missing completion marker).');
                    $copyCounts=[];
                    if(preg_match_all('/^COPY public\."?([A-Za-z0-9_]+)"? \([^)]*\) FROM stdin;$/m',$sql,$matches,PREG_OFFSET_CAPTURE)) {
                        foreach($matches[1] as $i=>$match) {
                            $start=$matches[0][$i][1]+strlen($matches[0][$i][0]);
                            $end=strpos($sql,"\n\\.\n",$start);
                            if($end===false) throw new RuntimeException('Backup dump is truncated in table '.$match[0].'.');
                            $body=trim(substr($sql,$start,$end-$start),"\n");
                            $copyCounts[$match[0]]=$body==='' ? 0 : substr_count($body,"\n")+1;
                        }
                    }
                    foreach($manifest['database_tables'] ?? [] as $table) {
                        $found=preg_match('/CREATE TABLE public\."?'.preg_quote($table,'/').'"? \(/',$sql)===1;
                        if(!$found) throw new RuntimeException('Backup dump is missing table '.$table.'.');
                        if(isset($expectedRows[$table]) && ($copyCounts[$table] ?? 0)!==(int)$expectedRows[$table])
                            throw new RuntimeException('Backup dump row count mismatch for table '.$table.'.');
                    }
                } else {
                    if(!str_contains($sql,'-- END OF BACKUP')) throw new RuntimeException('Backup dump is incomplete (missing completion marker).');
                    foreach($manifest['database_tables'] ?? [] as $table) {
                        if(!str_contains($sql,'CREATE TABLE `'.$table.'`')) throw new RuntimeException('Backup dump is missing table '.$table.'.');
                        if(isset($expectedRows[$table])
                            && preg_match('/^-- rows: `'.preg_quote($table,'/').'`=(\d+)$/m',$sql,$m)!==1
                            || (isset($expectedRows[$table]) && (int)($m[1] ?? -1)!==(int)$expectedRows[$table]))
                            throw new RuntimeException('Backup dump row count mismatch for table '.$table.'.');
                    }
                }
                $info['restore_verified']=false;
            } else {
                $stream=$zip->getStream('database.sqlite');$output=fopen($restore,'wb');stream_copy_to_stream($stream,$output);fclose($stream);fclose($output);
                $pdo=new \PDO('sqlite:'.$restore);
                if($pdo->query('PRAGMA integrity_check')->fetchColumn()!=='ok') throw new RuntimeException('Restored database integrity check failed.');
                foreach($pdo->query('SELECT id, disk, file_name FROM media') as $media) {
                    if(isset($manifest['disks_included']) && !in_array($media['disk'],$manifest['disks_included'],true))
                        throw new RuntimeException('Backup does not include media disk '.$media['disk'].'.');
                    if(in_array($media['disk'],['public','protected-media','s3'],true) && !isset($manifest['files/'.$media['disk'].'/'.$media['id'].'/'.$media['file_name']]) && !in_array('files/'.$media['disk'].'/'.$media['id'].'/'.$media['file_name'],$manifest['missing_referenced_files'] ?? [],true)) throw new RuntimeException('Backup is missing referenced media.');
                }
                foreach($pdo->query('SELECT file_path FROM learning_content_imports WHERE file_path IS NOT NULL') as $record) {
                    if(!isset($manifest['files/learning-content/'.$record['file_path']]) && !in_array('files/learning-content/'.$record['file_path'],$manifest['missing_referenced_files'] ?? [],true)) throw new RuntimeException('Backup is missing a review file.');
                }
                $pdo=null;
                $info['restore_verified']=true;
            }
            $info['status']='Verified';$info['verified_at']=now()->toIso8601String();file_put_contents($metadata,json_encode($info));return $info;
        } finally { unset($pdo);$zip->close();if(is_file($restore)) unlink($restore); }
    }
}
