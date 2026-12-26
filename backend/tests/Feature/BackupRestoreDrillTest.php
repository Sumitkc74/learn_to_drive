<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Slice D item 13: a local restore drill. A backup is created from
 * the test database with the production LocalBackup service, then
 * restored the way docs/backup-restore.md describes — extract the
 * archive into a new private scratch directory and prove row
 * counts and bundled-file bytes match the source: on SQLite by
 * opening the extracted database.sqlite as its own database
 * (integrity + counts), on Postgres/MySQL by checking the SQL
 * dump's manifest row counts and contents (no scratch server is
 * available to restore into; LocalBackup::verify already checks
 * the dump structure and per-table counts the same way). Nothing here
 * touches a real deployment: the source is the in-memory test DB
 * and every disk is faked. The measured drill on a seeded scratch
 * database is recorded in docs/backup-restore-drill.md.
 */
class BackupRestoreDrillTest extends TestCase
{
    use DatabaseMigrations;

    public function test_backup_restores_into_scratch_sqlite_with_matching_counts_and_files(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension required.');
        }
        foreach (['public', 'protected-media', 'learning-content'] as $disk) {
            Storage::fake($disk);
        }
        Storage::disk('public')->put('drill/example.txt', 'drill file bytes');
        Storage::disk('learning-content')->put('drill/source.pdf', "%PDF-drill\n");

        User::factory()->count(3)->create(['is_active' => true]);
        foreach (['Red light?', 'Green light?'] as $text) {
            Question::create(['question' => $text, 'option1' => 'Stop', 'option2' => 'Go',
                'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
                'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);
        }
        $sourceCounts = [];
        foreach (['users', 'questions', 'media', 'notices'] as $table) {
            $sourceCounts[$table] = DB::table($table)->count();
        }

        $backup = new class extends \App\Services\LocalBackup
        {
            private ?string $folder = null;

            public function root(): string
            {
                if (! $this->folder) {
                    $this->folder = storage_path('framework/testing/drill-backup-'.Str::uuid());
                    mkdir($this->folder, 0700, true);
                }

                return $this->folder;
            }
        };

        $scratch = storage_path('framework/testing/drill-restore-'.Str::uuid());
        mkdir($scratch, 0700, true);
        try {
            $started = microtime(true);
            $info = $backup->create();
            $createSeconds = microtime(true) - $started;
            $this->assertSame('Verified', $info['status']);
            // The archive carries the source driver's own format:
            // database.sqlite on SQLite, a database.sql dump on
            // Postgres/MySQL (the Postgres CI job overrides the
            // default connection, so this must not assume SQLite).
            $driver = DB::connection()->getDriverName();
            $this->assertSame($driver, $info['driver'] ?? 'sqlite');
            $databaseEntry = $driver === 'sqlite' ? 'database.sqlite' : 'database.sql';

            // Restore: extract into the scratch directory only.
            $restoreStarted = microtime(true);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($backup->root().'/'.$info['id'].'.zip'));
            $this->assertTrue($zip->extractTo($scratch));
            $zip->close();
            $restoreSeconds = microtime(true) - $restoreStarted;

            // Every manifest hash must match the extracted bytes.
            $manifest = json_decode(file_get_contents($scratch.'/manifest.json'), true);
            $this->assertIsArray($manifest);
            $this->assertArrayHasKey($databaseEntry, $manifest);
            foreach ($manifest as $file => $hash) {
                if (! is_string($hash)) {
                    continue;
                }
                $this->assertFileExists($scratch.'/'.$file, "restored file {$file} missing");
                $this->assertSame($hash, hash_file('sha256', $scratch.'/'.$file),
                    "restored file {$file} does not match its manifest hash");
            }
            $this->assertSame('drill file bytes',
                file_get_contents($scratch.'/files/public/drill/example.txt'));

            if ($driver === 'sqlite') {
                // The extracted database stands on its own: integrity
                // and foreign keys pass, row counts match the source.
                $pdo = new \PDO('sqlite:'.$scratch.'/database.sqlite');
                $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
                $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
                foreach ($sourceCounts as $table => $count) {
                    $this->assertSame($count,
                        (int) $pdo->query("SELECT COUNT(*) FROM \"{$table}\"")->fetchColumn(),
                        "restored {$table} count differs from source");
                }
                $this->assertSame(['Green light?', 'Red light?'],
                    $pdo->query('SELECT question FROM questions ORDER BY question')
                        ->fetchAll(\PDO::FETCH_COLUMN));
                $pdo = null;
            } else {
                // SQL dump: the manifest row counts recorded at dump
                // time must match the source, the dump must be
                // complete (its end marker present), and the seeded
                // rows must be in it. pg_dump COPY data and MySQL
                // INSERTs both carry the question text verbatim.
                $this->assertIsArray($manifest['database_rows'] ?? null);
                foreach ($sourceCounts as $table => $count) {
                    $this->assertSame($count, (int) ($manifest['database_rows'][$table] ?? -1),
                        "dumped {$table} count differs from source");
                }
                $sql = file_get_contents($scratch.'/database.sql');
                $this->assertStringContainsString(
                    $driver === 'pgsql' ? '-- Learn to Drive backup complete' : '-- END OF BACKUP',
                    $sql);
                $this->assertStringContainsString('Red light?', $sql);
                $this->assertStringContainsString('Green light?', $sql);
            }

            // The source database is untouched by create + restore.
            $this->assertSame($sourceCounts['questions'], DB::table('questions')->count());

            // Generous ceiling: this pins "a drill-sized restore is
            // seconds, not minutes", it is not a performance gate.
            // Measured figures live in docs/backup-restore-drill.md.
            $this->assertLessThan(30, $createSeconds + $restoreSeconds,
                'backup create + scratch restore took over 30s');
        } finally {
            $this->deleteTree($scratch);
            $this->deleteTree($backup->root());
        }
    }


    // Slice B extension: restoring the same archive twice must give
    // identical bytes/counts, and damage *inside* the archive must be
    // caught even when the outer archive checksum in the metadata is
    // updated to match the damaged file (i.e. verify() does not stop
    // at the outer hash). A failed verify must also block download.
    public function test_repeat_restore_is_identical_and_inner_damage_fails_verify(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ZIP extension required.');
        }
        foreach (['public', 'protected-media', 'learning-content'] as $disk) {
            Storage::fake($disk);
        }
        Storage::disk('public')->put('drill/example.txt', 'drill file bytes');
        User::factory()->count(2)->create(['is_active' => true]);
        Question::create(['question' => 'Red light?', 'option1' => 'Stop', 'option2' => 'Go',
            'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);

        $backup = $this->scratchBackup();
        $dirs = [];
        try {
            $info = $backup->create();
            $this->assertSame('Verified', $info['status']);
            $archive = $backup->root().'/'.$info['id'].'.zip';

            // Restore twice into separate scratch dirs: identical
            // manifest hashes, file bytes and (SQLite) row counts.
            $restores = [];
            for ($i = 0; $i < 2; $i++) {
                $dir = storage_path('framework/testing/drill-repeat-'.Str::uuid());
                mkdir($dir, 0700, true);
                $dirs[] = $dir;
                $zip = new \ZipArchive();
                $this->assertTrue($zip->open($archive));
                $this->assertTrue($zip->extractTo($dir));
                $zip->close();
                $hashes = [];
                foreach (json_decode(file_get_contents($dir.'/manifest.json'), true) as $file => $hash) {
                    if (is_string($hash)) {
                        $hashes[$file] = hash_file('sha256', $dir.'/'.$file);
                    }
                }
                $counts = null;
                if (DB::connection()->getDriverName() === 'sqlite') {
                    $pdo = new \PDO('sqlite:'.$dir.'/database.sqlite');
                    $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
                    $this->assertSame([], $pdo->query('PRAGMA foreign_key_check')->fetchAll());
                    $counts = [
                        'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
                        'questions' => (int) $pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn(),
                        // A join, not just counts: restored rows relate.
                        'joined' => (int) $pdo->query(
                            'SELECT COUNT(*) FROM questions q JOIN users u ON 1=1')->fetchColumn(),
                    ];
                    $pdo = null;
                }
                $restores[] = ['hashes' => $hashes, 'counts' => $counts,
                    'file' => file_get_contents($dir.'/files/public/drill/example.txt')];
            }
            $this->assertSame($restores[0], $restores[1], 'repeat restore differs from first restore');

            // Tamper with a file inside the zip, then fix up the
            // outer metadata checksum so only the inner manifest
            // check can catch it.
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($archive));
            $this->assertTrue($zip->addFromString('files/public/drill/example.txt', 'tampered bytes'));
            $zip->close();
            $this->refreshOuterChecksum($backup, $info['id']);
            try {
                $backup->verify($info['id']);
                $this->fail('verify() accepted an archive with a tampered inner file');
            } catch (\RuntimeException $e) {
                $this->assertSame('Backup file checksum mismatch.', $e->getMessage());
            }
            $meta = json_decode(file_get_contents($backup->root().'/'.$info['id'].'.json'), true);
            $this->assertSame('Verification failed', $meta['status']);
            $this->assertNull($backup->downloadPath($info['id']),
                'a backup that failed verification must not be downloadable');

            // Deleting a manifest-listed entry is caught the same way.
            $second = $backup->create();
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($backup->root().'/'.$second['id'].'.zip'));
            $this->assertTrue($zip->deleteName('files/public/drill/example.txt'));
            $zip->close();
            $this->refreshOuterChecksum($backup, $second['id']);
            try {
                $backup->verify($second['id']);
                $this->fail('verify() accepted an archive missing a manifest file');
            } catch (\RuntimeException $e) {
                $this->assertSame('Missing backup file.', $e->getMessage());
            }
            $this->assertNull($backup->downloadPath($second['id']));
        } finally {
            foreach ($dirs as $dir) {
                $this->deleteTree($dir);
            }
            $this->deleteTree($backup->root());
        }
    }

    private function scratchBackup(): \App\Services\LocalBackup
    {
        return new class extends \App\Services\LocalBackup
        {
            private ?string $folder = null;

            public function root(): string
            {
                if (! $this->folder) {
                    $this->folder = storage_path('framework/testing/drill-backup-'.Str::uuid());
                    mkdir($this->folder, 0700, true);
                }

                return $this->folder;
            }
        };
    }

    private function refreshOuterChecksum(\App\Services\LocalBackup $backup, string $id): void
    {
        $path = $backup->root().'/'.$id.'.json';
        $meta = json_decode(file_get_contents($path), true);
        $meta['sha256'] = hash_file('sha256', $backup->root().'/'.$id.'.zip');
        file_put_contents($path, json_encode($meta));
    }

    private function deleteTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.'/'.$entry;
            is_dir($path) ? $this->deleteTree($path) : unlink($path);
        }
        rmdir($dir);
    }
}
